<?php

declare(strict_types=1);

namespace App\Service\Postfach;

use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use App\Repository\PostfachRepository;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\StelleHinzufuegen\Namensaufloesung;
use App\Service\StelleHinzufuegen\NamensaufloesungZeitUeberschritten;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Das eigene Postfach eines Jobsuchenden (Konzept § 4.12, #301): hinterlegen (erst nach erfolgreicher Testmail),
 * ersetzen, löschen.
 *
 * - Das App-Passwort steht nur verschlüsselt in der Datenbank (wie der API-Key, ADR 0006, mit LLM_KEY_SCHLUESSEL), wird
 *   nie wieder angezeigt und steht in keinem Log; weder Meldungen noch Log-Einträge nennen es oder eine Antwort des
 *   Mailservers.
 * - Nur verschlüsselte Verbindungen (PostfachAngaben, SmtpPostfachpruefung) und nur öffentliche Server: Der Name wird
 *   mit Zeitlimit aufgelöst, eine private, lokale oder sonst nicht öffentliche Adresse wird abgelehnt, bevor eine
 *   Verbindung entsteht; verbunden wird genau mit der geprüften Adresse.
 * - Höchstens {@see self::PRUEFUNGEN_PRO_STUNDE} Testmails pro Stunde je Jobsuchendem.
 */
final readonly class Postfachhinterlegung
{
    public const int PRUEFUNGEN_PRO_STUNDE = 5;

    public const int PASSWORT_HOECHSTLAENGE = 200;

    /** Zeitlimit für die Namensauflösung */
    public const float AUFLOESUNG_SEKUNDEN = 5.0;

    /** Zusätzlich zu IpUtils::PRIVATE_SUBNETS: Multicast ist kein Mailserver */
    private const array NICHT_OEFFENTLICH = ['224.0.0.0/4', 'ff00::/8'];

    public function __construct(
        private ApiKeyVerschluesselung $verschluesselung,
        private Postfachpruefung $pruefung,
        private Namensaufloesung $namensaufloesung,
        private PostfachRepository $postfaecher,
        private EntityManagerInterface $entityManager,
        private RateLimiterFactoryInterface $postfachPruefungLimiter,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Ob sich auf diesem Server ein Postfach speichern lässt (LLM_KEY_SCHLUESSEL gesetzt).
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    public function von(Jobsuchender $jobsuchender): ?Postfach
    {
        return $this->postfaecher->vonJobsuchendem($jobsuchender);
    }

    /**
     * Prüft die Angaben, schickt eine Testmail an die eigene Adresse und speichert das Postfach erst danach; ein
     * vorhandenes wird ersetzt. Scheitert etwas, bleibt alles, wie es war.
     *
     * @throws PostfachNichtGespeichert
     */
    public function hinterlegen(Jobsuchender $jobsuchender, string $adresse, #[\SensitiveParameter] string $passwort, string $server, string $port): Postfach
    {
        $angaben = PostfachAngaben::aus($adresse, $server, $port);
        // App-Passwörter von Google zeigt Google in Vierergruppen mit Leerzeichen an; sie selbst enthalten keine
        if (PostfachAngaben::GMAIL_SERVER === $angaben->server) {
            $passwort = preg_replace('/\s+/', '', $passwort) ?? $passwort;
        }
        if ('' === $passwort) {
            throw PostfachNichtGespeichert::passwortLeer();
        }
        // Steuerzeichen (auch Zeilenumbrüche) zerbrächen die Anmeldung
        if (mb_strlen($passwort) > self::PASSWORT_HOECHSTLAENGE || 1 === preg_match('/[\x00-\x1F\x7F]/', $passwort) || !mb_check_encoding($passwort, 'UTF-8')) {
            throw PostfachNichtGespeichert::passwortUngueltig();
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            throw PostfachNichtGespeichert::ohneServerSchluessel();
        }

        $limit = $this->postfachPruefungLimiter->create('jobsuchender-'.$jobsuchender->getId())->consume();
        if (!$limit->isAccepted()) {
            throw PostfachNichtGespeichert::zuVielePruefungen($limit->getRetryAfter());
        }

        $ip = $this->oeffentlicheAdresse($jobsuchender, $angaben->server);

        try {
            $this->pruefung->testmailSchicken($angaben, $passwort, $ip);
        } catch (PostfachPruefungGescheitert $fehler) {
            // Nur Konto, Server und Grund: keine Adresse, keine Meldung des Servers, kein Passwort
            $this->logger->notice('Testmail an das eigene Postfach von Jobsuchendem {jobsuchender} über {server}:{port} gescheitert: {grund}', [
                'jobsuchender' => $jobsuchender->getId(),
                'server' => $angaben->server,
                'port' => $angaben->port,
                'grund' => $fehler->grund->value,
            ]);

            throw PostfachNichtGespeichert::pruefungGescheitert($fehler->grund);
        }

        $verschluesselt = $this->verschluesselung->verschluesseln($passwort);
        $jetzt = $this->uhr->now();
        $postfach = $this->postfaecher->vonJobsuchendem($jobsuchender);
        if (null === $postfach) {
            $postfach = new Postfach($jobsuchender, $angaben->adresse, $verschluesselt, $angaben->server, $angaben->port, $jetzt);
            $this->entityManager->persist($postfach);
        } else {
            $postfach->ersetzen($angaben->adresse, $verschluesselt, $angaben->server, $angaben->port, $jetzt);
        }
        $this->entityManager->flush();
        $this->logger->info('Eigenes Postfach für Jobsuchenden {jobsuchender} hinterlegt', ['jobsuchender' => $jobsuchender->getId()]);

        return $postfach;
    }

    /**
     * Entfernt den Zugang samt App-Passwort.
     *
     * @return bool ob es ein Postfach gab
     */
    public function loeschen(Jobsuchender $jobsuchender): bool
    {
        $postfach = $this->postfaecher->vonJobsuchendem($jobsuchender);
        if (null === $postfach) {
            return false;
        }
        $this->entityManager->remove($postfach);
        $this->entityManager->flush();
        $this->logger->info('Eigenes Postfach für Jobsuchenden {jobsuchender} gelöscht', ['jobsuchender' => $jobsuchender->getId()]);

        return true;
    }

    /**
     * Die öffentliche Adresse des Mailservers für den Versand einer Bewerbung (#303), geprüft wie beim Hinterlegen;
     * null, wenn der Name nicht auffindbar ist oder auf keine öffentliche Adresse zeigt.
     */
    public function oeffentlicheIp(string $server): ?string
    {
        try {
            $ip = $this->namensaufloesung->aufloesen($server, self::AUFLOESUNG_SEKUNDEN);
        } catch (NamensaufloesungZeitUeberschritten) {
            return null;
        }

        return null === $ip || self::istNichtOeffentlich($ip) ? null : $ip;
    }

    private static function istNichtOeffentlich(string $ip): bool
    {
        return IpUtils::checkIp($ip, [...IpUtils::PRIVATE_SUBNETS, ...self::NICHT_OEFFENTLICH]);
    }

    /**
     * @throws PostfachNichtGespeichert wenn der Name nicht auffindbar ist oder auf keine öffentliche Adresse zeigt
     */
    private function oeffentlicheAdresse(Jobsuchender $jobsuchender, string $server): string
    {
        try {
            $ip = $this->namensaufloesung->aufloesen($server, self::AUFLOESUNG_SEKUNDEN);
        } catch (NamensaufloesungZeitUeberschritten) {
            $ip = null;
        }
        if (null === $ip) {
            throw PostfachNichtGespeichert::serverNichtGefunden();
        }
        if (self::istNichtOeffentlich($ip)) {
            $this->logger->notice('Eigenes Postfach von Jobsuchendem {jobsuchender}: {server} zeigt auf keine öffentliche Adresse', [
                'jobsuchender' => $jobsuchender->getId(),
                'server' => $server,
            ]);

            throw PostfachNichtGespeichert::serverNichtOeffentlich();
        }

        return $ip;
    }
}

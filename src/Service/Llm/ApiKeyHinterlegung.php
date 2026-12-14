<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Repository\KiFreigabeAnfrageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Der eigene API-Key eines Jobsuchenden (ADR 0006): hinterlegen, ersetzen, löschen und den Stand für die Einstellungen.
 *
 * Gespeichert wird nur, was Anthropic bei der Prüfung angenommen hat (K4): Der Anbieter ruft dafür die kostenlose
 * Modellliste ab, das zählt nicht ins Tageslimit. Höchstens {@see self::PRUEFUNGEN_PRO_STUNDE} Prüfungen pro Stunde je
 * Jobsuchendem (Q7). In der Datenbank steht der Key nur verschlüsselt (K1); weder Meldungen noch Log-Einträge nennen
 * ihn.
 */
final readonly class ApiKeyHinterlegung
{
    public const int PRUEFUNGEN_PRO_STUNDE = 5;

    /** Längere Eingaben sind kein API-Key und gehen nicht erst an Anthropic */
    public const int HOECHSTLAENGE = 500;

    public function __construct(
        private ApiKeyVerschluesselung $verschluesselung,
        private LlmAnbieter $anbieter,
        private EntityManagerInterface $entityManager,
        private RateLimiterFactoryInterface $apiKeyPruefungLimiter,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
        private KiFreigabeAnfrageRepository $kiFreigabeAnfragen,
    ) {
    }

    /**
     * Ob sich auf diesem Server API-Keys speichern lassen (LLM_KEY_SCHLUESSEL gesetzt).
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * Prüft den Key bei Anthropic und speichert ihn verschlüsselt; ein vorhandener Key wird ersetzt und „ungültig
     * seit“ aufgehoben. Scheitert etwas, bleibt alles, wie es war.
     *
     * @throws ApiKeyNichtGespeichert
     */
    public function hinterlegen(Jobsuchender $jobsuchender, #[\SensitiveParameter] string $eingabe): void
    {
        $apiKey = trim($eingabe);
        if ('' === $apiKey) {
            throw ApiKeyNichtGespeichert::leer();
        }
        // Nur sichtbare ASCII-Zeichen: Der Key geht in einen HTTP-Header
        if (\strlen($apiKey) > self::HOECHSTLAENGE || 1 !== preg_match('/^[\x21-\x7E]+$/', $apiKey)) {
            throw ApiKeyNichtGespeichert::ungueltigeZeichen();
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            throw ApiKeyNichtGespeichert::ohneServerSchluessel();
        }

        $limit = $this->apiKeyPruefungLimiter->create('jobsuchender-'.$jobsuchender->getId())->consume();
        if (!$limit->isAccepted()) {
            throw ApiKeyNichtGespeichert::zuVielePruefungen($limit->getRetryAfter());
        }

        try {
            $this->anbieter->keyPruefen($apiKey);
        } catch (LlmFehler $fehler) {
            // Sicherheitsnetz, falls der Anbieter den Key zitiert
            $einzelheiten = str_replace($apiKey, '***', $fehler->getMessage());
            $this->logger->notice('API-Key-Prüfung für Jobsuchenden {jobsuchender} gescheitert: {fehler}', [
                'jobsuchender' => $jobsuchender->getId(),
                'grund' => $fehler->grund->value,
                'fehler' => $einzelheiten,
            ]);

            throw ApiKeyNichtGespeichert::abgelehnt($fehler->grund, $einzelheiten);
        }

        $jobsuchender->apiKeyHinterlegen($this->verschluesselung->verschluesseln($apiKey), $this->uhr->now());
        // Ein gültiger eigener Key erledigt eine offene Anfrage der KI-Freigabe (#197); eine Ablehnung bleibt
        $anfrage = $this->kiFreigabeAnfragen->vonJobsuchendem($jobsuchender);
        if (null !== $anfrage && $anfrage->istOffen()) {
            $this->entityManager->remove($anfrage);
        }
        $this->entityManager->flush();
        $this->logger->info('API-Key für Jobsuchenden {jobsuchender} hinterlegt', ['jobsuchender' => $jobsuchender->getId()]);
    }

    /**
     * Löscht den Key samt „hinterlegt am“ und „ungültig seit“. Vorhandene Bewertungen bleiben (Q5).
     */
    public function loeschen(Jobsuchender $jobsuchender): void
    {
        $jobsuchender->apiKeyLoeschen();
        $this->entityManager->flush();
        $this->logger->info('API-Key für Jobsuchenden {jobsuchender} gelöscht', ['jobsuchender' => $jobsuchender->getId()]);
    }

    public function stand(Jobsuchender $jobsuchender): ApiKeyStand
    {
        $verschluesselt = $jobsuchender->getApiKeyVerschluesselt();
        if (null === $verschluesselt) {
            return new ApiKeyStand(false);
        }

        try {
            $letzteVierZeichen = substr($this->verschluesselung->entschluesseln($verschluesselt), -4);
        } catch (ApiKeyNichtEntschluesselbar) {
            $letzteVierZeichen = null;
        }

        return new ApiKeyStand(true, $jobsuchender->getApiKeyHinterlegtAm(), $letzteVierZeichen, $jobsuchender->getApiKeyUngueltigSeit());
    }
}

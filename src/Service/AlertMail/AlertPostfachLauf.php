<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Ein Lauf über das Alert-Postfach (Konzept § 4.3, #250), alle 30 Minuten im Scheduler oder per
 * `app:alert-postfach:lesen`. Jeder Lauf ist ein QuellenLauf der Quelle `alert-postfach`.
 *
 * Je Lauf höchstens 100 Mails, die ältesten zuerst; der Rest bleibt für den nächsten Lauf (der Lauf ist dann nicht
 * vollständig). Jede Mail wird über `X-Original-To` ihrem Jobsuchenden zugeordnet (Empfaenger, AlertAdressen):
 * - Mails an unbekannte Adressen und an Konten, die keine Mails bekommen (wartend, in der Löschfrist), werden gelöscht,
 *   ohne etwas zu speichern (Zähler „übersprungen“).
 * - Eine Mail von LinkedIn liest LinkedinMail (#251), eine von StepStone StepstoneMail (#252), eine von Indeed
 *   IndeedMail (#253); jede erkannte Stelle
 *   wird eine private Anzeige des Empfängers (AnzeigenAusMail; Zähler „neu“ und „aktualisiert“ zählen Anzeigen).
 *   Erkennt der Parser keine Stelle, wird sie als nicht erkannte Mail aufgehoben. Liest er nur einen Teil der Stellen
 *   (#292), werden die gelesenen übernommen und die Mail zusätzlich als teilweise gelesene nicht erkannte Mail
 *   aufgehoben, mit einem Hinweis wie „2 von 6 Stellen nicht gelesen“; die Trefferliste zeigt sie ihrem Empfänger.
 *   Aufheben und Übernehmen laufen in einer Transaktion: Scheitert eines davon (etwa das Aufheben ohne
 *   LLM_KEY_SCHLUESSEL), bleibt von der Mail nichts gespeichert, und sie bleibt im Postfach wie jede andere Mail, die
 *   sich nicht verarbeiten lässt.
 *   LinkedinMail bekommt auch den HTML-Teil, nur für das Arbeitsmodell (#293); er wird nicht gespeichert.
 * - Mails anderer Absender werden als nicht erkannte Mail aufgehoben. Eine Mail über 2 MB wird nicht gelesen; aufgehoben werden dann nur Absender und Betreff mit einem
 *   Hinweis.
 *
 * Eine Mail verlässt das Postfach erst, wenn sie verarbeitet (gespeichert oder verworfen) ist. Scheitert eine Mail,
 * bleibt sie im Postfach, der Lauf macht mit der nächsten weiter und endet mit Fehler. Ins Log kommen nur Zähler, die
 * Kennung der Mail im Postfach und der Name der Ausnahme, keine Adressen und keine Inhalte.
 *
 * Zwei Läufe zugleich (Scheduler und Befehl) gibt es nicht: Ein Advisory Lock in PostgreSQL lässt den zweiten sofort
 * enden, sonst könnte eine Mail doppelt aufgehoben werden.
 */
final readonly class AlertPostfachLauf
{
    public const string QUELLE = 'alert-postfach';

    /** Höchstzahl der Mails je Lauf */
    public const int MAX_MAILS = 100;

    /** Höchstgröße einer Mail, deren Inhalt gelesen wird: 2 MB */
    public const int MAX_GROESSE = 2 * 1024 * 1024;

    public const string HINWEIS_KEIN_PARSER = 'Aus Mails dieses Absenders kann der Jobfinder noch keine Stellen auslesen.';
    public const string HINWEIS_KEINE_STELLE = 'In dieser Mail hat der Jobfinder keine Stelle erkannt.';
    public const string HINWEIS_ZU_GROSS = 'Die Mail ist größer als 2 MB, ihr Inhalt wurde nicht gelesen.';
    public const string HINWEIS_NICHT_LESBAR = 'Die Mail ließ sich nicht lesen.';

    /** Schlüssel des Advisory Locks (beliebige feste Zahl) */
    private const int SPERRE = 250_001;

    public function __construct(
        private AlertPostfach $postfach,
        private AlertPostfachZugang $zugang,
        private AlertAdressen $adressen,
        private NichtErkannteMails $nichtErkannteMails,
        private AnzeigenAusMail $anzeigenAusMail,
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $doctrine,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Liest das Postfach einmal.
     *
     * @return QuellenLauf|null der beendete Lauf; null, wenn das Postfach nicht eingerichtet ist oder schon ein Lauf
     *                          läuft
     */
    public function lesen(): ?QuellenLauf
    {
        if (!$this->zugang->istEingerichtet()) {
            return null;
        }
        $verbindung = $this->entityManager->getConnection();
        if (true !== $verbindung->fetchOne('SELECT pg_try_advisory_lock(?)', [self::SPERRE])) {
            $this->logger->info('Alert-Postfach: Es läuft schon ein Lauf, dieser endet sofort.');

            return null;
        }

        try {
            return $this->durchlaufen();
        } finally {
            $this->postfach->schliessen();
            // Dieselbe Verbindung wie beim Sperren, auch wenn der EntityManager inzwischen neu ist
            $verbindung->executeQuery('SELECT pg_advisory_unlock(?)', [self::SPERRE]);
        }
    }

    private function durchlaufen(): QuellenLauf
    {
        $lauf = new QuellenLauf(self::QUELLE, QuellenLaufArt::Regulaer, null, $this->clock->now());
        $this->entityManager->persist($lauf);
        $this->entityManager->flush();
        $laufId = $lauf->getId();
        \assert(null !== $laufId);

        try {
            $eingaenge = $this->postfach->eingaenge(self::MAX_MAILS + 1);
        } catch (PostfachNichtErreichbar $e) {
            $this->logger->warning('Alert-Postfach nicht erreichbar: {meldung}', ['meldung' => $e->getMessage()]);
            $lauf->abbrechen($this->clock->now(), 'Postfach nicht erreichbar: '.$e->getMessage());
            $this->entityManager->flush();

            return $lauf;
        }
        $mehr = \count($eingaenge) > self::MAX_MAILS;
        $eingaenge = \array_slice($eingaenge, 0, self::MAX_MAILS);

        $abgerufen = 0;
        $zaehler = ['neu' => 0, 'aktualisiert' => 0];
        $uebersprungen = 0;
        $gescheitert = 0;
        foreach ($eingaenge as $eingang) {
            ++$abgerufen;
            try {
                $ergebnis = $this->verarbeiten($eingang);
                if (null === $ergebnis) {
                    ++$uebersprungen;
                } else {
                    $zaehler['neu'] += $ergebnis['neu'];
                    $zaehler['aktualisiert'] += $ergebnis['aktualisiert'];
                }
            } catch (\Throwable $e) {
                ++$gescheitert;
                $this->logger->error('Alert-Mail {uid} nicht verarbeitet ({ausnahme}), sie bleibt im Postfach.', [
                    'uid' => $eingang->uid,
                    'ausnahme' => (new \ReflectionClass($e))->getShortName(),
                ]);
                if ($this->entityManager->isOpen()) {
                    // Die zurückgerollten Entitäten der Mail dürfen nicht mit der nächsten gespeichert werden.
                    $this->entityManager->clear();
                    $offen = $this->entityManager->find(QuellenLauf::class, $laufId);
                    \assert($offen instanceof QuellenLauf);
                    $lauf = $offen;
                } else {
                    // Ohne EntityManager geht keine weitere Mail; den Lauf schließt ein frischer ab.
                    $this->doctrine->resetManager();
                    $frisch = $this->doctrine->getManager();
                    $offen = $frisch->find(QuellenLauf::class, $laufId);
                    \assert($offen instanceof QuellenLauf);
                    $offen->beenden($this->clock->now(), $abgerufen, $zaehler['neu'], $zaehler['aktualisiert'], false, 'Datenbankfehler, Lauf abgebrochen; die übrigen Mails bleiben im Postfach.', uebersprungen: $uebersprungen);
                    $frisch->flush();

                    return $offen;
                }
            }
        }

        $fehler = $gescheitert > 0
            ? \sprintf('%d von %d Mails nicht verarbeitet, sie bleiben im Postfach.', $gescheitert, $abgerufen)
            : null;
        $lauf->beenden($this->clock->now(), $abgerufen, $zaehler['neu'], $zaehler['aktualisiert'], !$mehr, $fehler, uebersprungen: $uebersprungen);
        $this->entityManager->flush();
        $this->logger->info('Alert-Postfach gelesen: {abgerufen} Mails, {uebersprungen} verworfen, {gescheitert} gescheitert, {neu} Anzeigen neu, {aktualisiert} aktualisiert.', [
            'abgerufen' => $abgerufen,
            'neu' => $zaehler['neu'],
            'aktualisiert' => $zaehler['aktualisiert'],
            'uebersprungen' => $uebersprungen,
            'gescheitert' => $gescheitert,
        ]);

        return $lauf;
    }

    /**
     * @return array{neu: int, aktualisiert: int}|null null, wenn die Mail ohne Jobsuchenden verworfen wurde; sonst die
     *                                                 Zahl der neuen und aktualisierten Anzeigen aus ihr
     */
    private function verarbeiten(PostfachEingang $eingang): ?array
    {
        $jobsuchender = $this->adressen->zuordnen(Empfaenger::ausKopf($eingang->kopf));
        if (null === $jobsuchender) {
            $this->postfach->loeschen($eingang->uid);

            return null;
        }

        $inhalt = null;
        if ($eingang->groesse <= self::MAX_GROESSE) {
            $roh = $this->postfach->inhalt($eingang->uid);
            if (\strlen($roh) <= self::MAX_GROESSE) {
                $inhalt = Mailinhalt::ausRoh($roh);
            }
        }
        $jetzt = $this->clock->now();
        $zaehler = ['neu' => 0, 'aktualisiert' => 0];
        $teilweiseGelesen = false;
        $stellen = [];
        $quelle = null;
        if (null === $inhalt) {
            $inhalt = Mailinhalt::ausKopf($eingang->kopf);
            $hinweis = self::HINWEIS_ZU_GROSS;
        } elseif (null === $inhalt->text) {
            $hinweis = self::HINWEIS_NICHT_LESBAR;
        } elseif (null !== ($quelle = self::quelle($inhalt->absender))) {
            $gelesen = match ($quelle) {
                Anzeige::QUELLE_LINKEDIN => LinkedinMail::lesen($inhalt->text, $inhalt->html),
                Anzeige::QUELLE_STEPSTONE => StepstoneMail::lesen($inhalt->text, $inhalt->html),
                Anzeige::QUELLE_INDEED => IndeedMail::lesen($inhalt->text),
            };
            if ([] === $gelesen->stellen) {
                $hinweis = self::HINWEIS_KEINE_STELLE;
            } elseif ($gelesen->nichtGelesen > 0) {
                $hinweis = self::hinweisTeilweiseGelesen($gelesen->nichtGelesen, $gelesen->gesamt());
                $teilweiseGelesen = true;
            } else {
                $hinweis = null;
            }
            $stellen = $gelesen->stellen;
        } else {
            $hinweis = self::HINWEIS_KEIN_PARSER;
        }

        // Aufheben, Übernehmen und „angekommen“ in einer Transaktion: Scheitert eines davon (etwa das Aufheben ohne
        // LLM_KEY_SCHLUESSEL oder das Sichten einer Stelle), bleibt von der Mail nichts gespeichert, und der nächste
        // Lauf hebt sie nicht ein zweites Mal auf und übernimmt ihre Stellen nicht doppelt. Über die Verbindung statt
        // wrapInTransaction, weil eine Ausnahme darin sonst den EntityManager schlösse und der Lauf abbräche.
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            if (null !== $hinweis) {
                $this->nichtErkannteMails->aufheben($jobsuchender, $inhalt, $hinweis, $jetzt, $teilweiseGelesen);
            }
            if (null !== $quelle && [] !== $stellen) {
                $zaehler = $this->anzeigenAusMail->uebernehmen($jobsuchender, $quelle, $stellen);
            }
            $jobsuchender->alertMailEmpfangen($jetzt);
            $this->entityManager->flush();
            $verbindung->commit();
        } catch (\Throwable $e) {
            if ($verbindung->isTransactionActive()) {
                $verbindung->rollBack();
            }

            throw $e;
        }
        $this->postfach->loeschen($eingang->uid);

        return $zaehler;
    }

    /**
     * Der Hinweis zu einer teilweise gelesenen Mail (#292), z. B. „2 von 6 Stellen nicht gelesen, die übrigen sind
     * übernommen.“ bei sechs Stellen in der Mail.
     */
    public static function hinweisTeilweiseGelesen(int $nichtGelesen, int $gesamt): string
    {
        return \sprintf(
            '%d von %d Stellen nicht gelesen, %s übernommen.',
            $nichtGelesen,
            $gesamt,
            1 === $gesamt - $nichtGelesen ? 'die übrige ist' : 'die übrigen sind',
        );
    }

    /**
     * Die Quelle des Portals, von dem die Mail kommt, wenn es für dieses einen Parser gibt; sonst null.
     *
     * @return Anzeige::QUELLE_LINKEDIN|Anzeige::QUELLE_STEPSTONE|Anzeige::QUELLE_INDEED|null
     */
    private static function quelle(string $absender): ?string
    {
        return match (true) {
            LinkedinMail::istVon($absender) => Anzeige::QUELLE_LINKEDIN,
            StepstoneMail::istVon($absender) => Anzeige::QUELLE_STEPSTONE,
            IndeedMail::istVon($absender) => Anzeige::QUELLE_INDEED,
            default => null,
        };
    }
}

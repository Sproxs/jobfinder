<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use App\Entity\AboStart;
use App\Entity\Jobsuchender;
use App\Repository\AboSchluesselRepository;
use App\Repository\AboStartRepository;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Startet die geplante Aufgabe im Claude-Abo selbst, statt auf ihren nächsten stündlichen Lauf zu warten (Konzept
 * § 4.12, ADR 0011 A10, #322). Dazu hinterlegt der Jobsuchende Start-Adresse und Start-Token ihres API-Triggers; der
 * stündliche Lauf bleibt als Reserve.
 *
 * Gestartet wird nur, wenn das Konto für das automatische Bewerben freigegeben ist, nicht ruht, auf einem Abo-Wert
 * steht, einen Abo-Schlüssel hat und etwas auf das Abo wartet, und wenn die Startregel es zulässt (AboStartregel: höchstens alle 5 Minuten,
 * eine Stunde nach einem Start ohne Abholung, nach 429 Retry-After). Der Start trägt keine Inhalte aus Aufträgen.
 * 401, 403 und 404 schalten das Starten ab, bis ein neues Token hinterlegt wird; die Einstellungen sagen das.
 *
 * Gleichzeitige Starts schließt eine Zeilensperre aus: Unter der Sperre wird entschieden und der Start vermerkt, erst
 * danach geht der Aufruf an Anthropic. Sein Ausgang wird wieder unter der Sperre vermerkt, nur für das Token, mit dem
 * gestartet wurde. Im Lauf jede Minute hält ein Fehler bei einem Konto die übrigen nicht auf.
 */
final readonly class AboAufgabenstart
{
    /** Pause nach einem vorübergehenden Fehler (keine Verbindung, 5xx) */
    public const int PAUSE_VORUEBERGEHEND_MINUTEN = 5;

    public function __construct(
        private AboStartRepository $starts,
        private AboSchluesselRepository $schluessel,
        private AboAuftraege $auftraege,
        private AboAufgabeStarter $starter,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    public function stand(Jobsuchender $jobsuchender): ?AboStart
    {
        return $this->starts->von($jobsuchender);
    }

    /**
     * Speichert Start-Adresse und Start-Token; ein bisheriges wird ersetzt und das Starten beginnt von vorn.
     *
     * @throws AboStartNichtGespeichert bei einer Adresse anderer Form, leerem Token oder ohne LLM_KEY_SCHLUESSEL
     */
    public function hinterlegen(Jobsuchender $jobsuchender, string $adresse, #[\SensitiveParameter] string $token): void
    {
        $adresse = trim($adresse);
        $token = trim($token);
        if (!AboStart::istGueltigeAdresse($adresse)) {
            throw new AboStartNichtGespeichert('Die Start-Adresse muss die Form https://api.anthropic.com/v1/claude_code/routines/…/fire haben, wie Claude sie beim API-Trigger anzeigt. Nichts gespeichert.');
        }
        if ('' === $token || 1 === preg_match('/\s/', $token) || \strlen($token) > 500) {
            throw new AboStartNichtGespeichert('Trag das Start-Token ein, das Claude beim API-Trigger einmal anzeigt (ohne Leerzeichen). Nichts gespeichert.');
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            throw new AboStartNichtGespeichert('Auf dem Server fehlt der Schlüssel zum Verschlüsseln (LLM_KEY_SCHLUESSEL). Nichts gespeichert.');
        }
        $verschluesselt = $this->verschluesselung->verschluesseln($token);
        $jetzt = $this->jetzt();
        $start = $this->starts->von($jobsuchender);
        if (null === $start) {
            $this->entityManager->persist(new AboStart($jobsuchender, $adresse, $verschluesselt, $jetzt));
        } else {
            $start->ersetzen($adresse, $verschluesselt, $jetzt);
        }
        $this->entityManager->flush();
    }

    /**
     * @return bool ob etwas hinterlegt war
     */
    public function loeschen(Jobsuchender $jobsuchender): bool
    {
        $start = $this->starts->von($jobsuchender);
        if (null === $start) {
            return false;
        }
        $this->entityManager->remove($start);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Prüft alle Konten mit hinterlegtem Token (Scheduler, jede Minute): So startet die Aufgabe erneut, sobald die
     * Startregel es wieder zulässt und noch etwas wartet.
     *
     * @return int wie oft gestartet wurde (auch erfolglos)
     */
    public function faelligeStarten(): int
    {
        $gestartet = 0;
        foreach ($this->starts->aktive() as $start) {
            // Ein Fehler bei einem Konto hält die übrigen nicht auf
            try {
                if (null !== $this->starten($start->getJobsuchender())) {
                    ++$gestartet;
                }
            } catch (\Throwable $e) {
                $this->logger->error('Start der geplanten Aufgabe für Konto {konto} gescheitert: {fehler}.', ['konto' => $start->getJobsuchender()->getId(), 'fehler' => $e::class]);
            }
        }

        return $gestartet;
    }

    /**
     * Startet die Aufgabe des Kontos, wenn etwas wartet und die Startregel es zulässt.
     *
     * @return AboStartergebnis|null wie der Start ausging; null = nicht gestartet
     */
    public function starten(Jobsuchender $jobsuchender): ?AboStartergebnis
    {
        $start = $this->starts->von($jobsuchender);
        if (null === $start || $start->istAbgeschaltet() || !$jobsuchender->istAutomatischBewerbenFreigegeben()
            || $jobsuchender->ruht() || !$this->auftraege->hatOffene($jobsuchender)) {
            return null;
        }
        try {
            $token = $this->verschluesselung->entschluesseln($start->getStartTokenVerschluesselt());
        } catch (ApiKeyNichtEntschluesselbar) {
            $this->logger->warning('Start-Token für die geplante Aufgabe von Konto {konto} lässt sich nicht entschlüsseln; nicht gestartet.', ['konto' => $jobsuchender->getId()]);

            return null;
        }
        // Ohne Abo-Schlüssel kommt die Aufgabe nicht herein; ein Start kostete nur Abo-Kontingent
        $schluessel = $this->schluessel->gueltigerVon($jobsuchender);
        if (null === $schluessel) {
            return null;
        }
        $jetzt = $this->jetzt();
        if (!$this->vermerken($start, $jetzt, $schluessel->getZuletztGenutztAm())) {
            return null;
        }

        $verwendet = $start->getStartTokenVerschluesselt();
        $antwort = $this->starter->starten($start->getStartAdresse(), $token);
        $this->ausgangVermerken($start, $verwendet, $antwort, $jetzt);
        $this->logger->info('Geplante Aufgabe im Claude-Abo für Konto {konto} gestartet: {ergebnis}.', ['konto' => $jobsuchender->getId(), 'ergebnis' => $antwort->ergebnis->name.(null === $antwort->status ? '' : ' (HTTP '.$antwort->status.')')]);

        return $antwort->ergebnis;
    }

    /**
     * Entscheidet unter der Sperre, frisch gelesen, ob gestartet wird, und vermerkt den Start; danach sieht ein
     * gleichzeitiger Versuch ihn und startet nicht ein zweites Mal.
     */
    private function vermerken(AboStart $start, \DateTimeImmutable $jetzt, ?\DateTimeImmutable $zuletztDa): bool
    {
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            $this->entityManager->refresh($start, LockMode::PESSIMISTIC_WRITE);
            $faellig = !$start->istAbgeschaltet() && AboStartregel::faellig($jetzt, $start->getLetzterStartAm(), $zuletztDa, $start->getPauseBis());
            if ($faellig) {
                $start->gestartet($jetzt);
                $this->entityManager->flush();
            }
            $verbindung->commit();
        } catch (\Throwable $e) {
            $verbindung->rollBack();

            throw $e;
        }

        return $faellig;
    }

    /**
     * Vermerkt unter der Sperre, frisch gelesen, wie der Start ausging, aber nur, solange noch dasselbe Token
     * hinterlegt ist: Wurde es während des Aufrufs ersetzt, gilt eine Ablehnung oder Pause für das alte Token nicht
     * für das neue.
     */
    private function ausgangVermerken(AboStart $start, string $verwendet, AboStartantwort $antwort, \DateTimeImmutable $jetzt): void
    {
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            $this->entityManager->refresh($start, LockMode::PESSIMISTIC_WRITE);
            if ($start->getStartTokenVerschluesselt() === $verwendet) {
                match ($antwort->ergebnis) {
                    AboStartergebnis::Abgelehnt => $start->abschalten((int) $antwort->status, $jetzt),
                    AboStartergebnis::Gedrosselt => $start->pausieren($antwort->wiederAb ?? $jetzt->modify(\sprintf('+%d minutes', AboStartregel::OHNE_ABHOLUNG_MINUTEN))),
                    AboStartergebnis::Voruebergehend => $start->pausieren($jetzt->modify(\sprintf('+%d minutes', self::PAUSE_VORUEBERGEHEND_MINUTEN))),
                    AboStartergebnis::Gestartet, AboStartergebnis::Fehler => null,
                };
                $this->entityManager->flush();
            }
            $verbindung->commit();
        } catch (\Throwable $e) {
            $verbindung->rollBack();

            throw $e;
        }
    }

    /**
     * Jetzt auf ganze Sekunden, wie es in der Datenbank steht.
     */
    private function jetzt(): \DateTimeImmutable
    {
        $jetzt = $this->uhr->now();

        return $jetzt->setTime((int) $jetzt->format('G'), (int) $jetzt->format('i'), (int) $jetzt->format('s'));
    }
}

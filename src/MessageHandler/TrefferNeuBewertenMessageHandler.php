<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\TrefferNeuBewerten;
use App\Repository\BewertungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Bewertung\VoruebergehenderBewertungsfehler;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Kalendertag;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmPausiert;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * „Neu bewerten“ (Konzept § 4.6): legt für einen Treffer eine zusätzliche Bewertung an; die früheren bleiben, aktuell
 * ist die neueste. Ist seit dem Wunsch schon eine Bewertung entstanden (wiederholte Zustellung, Nachholen), bleibt
 * es dabei. Auch „ältere Treffer bewerten“ (AeltereTreffer) schickt diese Message; dort entsteht die erste Bewertung.
 *
 * Bei erreichtem Tageslimit findet kein Call statt; die Message geht mit Wartezeit bis zum Beginn des nächsten
 * Kalendertags (00:00 Europe/Berlin) zurück an den Worker, so wird am nächsten Tag nachgeholt, was über das Limit ging.
 * Bei aufgebrauchtem Guthaben (Pause des Keys oder Ablehnung mit diesem Call) wartet sie stattdessen bis zum Ende der
 * Pause, also höchstens eine Stunde (#285). Ohne gültigen eigenen API-Key (ADR 0006), ohne Kandidatenprofil
 * und bei „Verworfen“ und „Absage“ endet sie ohne Call und ohne Fehler. Fehler des Anbieters behandelt sie wie TrefferBewertenMessageHandler: vorübergehende wiederholt
 * der Messenger, eine ungültige oder unbrauchbare Antwort wird nur geloggt.
 */
#[AsMessageHandler]
final readonly class TrefferNeuBewertenMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BewertungRepository $bewertungen,
        private Llm $llm,
        private Bewerten $bewerten,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TrefferNeuBewerten $nachricht): void
    {
        $kontext = ['sichtung' => $nachricht->sichtungId];

        $sichtung = $this->entityManager->find(Sichtung::class, $nachricht->sichtungId);
        if (null === $sichtung) {
            $this->logger->info('Neu bewerten übersprungen: Sichtung {sichtung} gibt es nicht mehr.', $kontext);

            return;
        }
        $aktuelle = $this->bewertungen->aktuelleVon($sichtung);
        if (null !== $aktuelle && $aktuelle->getErstelltAm() >= $nachricht->angefordertAm) {
            $this->logger->info('Neu bewerten übersprungen: Sichtung {sichtung} ist seit dem Wunsch schon bewertet.', $kontext);

            return;
        }
        $zustand = $this->llm->zustand($sichtung->getJobsuchender());
        if (!$zustand->istBereit()) {
            $this->logger->info('Neu bewerten übersprungen, Sichtung {sichtung}: {grund}', $kontext + ['grund' => $zustand->hinweis()]);

            return;
        }

        try {
            $ergebnis = $this->bewerten->bewerten($sichtung);
        } catch (GuthabenAufgebraucht $e) {
            $this->spaeterNachholen($nachricht, $e->bis);
            $this->logger->info('Sichtung {sichtung} wird nach der Pause neu bewertet: {grund}', $kontext + ['grund' => $e->getMessage()]);

            return;
        } catch (LlmPausiert $e) {
            $this->spaeterNachholen($nachricht, Kalendertag::naechsterBeginn($this->uhr->now()));
            $this->logger->info('Sichtung {sichtung} wird am nächsten Tag neu bewertet: {grund}', $kontext + ['grund' => $e->getMessage()]);

            return;
        }

        match ($ergebnis->ausgang) {
            Bewertungsausgang::Bewertet => $this->logger->info('Sichtung {sichtung} neu bewertet: Score {score}.', $kontext + ['score' => $ergebnis->bewertung?->getScore()]),
            Bewertungsausgang::OhneKandidatenprofil => $this->logger->info('Sichtung {sichtung} nicht neu bewertet: kein Kandidatenprofil oder leerer Lebenslauf.', $kontext),
            Bewertungsausgang::NichtBewertbar => $this->logger->info('Sichtung {sichtung} nicht neu bewertet: kein Treffer oder „Verworfen“ bzw. „Absage“.', $kontext),
            Bewertungsausgang::Fehler => null,
        };

        if (Bewertungsausgang::Fehler !== $ergebnis->ausgang) {
            return;
        }
        if ($ergebnis->istVoruebergehenderFehler()) {
            throw new VoruebergehenderBewertungsfehler(\sprintf('Sichtung %d nicht neu bewertet: %s', $nachricht->sichtungId, $ergebnis->fehler));
        }

        // Llm bzw. Bewerten haben den Fehler schon geloggt; ein neuer Versuch brächte dasselbe.
        $this->logger->info('Sichtung {sichtung} nicht neu bewertet, keine Wiederholung: {fehler}', $kontext + ['fehler' => $ergebnis->fehler]);
    }

    private function spaeterNachholen(TrefferNeuBewerten $nachricht, \DateTimeImmutable $ab): void
    {
        $jetzt = $this->uhr->now();
        $wartezeitMs = max(0, (int) ceil(((float) $ab->format('U.u') - (float) $jetzt->format('U.u')) * 1000));

        $this->bus->dispatch($nachricht, [new DelayStamp($wartezeitMs)]);
    }
}

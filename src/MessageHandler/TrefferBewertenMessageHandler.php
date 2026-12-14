<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\TrefferBewerten;
use App\Repository\BewertungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Bewertung\VoruebergehenderBewertungsfehler;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmPausiert;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Pipeline-Schritt 5 (Konzept § 3 „Bewerten und Nachholen“, § 4.6): bewertet einen neuen Treffer, aber nur, wenn er
 * noch keine Bewertung hat. So erzeugt eine wiederholte Message keine zweite Bewertung, und ein Treffer, der
 * zwischendurch keiner war, wird nicht erneut bewertet.
 *
 * Bewertet wird nur mit dem eigenen, gültigen API-Key des Jobsuchenden und nur Treffer, die nach dem Hinterlegen
 * dieses Keys entstanden sind (ADR 0006, K7), sonst über eine aktive KI-Freigabe nur Treffer nach der Zustimmung
 * (ADR 0008). Ohne Key, mit ungültigem oder nicht entschlüsselbarem Key, bei ruhender oder beendeter Freigabe, bei
 * erreichtem Tageslimit und bei aufgebrauchtem Guthaben findet kein Call statt und die Message endet ohne Fehler; was
 * liegen bleibt, holt der Scheduler stündlich nach (BewertungenNachholenMessageHandler). Ein vorübergehender Fehler
 * des Anbieters wirft VoruebergehenderBewertungsfehler, damit der Messenger wiederholt; eine ungültige oder
 * unbrauchbare Antwort und ein abgewiesener Key werden nur geloggt, ein neuer Versuch brächte dasselbe.
 */
#[AsMessageHandler]
final readonly class TrefferBewertenMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private BewertungRepository $bewertungen,
        private Llm $llm,
        private Bewerten $bewerten,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(TrefferBewerten $nachricht): void
    {
        $kontext = ['sichtung' => $nachricht->sichtungId];

        $sichtung = $this->entityManager->find(Sichtung::class, $nachricht->sichtungId);
        if (null === $sichtung) {
            $this->logger->info('Bewerten übersprungen: Sichtung {sichtung} gibt es nicht mehr.', $kontext);

            return;
        }
        if ($this->bewertungen->hatBewertung($sichtung)) {
            $this->logger->info('Bewerten übersprungen: Sichtung {sichtung} hat schon eine Bewertung.', $kontext);

            return;
        }
        $jobsuchender = $sichtung->getJobsuchender();
        $zustand = $this->llm->zustand($jobsuchender);
        if (!$zustand->istBereit()) {
            $this->logger->info('Bewerten übersprungen, Sichtung {sichtung}: {grund}', $kontext + ['grund' => $zustand->hinweis()]);

            return;
        }
        $ab = $zustand->ab;
        $trefferSeit = $sichtung->getTrefferSeit();
        if (null === $ab || null === $trefferSeit || $trefferSeit <= $ab) {
            $this->logger->info('Bewerten übersprungen: Sichtung {sichtung} wurde vor dem Hinterlegen des API-Keys bzw. vor der Zustimmung zur KI-Freigabe zum Treffer und wird nur von Hand bewertet.', $kontext);

            return;
        }

        try {
            $ergebnis = $this->bewerten->bewerten($sichtung);
        } catch (LlmPausiert $e) {
            $this->logger->info('Sichtung {sichtung} bleibt unbewertet: {grund}', $kontext + ['grund' => $e->getMessage()]);

            return;
        }

        match ($ergebnis->ausgang) {
            Bewertungsausgang::Bewertet => $this->logger->info('Sichtung {sichtung} bewertet: Score {score}.', $kontext + ['score' => $ergebnis->bewertung?->getScore()]),
            Bewertungsausgang::OhneKandidatenprofil => $this->logger->info('Sichtung {sichtung} nicht bewertet: kein Kandidatenprofil oder leerer Lebenslauf.', $kontext),
            Bewertungsausgang::NichtBewertbar => $this->logger->info('Sichtung {sichtung} nicht bewertet: kein Treffer oder „Verworfen“ bzw. „Absage“.', $kontext),
            Bewertungsausgang::Fehler => null,
        };

        if (Bewertungsausgang::Fehler !== $ergebnis->ausgang) {
            return;
        }
        if ($ergebnis->istVoruebergehenderFehler()) {
            throw new VoruebergehenderBewertungsfehler(\sprintf('Sichtung %d nicht bewertet: %s', $nachricht->sichtungId, $ergebnis->fehler));
        }

        // Llm bzw. Bewerten haben den Fehler schon geloggt; nicht wiederholen, der Scheduler holt ihn später nach.
        $this->logger->info('Sichtung {sichtung} nicht bewertet, keine Wiederholung: {fehler}', $kontext + ['fehler' => $ergebnis->fehler]);
    }
}

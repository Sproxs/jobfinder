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
use App\Service\Llm\TageslimitErreicht;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Pipeline-Schritt 5 (Konzept § 3 „Bewerten und Nachholen“, § 4.6): bewertet einen neuen Treffer, aber nur, wenn er
 * noch keine Bewertung hat. So erzeugt eine wiederholte Message keine zweite Bewertung, und ein Treffer, der
 * zwischendurch keiner war, wird nicht erneut bewertet.
 *
 * Was liegen bleibt, holt der Scheduler stündlich nach (BewertungenNachholenMessageHandler): Ohne eingerichtetes
 * LLM und bei erreichtem Tageslimit findet kein Call statt und die Message endet ohne Fehler. Ein vorübergehender
 * Fehler des Anbieters wirft VoruebergehenderBewertungsfehler, damit der Messenger wiederholt; eine ungültige oder
 * unbrauchbare Antwort wird nur geloggt, ein neuer Versuch brächte dasselbe.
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
        if (!$this->llm->istEingerichtet()) {
            $this->logger->info('Bewerten übersprungen: LLM nicht eingerichtet (ANTHROPIC_API_KEY ist leer).', $kontext);

            return;
        }

        try {
            $ergebnis = $this->bewerten->bewerten($sichtung);
        } catch (TageslimitErreicht $e) {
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

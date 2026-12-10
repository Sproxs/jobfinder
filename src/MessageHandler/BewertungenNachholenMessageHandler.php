<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BewertungenNachholen;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Bewertung\VoruebergehenderBewertungsfehler;
use App\Service\Llm\Llm;
use App\Service\Llm\TageslimitErreicht;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Stündliches Nachholen (Konzept § 3 „Bewerten und Nachholen“): bewertet Treffer ohne Bewertung aller
 * Jobsuchenden, älteste zuerst und nicht bei „Verworfen“ und „Absage“, solange das Tageslimit reicht. So werden die
 * Treffer aus der Zeit vor M4 bewertet und die, die am Limit oder an einem Fehler hängen geblieben sind.
 *
 * Jede Message bewertet den ältesten Treffer ohne Bewertung hinter dem zuletzt versuchten und schickt dann eine
 * neue für den nächsten an den Worker. Ein Treffer, der ohne Bewertung bleibt, hält die übrigen also nicht auf, und
 * Heartbeat, Quellenläufe und neue Treffer kommen zwischen zwei Calls an die Reihe, statt auf das ganze Nachholen
 * zu warten.
 *
 * Bei erreichtem Tageslimit, ohne eingerichtetes LLM und ohne weiteren Treffer endet das Nachholen ohne Fehler.
 * Wie beim Bewerten einzelner Treffer wirft ein vorübergehender Fehler des Anbieters VoruebergehenderBewertungsfehler,
 * damit der Messenger diesen Schritt wiederholt; jeder andere Fehler betrifft nur diesen Treffer und wird geloggt.
 */
#[AsMessageHandler]
final readonly class BewertungenNachholenMessageHandler
{
    public function __construct(
        private SichtungRepository $sichtungen,
        private Llm $llm,
        private Bewerten $bewerten,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(BewertungenNachholen $nachricht): void
    {
        if (!$this->llm->istEingerichtet()) {
            $this->logger->info('Bewertungen nachholen beendet: LLM nicht eingerichtet (ANTHROPIC_API_KEY ist leer).');

            return;
        }
        if ($this->llm->restHeute() <= 0) {
            $this->logger->info('Bewertungen nachholen beendet: Tageslimit für LLM-Calls erreicht.');

            return;
        }

        $sichtung = $this->sichtungen->aeltesterTrefferOhneBewertung($nachricht->nachTrefferSeit, $nachricht->nachSichtungId);
        if (null === $sichtung) {
            $this->logger->info('Bewertungen nachholen beendet: kein weiterer Treffer ohne Bewertung.');

            return;
        }
        $sichtungId = $sichtung->getId();
        $trefferSeit = $sichtung->getTrefferSeit();
        \assert(null !== $sichtungId && null !== $trefferSeit);
        $kontext = ['sichtung' => $sichtungId];

        try {
            $ergebnis = $this->bewerten->bewerten($sichtung);
        } catch (TageslimitErreicht $e) {
            $this->logger->info('Bewertungen nachholen beendet, Sichtung {sichtung} bleibt unbewertet: {grund}', $kontext + ['grund' => $e->getMessage()]);

            return;
        }

        if (Bewertungsausgang::Fehler === $ergebnis->ausgang) {
            if ($ergebnis->istVoruebergehenderFehler()) {
                throw new VoruebergehenderBewertungsfehler(\sprintf('Bewertungen nachholen: Sichtung %d nicht bewertet: %s', $sichtungId, $ergebnis->fehler));
            }
            // Llm bzw. Bewerten haben den Fehler schon geloggt; die nächste Stunde versucht diesen Treffer wieder.
            $this->logger->info('Bewertungen nachholen: Sichtung {sichtung} nicht bewertet, weiter mit dem nächsten Treffer: {fehler}', $kontext + ['fehler' => $ergebnis->fehler]);
        }

        $this->bus->dispatch(new BewertungenNachholen($trefferSeit, $sichtungId));
    }
}

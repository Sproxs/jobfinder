<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BewertungenNachholen;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Llm\Llm;
use App\Service\Llm\TageslimitErreicht;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stündliches Nachholen (Konzept § 3 „Bewerten und Nachholen“): bewertet Treffer ohne Bewertung aller
 * Jobsuchenden, älteste zuerst und nicht bei „Verworfen“ und „Absage“, solange das Tageslimit reicht. So werden die
 * Treffer aus der Zeit vor M4 bewertet und die, die am Limit oder an einem Fehler hängen geblieben sind.
 *
 * Der Lauf endet ohne Fehler, auch bei erreichtem Tageslimit; was offen bleibt, holt der nächste nach. Eine
 * ungültige oder unbrauchbare Antwort betrifft nur diesen Treffer, es geht mit dem nächsten weiter. Bei einem
 * vorübergehenden Fehler des Anbieters endet der Lauf, damit ein Ausfall nicht das Tageslimit aufbraucht.
 */
#[AsMessageHandler]
final readonly class BewertungenNachholenMessageHandler
{
    public function __construct(
        private SichtungRepository $sichtungen,
        private Llm $llm,
        private Bewerten $bewerten,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(BewertungenNachholen $nachricht): void
    {
        if (!$this->llm->istEingerichtet()) {
            $this->logger->info('Bewertungen nachholen übersprungen: LLM nicht eingerichtet (ANTHROPIC_API_KEY ist leer).');

            return;
        }
        if ($this->llm->restHeute() <= 0) {
            $this->logger->info('Bewertungen nachholen übersprungen: Tageslimit für LLM-Calls erreicht.');

            return;
        }

        $treffer = $this->sichtungen->trefferOhneBewertung();
        $bewertet = 0;
        $fehler = 0;
        $offen = 0;

        foreach ($treffer as $nummer => $sichtung) {
            try {
                $ergebnis = $this->bewerten->bewerten($sichtung);
            } catch (TageslimitErreicht) {
                $offen = \count($treffer) - $nummer;
                break;
            }

            if (Bewertungsausgang::Bewertet === $ergebnis->ausgang) {
                ++$bewertet;
            } elseif (Bewertungsausgang::Fehler === $ergebnis->ausgang) {
                ++$fehler;
                if ($ergebnis->istVoruebergehenderFehler()) {
                    $offen = \count($treffer) - $nummer - 1;
                    $this->logger->warning('Bewertungen nachholen abgebrochen, der nächste Lauf versucht es wieder: {fehler}', ['fehler' => $ergebnis->fehler]);
                    break;
                }
            }
        }

        $this->logger->info('Bewertungen nachgeholt: {treffer} Treffer ohne Bewertung, {bewertet} bewertet, {fehler} Fehler, {offen} offen für den nächsten Lauf.', [
            'treffer' => \count($treffer),
            'bewertet' => $bewertet,
            'fehler' => $fehler,
            'offen' => $offen,
        ]);
    }
}

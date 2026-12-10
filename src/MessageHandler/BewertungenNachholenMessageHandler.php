<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BewertungenNachholen;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Llm\Llm;
use App\Service\Llm\TageslimitErreicht;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stündliches Nachholen (Konzept § 3 „Bewerten und Nachholen“): bewertet Treffer ohne Bewertung aller
 * Jobsuchenden, älteste zuerst und nicht bei „Verworfen“ und „Absage“, solange das Tageslimit reicht. So werden die
 * Treffer aus der Zeit vor M4 bewertet und die, die am Limit oder an einem Fehler hängen geblieben sind.
 *
 * Der Lauf endet ohne Fehler, auch bei erreichtem Tageslimit; was offen bleibt, holt der nächste nach. Eine
 * ungültige oder unbrauchbare Antwort betrifft nur diesen Treffer, es geht mit dem nächsten weiter. Bei einem
 * vorübergehenden Fehler des Anbieters und bei einem Fehler, der jeden Call trifft (Zugang, Anfrage), endet der Lauf,
 * damit ein Ausfall oder ein falscher Key nicht das Tageslimit aufbraucht.
 *
 * Es gibt nur einen Worker: Damit Heartbeat, BA-Lauf und neue Treffer nicht lange warten, startet der Lauf nach
 * ZEITBUDGET_SEKUNDEN keinen weiteren Call mehr. Ein laufender Call wird nicht abgebrochen; mit Timeout und
 * Wiederholungen des SDK (bis zu 3 × 120 s) belegt der Lauf den Worker also höchstens rund 11 Minuten, weniger als
 * die 15 Minuten, nach denen die Statusseite den Heartbeat als überfällig zeigt.
 */
#[AsMessageHandler]
final readonly class BewertungenNachholenMessageHandler
{
    /** Nach so vielen Sekunden startet ein Lauf keinen weiteren Call; den Rest holt die nächste Stunde nach */
    public const int ZEITBUDGET_SEKUNDEN = 300;

    public function __construct(
        private SichtungRepository $sichtungen,
        private Llm $llm,
        private Bewerten $bewerten,
        private ClockInterface $uhr,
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
        $ende = $this->uhr->now()->modify(\sprintf('+%d seconds', self::ZEITBUDGET_SEKUNDEN));

        foreach ($treffer as $nummer => $sichtung) {
            if ($this->uhr->now() >= $ende) {
                $offen = \count($treffer) - $nummer;
                $this->logger->info('Bewertungen nachholen nach {sekunden} s beendet, der nächste Lauf macht weiter.', ['sekunden' => self::ZEITBUDGET_SEKUNDEN]);
                break;
            }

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
                if ($ergebnis->istVoruebergehenderFehler() || $ergebnis->istFehlerBeiJedemCall()) {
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

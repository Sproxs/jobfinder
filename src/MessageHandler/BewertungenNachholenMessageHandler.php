<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BewertungenNachholen;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Bewertung\VoruebergehenderBewertungsfehler;
use App\Service\Llm\Kalendertag;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmPausiert;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Stündliches Nachholen (Konzept § 3 „Bewerten und Nachholen“, ADR 0006): bewertet Treffer ohne Bewertung, älteste
 * zuerst und nicht bei „Verworfen“ und „Absage“. So werden die Treffer bewertet, die am Limit oder an einem Fehler
 * hängen geblieben sind.
 *
 * Nachgeholt werden nur Treffer von Jobsuchenden mit gültigem API-Key, die nach dem Hinterlegen des Keys entstanden
 * sind (K7), und nur, solange das eigene Tageslimit des Jobsuchenden reicht (wegen Guthaben abgelehnte Calls zählen
 * nicht, #285); jeder Call geht mit dessen eigenem
 * Key raus. Ohne gültigen eigenen Key gilt dasselbe für eine aktive KI-Freigabe (ADR 0008): Treffer nach der
 * Zustimmung, im Tageslimit der Freigabe, mit dem Key des Admins. Ältere Treffer bewertet der Jobsuchende von Hand.
 *
 * Jede Message bewertet den nächsten passenden Treffer hinter dem zuletzt versuchten und schickt dann eine neue für
 * den nächsten an den Worker. Ein Treffer, der ohne Bewertung bleibt, und ein Jobsuchender, dessen Limit erreicht
 * oder dessen Guthaben aufgebraucht ist, halten die übrigen also nicht auf, und Heartbeat, Quellenläufe und neue
 * Treffer kommen zwischen zwei Calls an die Reihe.
 *
 * Ohne weiteren passenden Treffer endet das Nachholen ohne Fehler. Wie beim Bewerten einzelner Treffer wirft ein
 * vorübergehender Fehler des Anbieters VoruebergehenderBewertungsfehler, damit der Messenger diesen Schritt
 * wiederholt; jeder andere Fehler betrifft nur diesen Treffer und wird geloggt.
 */
#[AsMessageHandler]
final readonly class BewertungenNachholenMessageHandler
{
    public function __construct(
        private SichtungRepository $sichtungen,
        private Llm $llm,
        private Bewerten $bewerten,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(BewertungenNachholen $nachricht): void
    {
        $sichtung = $this->sichtungen->naechsterTrefferZumNachholen(
            Kalendertag::beginn($this->uhr->now()),
            $this->llm->standardTageslimit(),
            $nachricht->nachTrefferSeit,
            $nachricht->nachSichtungId,
        );
        if (null === $sichtung) {
            $this->logger->info('Bewertungen nachholen beendet: kein weiterer Treffer ohne Bewertung, für den ein gültiger API-Key und das Tageslimit reichen.');

            return;
        }
        $sichtungId = $sichtung->getId();
        $trefferSeit = $sichtung->getTrefferSeit();
        \assert(null !== $sichtungId && null !== $trefferSeit);
        $kontext = ['sichtung' => $sichtungId, 'jobsuchender' => $sichtung->getJobsuchender()->getId()];

        // Die Abfrage liefert Treffer, die auf dem eigenen Key oder auf der KI-Freigabe in Frage kommen, weil SQL nicht
        // prüfen kann, ob sich der eigene Key entschlüsseln lässt. Welcher Weg gilt, entscheidet hier LlmWegwahl: Nur
        // Treffer nach dessen Grenze werden bewertet (K7, analog für die Freigabe „zugestimmt am“), ohne Weg keiner.
        $ab = $this->llm->zustand($sichtung->getJobsuchender())->ab;
        if (null === $ab || $trefferSeit <= $ab) {
            $this->logger->info('Bewertungen nachholen: Sichtung {sichtung} entstand nicht nach dem Hinterlegen des geltenden Keys bzw. der Zustimmung zur KI-Freigabe und wird nur von Hand bewertet.', $kontext);
            $this->bus->dispatch(new BewertungenNachholen($trefferSeit, $sichtungId));

            return;
        }

        try {
            $ergebnis = $this->bewerten->bewerten($sichtung);

            if (Bewertungsausgang::Fehler === $ergebnis->ausgang) {
                if ($ergebnis->istVoruebergehenderFehler()) {
                    throw new VoruebergehenderBewertungsfehler(\sprintf('Bewertungen nachholen: Sichtung %d nicht bewertet: %s', $sichtungId, $ergebnis->fehler));
                }
                // Llm bzw. Bewerten haben den Fehler schon geloggt; die nächste Stunde versucht diesen Treffer wieder.
                $this->logger->info('Bewertungen nachholen: Sichtung {sichtung} nicht bewertet, weiter mit dem nächsten Treffer: {fehler}', $kontext + ['fehler' => $ergebnis->fehler]);
            }
        } catch (LlmPausiert $e) {
            // Betrifft nur diesen Jobsuchenden; die Treffer der anderen gehen weiter.
            $this->logger->info('Bewertungen nachholen: Sichtung {sichtung} bleibt vorerst unbewertet, weiter mit dem nächsten Treffer: {grund}', $kontext + ['grund' => $e->getMessage()]);
        }

        $this->bus->dispatch(new BewertungenNachholen($trefferSeit, $sichtungId));
    }
}

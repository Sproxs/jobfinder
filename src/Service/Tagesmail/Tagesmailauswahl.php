<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use App\Repository\SichtungRepository;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Entfernungsmessung;
use App\Twig\StellenFilter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Wählt die Treffer für die Tagesmail eines Jobsuchenden aus (Konzept § 4.8, #259; Entscheidungen des PO vom
 * 25.12.2026):
 * - Treffer im Stand Neu, seit dem übergebenen Zeitpunkt Treffer, für ihn noch ausgeschrieben;
 * - nicht manuell aufgenommen („trotzdem aufnehmen“, „Stelle hinzufügen“) und nicht nur über eine eigene manuelle
 *   Anzeige: Die Stelle braucht eine aktive Anzeige einer anderen Quelle als „manuell“;
 * - aktuelle Bewertung mindestens Mindest-Score (Standard 70);
 * - Treffer ohne Bewertung nur, wenn sie nicht auf eine warten (bewertungAbWann()): bei Konten ohne KI alle, sonst
 *   nur die, die nicht nach dem aktuellen Key bzw. der Zustimmung zur KI-Freigabe Treffer wurden.
 *
 * Reihenfolge: Score absteigend, dann Treffer ohne Score, jeweils neueste zuerst. Höchstens HOECHSTENS_EINZELN
 * einzeln, der Rest als Zahl. Ändert nichts in der Datenbank.
 */
final readonly class Tagesmailauswahl
{
    public const int STANDARD_MINDEST_SCORE = 70;

    public const int HOECHSTENS_EINZELN = 15;

    public function __construct(
        private SichtungRepository $sichtungen,
        private BewertungRepository $bewertungen,
        private Entfernungsmessung $entfernungsmessung,
        private Llm $llm,
        private StellenFilter $stellenFilter,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
    ) {
    }

    /**
     * Die Treffer seit $seit, gleich ob schon für die Tagesmail geprüft (Vorschau, #259).
     */
    public function auswaehlen(Jobsuchender $jobsuchender, \DateTimeImmutable $seit, int $mindestScore = self::STANDARD_MINDEST_SCORE): Tagesmailinhalt
    {
        return $this->inhalt($jobsuchender, $seit, $mindestScore, $this->bewertungAbWann($jobsuchender), null);
    }

    /**
     * Ein Durchlauf der Tagesmail (#260): zuerst die Treffer seit $seit (dem letzten Einschalten), die noch nicht
     * geprüft sind und nicht auf ihre Bewertung warten, dann daraus der Inhalt der Mail. So steht in der Mail nur, was
     * danach als geprüft vermerkt wird, auch wenn zwischendurch eine Bewertung fertig wird. Ändert nichts in der
     * Datenbank.
     */
    public function fuerDurchlauf(Jobsuchender $jobsuchender, \DateTimeImmutable $seit, int $mindestScore = self::STANDARD_MINDEST_SCORE): Tagesmaildurchlauf
    {
        $bewertungAb = $this->bewertungAbWann($jobsuchender);
        $zuPruefen = $this->sichtungen->zuPruefenFuerTagesmail(
            $jobsuchender,
            $seit,
            false === $bewertungAb ? null : $bewertungAb,
            false === $bewertungAb,
        );

        return new Tagesmaildurchlauf($this->inhalt($jobsuchender, $seit, $mindestScore, $bewertungAb, $zuPruefen), $zuPruefen);
    }

    /**
     * @param list<int>|null $nurSichtungen
     */
    private function inhalt(Jobsuchender $jobsuchender, \DateTimeImmutable $seit, int $mindestScore, \DateTimeImmutable|false $bewertungAb, ?array $nurSichtungen): Tagesmailinhalt
    {
        [$treffer, $gesamt] = $this->sichtungen->fuerTagesmail(
            $jobsuchender,
            $seit,
            $mindestScore,
            false === $bewertungAb ? null : $bewertungAb,
            false === $bewertungAb,
            self::HOECHSTENS_EINZELN,
            $nurSichtungen,
        );

        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $treffer));
        $einzeln = [];
        foreach ($treffer as $sichtung) {
            $bewertung = $bewertungen[(int) $sichtung->getId()] ?? null;
            $ansicht = $sichtung->getStellenansicht();
            $gehalt = $this->stellenFilter->gehalt($ansicht);
            if ('–' === $gehalt) {
                $gehalt = null === $bewertung ? null : $this->stellenFilter->gehaltAusText($bewertung->getAusText());
            }

            $einzeln[] = new Tagesmailtreffer(
                (int) $sichtung->getId(),
                $bewertung?->getScore(),
                $ansicht->getTitel(),
                $ansicht->getFirma(),
                $this->entfernungsmessung->naechsterOrt($jobsuchender, $sichtung->getStelle())?->getLabel(),
                $sichtung->getEntfernungKm(),
                $ansicht->getArbeitsmodell(),
                $gehalt,
                $this->link('treffer_detail', ['id' => $sichtung->getId()]),
            );
        }

        return new Tagesmailinhalt($einzeln, $gesamt - \count($einzeln), $this->link('startseite', ['stand' => 'neu']));
    }

    /**
     * Ab wann neue Treffer des Jobsuchenden auf ihre Bewertung warten (Festlegung 3 aus der Planung, #259): der
     * Zeitpunkt, ab dem sein Weg zum LLM gilt (Hinterlegen des eigenen Keys bzw. Zustimmung zur KI-Freigabe).
     * Treffer bis dahin werden nicht automatisch bewertet und kommen ohne Score.
     *
     * false = Konto ohne KI: kein eigener Key hinterlegt und keine zugestimmte, nicht beendete KI-Freigabe, oder
     * Tageslimit 0 auf dem Weg, über den bewertet würde. Ein ungültiger oder nicht entschlüsselbarer Key, leeres
     * Guthaben oder eine ruhende Freigabe sind dagegen ein Ausfall: Die Treffer warten weiter.
     */
    public function bewertungAbWann(Jobsuchender $jobsuchender): \DateTimeImmutable|false
    {
        $weg = $this->llm->zustand($jobsuchender);
        $freigabe = $weg->freigabe;

        if ($weg->istBereit()) {
            $ab = $weg->ab;
            $tageslimit = $this->llm->tageslimit($jobsuchender);
        } elseif (null !== $freigabe && $freigabe->istZugestimmt()) {
            // Ruhende Freigabe: Sie wirkt wieder, sobald der Admin einen gültigen Key hat.
            $ab = $freigabe->getZugestimmtAm();
            $tageslimit = $freigabe->wirksamesTageslimit();
        } elseif (null !== $jobsuchender->getApiKeyVerschluesselt()) {
            // Hinterlegt, aber ungültig oder nicht entschlüsselbar
            $ab = $jobsuchender->getApiKeyHinterlegtAm();
            $tageslimit = $this->llm->eigenesTageslimit($jobsuchender);
        } else {
            return false;
        }

        if (null === $ab || $tageslimit <= 0) {
            return false;
        }

        return $ab;
    }

    /**
     * @param array<string, mixed> $parameter
     */
    private function link(string $route, array $parameter): string
    {
        return rtrim($this->basisAdresse, '/').$this->urlGenerator->generate($route, $parameter);
    }
}

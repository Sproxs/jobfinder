<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Termin;
use App\Repository\BewertungRepository;
use App\Repository\SichtungRepository;
use App\Repository\TerminRepository;
use App\Service\Bewerbung\Funkstille;
use App\Service\Llm\Kalendertag;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Entfernungsmessung;
use App\Twig\StellenFilter;
use Psr\Clock\ClockInterface;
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
 * einzeln, der Rest als Zahl.
 *
 * Dazu die Termine (#263): an allen Treffern des Jobsuchenden mit Datum von heute bis zum Tag der nächsten Mail
 * (Tagesmailtermin::naechsterMailtag()), beide eingeschlossen, außer an Treffern im Stand Verworfen oder Absage und
 * außer Terminen von heute, deren Uhrzeit vorbei ist. Sie hängen nicht vom Zeitpunkt der Treffer und nicht von der
 * Prüfung ab und können deshalb in mehreren Mails stehen.
 *
 * Dazu die Funkstille (#264): an Treffern im Stand Beworben (Funkstille, § 4.11), wenn sie nie gemeldet wurde oder nach der
 * letzten Meldung geendet und neu begonnen hat (Funkstille::zuMelden()). Wie die Termine unabhängig von den Treffern der Mail.
 *
 * Ändert nichts in der Datenbank.
 */
final readonly class Tagesmailauswahl
{
    public const int STANDARD_MINDEST_SCORE = 70;

    public const int HOECHSTENS_EINZELN = 15;

    public function __construct(
        private SichtungRepository $sichtungen,
        private BewertungRepository $bewertungen,
        private TerminRepository $termine,
        private Funkstille $funkstilleRegel,
        private ClockInterface $uhr,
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

        return new Tagesmailinhalt($einzeln, $gesamt - \count($einzeln), $this->link('startseite', ['stand' => 'neu']), $this->termine($jobsuchender), $this->funkstille($jobsuchender));
    }

    /**
     * Die Bewerbungen im Stand Beworben, an denen Funkstille besteht und noch zu melden ist (#264):
     * nie gemeldet, auch wenn sie schon beim Einschalten oder während einer Pause begann, oder nach der letzten Meldung
     * beendet (Nachfassen, Termin, Standwechsel) und neu begonnen. Längste Funkstille zuerst.
     *
     * @return list<Tagesmailfunkstille>
     */
    private function funkstille(Jobsuchender $jobsuchender): array
    {
        $beworben = array_values(array_filter(
            $this->sichtungen->bewerbungen($jobsuchender, false),
            static fn (Sichtung $sichtung): bool => Bewerbungsstand::Beworben === $sichtung->getBewerbungsstand(),
        ));
        $termine = $this->termine->vonSichtungen($beworben);
        $jetzt = $this->uhr->now();
        $zone = new \DateTimeZone(Kalendertag::ZEITZONE);

        $gefunden = [];
        foreach ($beworben as $sichtung) {
            $seit = $sichtung->getStandGeaendertAm();
            if (null === $seit) {
                continue;
            }
            $beginn = $this->funkstilleRegel->beginn(
                Bewerbungsstand::Beworben,
                $seit,
                array_map(static fn (Termin $termin): \DateTimeImmutable => $termin->getDatum(), $termine[(int) $sichtung->getId()] ?? []),
                $jetzt,
                $jobsuchender->getFunkstilleTage(),
            );
            if (null === $beginn || !Funkstille::zuMelden($beginn, $sichtung->getFunkstilleGemeldetAm(), $jobsuchender->getFunkstilleTage())) {
                continue;
            }
            $gefunden[] = [$beginn, $sichtung];
        }

        usort($gefunden, static fn (array $a, array $b): int => [$a[0], $a[1]->getId()] <=> [$b[0], $b[1]->getId()]);

        return array_map(function (array $eintrag) use ($zone): Tagesmailfunkstille {
            $sichtung = $eintrag[1];
            $ansicht = $sichtung->getStellenansicht();

            return new Tagesmailfunkstille(
                (int) $sichtung->getId(),
                $ansicht->getTitel(),
                $ansicht->getFirma(),
                ($sichtung->getStandGeaendertAm() ?? $eintrag[0])->setTimezone($zone)->format('d.m.Y'),
                $this->link('treffer_detail', ['id' => $sichtung->getId()]),
            );
        }, $gefunden);
    }

    /**
     * @return list<Tagesmailtermineintrag>
     */
    private function termine(Jobsuchender $jobsuchender): array
    {
        $jetzt = $this->uhr->now();
        $heute = Tagesmailtermin::fuer($jetzt)->tagesbeginn;
        $morgen = $heute->modify('+1 day')->format('Y-m-d');
        $bis = Tagesmailtermin::naechsterMailtag($jetzt, $jobsuchender->getTagesmailWochentage());

        $eintraege = [];
        foreach ($this->termine->vonJobsuchendemZwischen($jobsuchender, $heute, $bis) as $termin) {
            $stand = $termin->getSichtung()->getBewerbungsstand();
            if (Bewerbungsstand::Verworfen === $stand || Bewerbungsstand::Absage === $stand) {
                continue;
            }
            if (!$termin->istGanztaegig() && $termin->getBeginn() < $jetzt) {
                continue;
            }

            $ansicht = $termin->getSichtung()->getStellenansicht();
            $link = $termin->getLink();
            $eintraege[] = new Tagesmailtermineintrag(
                self::tag($termin, $heute->format('Y-m-d'), $morgen),
                $termin->getUhrzeit()?->format('H:i'),
                $termin->getArt()->bezeichnung(),
                $ansicht->getTitel(),
                $ansicht->getFirma(),
                null === $link ? $termin->getOrt() : null,
                $link,
                $this->link('treffer_detail', ['id' => $termin->getSichtung()->getId()]),
            );
        }

        return $eintraege;
    }

    /**
     * „heute“, „morgen“ oder Wochentag mit Datum, z. B. „Montag, 28.12.“.
     */
    private static function tag(Termin $termin, string $heute, string $morgen): string
    {
        $datum = $termin->getDatum();

        return match ($datum->format('Y-m-d')) {
            $heute => 'heute',
            $morgen => 'morgen',
            default => Tagesmailtermin::WOCHENTAGE[(int) $datum->format('N')].', '.$datum->format('d.m.'),
        };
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

<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;
use App\Entity\Versandmodus;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\Llm\Kalendertag;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * „Bewerben“ und „Stoppen“ an einem Treffer (Konzept § 4.12, #344).
 *
 * - **Bewerben** gibt es bei „Neu“ und „Gemerkt“. Ein Tipp genügt: Der Wunsch steht am Treffer
 *   (`bewerben_gewuenscht_am`), die Vorbereitung geht sofort an den Worker (Bewerbungsauswahl::nachBewerben()), ohne
 *   Mindest-Score; danach geht die Bewerbung von selbst raus, ohne Abstand und vor den übrigen (Versandabstand,
 *   AutomatischeBewerbungVersand). Ein Stopp ist damit aufgehoben. Hat der Treffer schon eine Bewerbung, gilt sie: eine
 *   gescheiterte oder liegengebliebene Vorbereitung geht weiter, eine versandfertige geht raus, eine wartende steht
 *   unter „Wartet auf dich“.
 * - **Rückfrage bei früherer Bewerbung an dieselbe Firma** (Regel 7, E10): Ging in den letzten 90 Tagen schon eine
 *   raus, fragt „Bewerben“ vorher nach (FirmaInNeunzigTagen). Nach dem Ja gilt `firma_bestaetigt_am`, und eine
 *   Bewerbung, die nur darauf wartete, ist wieder versandfertig.
 * - **Stoppen**, solange die automatische Bewerbung nicht verschickt ist: Sie geht nicht raus, und die Automatik fasst
 *   den Treffer nicht mehr an, bis der Jobsuchende „Bewerben“ tippt. „Verwerfen“ stoppt genauso
 *   (Bewerbungsstandwechsel).
 *
 * Ob das Konto freigegeben ist und den Versand eingeschaltet hat, prüft der Aufrufer (Bewerbungsauswahl::kontoBewirbt()).
 */
final readonly class Bewerben
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AutomatischeBewerbungRepository $bewerbungen,
        private Bewerbungsauswahl $auswahl,
        private Bewerbungsvorbereitung $vorbereitung,
        private FirmaInNeunzigTagen $firma,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Ob es „Bewerben“ gibt: Treffer bei „Neu“ oder „Gemerkt“, dessen Stelle für den Jobsuchenden noch ausgeschrieben
     * ist. Bei einer nicht mehr ausgeschriebenen Stelle wird weder vorbereitet noch verschickt (§ 4.12, „Welche
     * Treffer“, „Letzte Prüfung direkt vor dem Versand“); ein Wunsch bliebe also ohne Folge.
     */
    public static function moeglich(Sichtung $sichtung): bool
    {
        return self::imStandFuerBewerben($sichtung) && $sichtung->getStellenansicht()->istAusgeschrieben();
    }

    private static function imStandFuerBewerben(Sichtung $sichtung): bool
    {
        return $sichtung->istTreffer() && \in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true);
    }

    /**
     * Die frühere Bewerbung an dieselbe Firma, nach der „Bewerben“ vorher fragt; null = keine Rückfrage nötig.
     */
    public function rueckfrage(Sichtung $sichtung): ?FruehereBewerbung
    {
        return $this->firma->fruehere($sichtung, $this->uhr->now());
    }

    /**
     * Ob die Stelle ausgeschrieben ist, prüft der Aufrufer (moeglich()).
     *
     * @param bool $firmaBestaetigt der Jobsuchende hat die Rückfrage zur früheren Bewerbung an dieselbe Firma bestätigt
     *
     * @throws \LogicException wenn der Treffer nicht auf „Neu“ oder „Gemerkt“ steht
     */
    public function bewerben(Sichtung $sichtung, bool $firmaBestaetigt = false): void
    {
        $jetzt = $this->uhr->now();
        $sichtung->bewerbenWuenschen($jetzt, $firmaBestaetigt);
        $bewerbung = $this->bewerbungen->vonSichtung($sichtung);
        if ($firmaBestaetigt) {
            $bewerbung?->firmaBestaetigt($jetzt);
        }
        $this->entityManager->flush();

        if (null === $bewerbung) {
            $this->auswahl->nachBewerben($sichtung);

            return;
        }
        $liegengeblieben = AutomatischeBewerbungZustand::Gescheitert === $bewerbung->getZustand()
            || (AutomatischeBewerbungZustand::WirdVorbereitet === $bewerbung->getZustand() && !$bewerbung->laeuft($jetzt));
        if ($liegengeblieben && null === $this->vorbereitung->sperrgrund($sichtung)) {
            $this->vorbereitung->anstossen($sichtung);
        }
    }

    /**
     * Ob es „Stoppen“ gibt: Stand „Neu“ oder „Gemerkt“ (auch bei nicht mehr ausgeschriebener Stelle, denn wird sie wieder
     * ausgeschrieben, ginge die Bewerbung sonst raus), nicht schon gestoppt, und eine automatische Bewerbung, die noch
     * nicht verschickt ist und auch nicht gerade rausgeht, oder ein Wunsch, dessen Vorbereitung noch nicht begonnen hat.
     */
    public function stoppbar(Sichtung $sichtung): bool
    {
        return self::stoppbarMit($sichtung, $this->bewerbungen->vonSichtung($sichtung));
    }

    /**
     * Wie stoppbar(), mit der schon geladenen automatischen Bewerbung des Treffers (null = keine).
     */
    public static function stoppbarMit(Sichtung $sichtung, ?AutomatischeBewerbung $bewerbung): bool
    {
        if (!self::imStandFuerBewerben($sichtung) || $sichtung->istBewerbungGestoppt()) {
            return false;
        }
        if (null === $bewerbung) {
            return $sichtung->istBewerbenGewuenscht();
        }

        return !\in_array($bewerbung->getZustand(), [AutomatischeBewerbungZustand::Verschickt, AutomatischeBewerbungZustand::WirdVerschickt], true);
    }

    public function stoppen(Sichtung $sichtung): void
    {
        $sichtung->bewerbungStoppen($this->uhr->now());
        $this->entityManager->flush();
    }

    /**
     * Ob die Tagesgrenze des Kontos heute schon erreicht ist (im jeweiligen Versand gezählt, wie beim Versand); dann geht
     * eine Bewerbung nach „Bewerben“ am nächsten Tag als Erste raus (Regel 6, E9).
     */
    public function tagesgrenzeErreicht(Sichtung $sichtung): bool
    {
        $jobsuchender = $sichtung->getJobsuchender();

        return $this->bewerbungen->vermerkteSeit($jobsuchender, Kalendertag::beginn($this->uhr->now()), Versandmodus::Probelauf === $jobsuchender->getVersand())
            >= $jobsuchender->getBewerbungTagesgrenze();
    }
}

<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Jobsuchender;
use App\Service\Llm\Kalendertag;

/**
 * Bewerbungen gehen einzeln und zu krummen Uhrzeiten raus (Konzept § 4.12, #333; Entscheidungen E1 und E2 des PO vom
 * 31.12.2026):
 *
 * - **Morgens:** Je Konto und Tag geht die erste Mail frühestens zu einem zufälligen Zeitpunkt zwischen 7:01 und 7:15 Uhr
 *   (Europe/Berlin) raus. Er wird beim ersten Versuch des Tages einmal festgelegt und steht am Konto (`versandbeginn`).
 * - **Abstand:** Nach jeder verschickten Mail darf die nächste frühestens 3 bis 12 Minuten später raus, zufällig
 *   (`naechster_versand_ab` am Konto, gesetzt unter der Sperre des Vermerks).
 * - **Sofort:** Treffer mit Wunsch „Bewerben“ (#344; bis dahin Treffer bei „Interessant“) und mit „Abschicken“
 *   freigegebene Bewerbungen warten keinen Abstand ab, wenn sie am selben Tag in den Versandzeiten versandfertig wurden;
 *   vor dem Beginn geht auch von ihnen nichts raus. Liegengebliebenes (über Nacht fertig, wegen der Tagesgrenze liegen
 *   geblieben, aus dem Probelauf nachgeholt) geht immer mit Abstand; als Erstes des Tages, wenn der Wunsch gilt
 *   (Reihenfolge im Versand).
 */
final readonly class Versandabstand
{
    /** Der Beginn liegt so viele Minuten nach dem Beginn der Versandzeiten (7:00) oder später … */
    public const int BEGINN_FRUEHESTENS_MINUTEN = 1;

    /** … und höchstens so viele */
    public const int BEGINN_SPAETESTENS_MINUTEN = 15;

    public const int ABSTAND_MINDESTENS_MINUTEN = 3;
    public const int ABSTAND_HOECHSTENS_MINUTEN = 12;

    public function __construct(
        private Zufall $zufall,
    ) {
    }

    /**
     * Ob für heute noch kein Beginn am Konto steht (keiner oder einer von einem früheren Tag).
     */
    public static function beginnFehlt(Jobsuchender $jobsuchender, \DateTimeImmutable $jetzt): bool
    {
        $beginn = $jobsuchender->getVersandbeginn();

        return null === $beginn || $beginn < Versandzeit::beginnAm($jetzt);
    }

    /**
     * Legt den heutigen Beginn fest, wenn noch keiner steht; ein schon festgelegter bleibt.
     *
     * @return bool ob er jetzt festgelegt wurde
     */
    public function beginnFestlegen(Jobsuchender $jobsuchender, \DateTimeImmutable $jetzt): bool
    {
        if (!self::beginnFehlt($jobsuchender, $jetzt)) {
            return false;
        }
        $sekunden = $this->zufall->zwischen(self::BEGINN_FRUEHESTENS_MINUTEN * 60, self::BEGINN_SPAETESTENS_MINUTEN * 60);
        $jobsuchender->versandbeginnFestlegen(Versandzeit::beginnAm($jetzt)->modify(\sprintf('+%d seconds', $sekunden)));

        return true;
    }

    /**
     * Nach einer verschickten Mail (genauer: ihrem Vermerk): Ab wann die nächste raus darf.
     */
    public function nachVersand(Jobsuchender $jobsuchender, \DateTimeImmutable $am): void
    {
        $sekunden = $this->zufall->zwischen(self::ABSTAND_MINDESTENS_MINUTEN * 60, self::ABSTAND_HOECHSTENS_MINUTEN * 60);
        $jobsuchender->naechstenVersandFestlegen($am->modify(\sprintf('+%d seconds', $sekunden)));
    }

    /**
     * Ob diese Bewerbung jetzt rausgehen darf: nach dem heutigen Beginn und, wenn sie nicht sofort geht, nach dem Abstand.
     * Ohne heutigen Beginn nicht (erst beginnFestlegen()).
     */
    public static function darf(Jobsuchender $jobsuchender, AutomatischeBewerbung $bewerbung, \DateTimeImmutable $jetzt): bool
    {
        if (self::beginnFehlt($jobsuchender, $jetzt) || $jetzt < $jobsuchender->getVersandbeginn()) {
            return false;
        }
        if (self::sofort($bewerbung, $jetzt)) {
            return true;
        }
        $ab = $jobsuchender->getNaechsterVersandAb();

        return null === $ab || $jetzt >= $ab;
    }

    /**
     * Ob sie keinen Abstand abwartet (E2): versandfertig (nicht aus dem Probelauf nachgeholt), heute in den
     * Versandzeiten versandfertig geworden, und am Treffer gilt der Wunsch „Bewerben“ (#344) oder sie ist mit
     * „Abschicken“ freigegeben.
     */
    public static function sofort(AutomatischeBewerbung $bewerbung, \DateTimeImmutable $jetzt): bool
    {
        $versandfertigAm = $bewerbung->getVersandfertigAm();
        if (AutomatischeBewerbungZustand::Bereit !== $bewerbung->getZustand() || null === $versandfertigAm) {
            return false;
        }
        if (Kalendertag::beginn($versandfertigAm) != Kalendertag::beginn($jetzt) || !Versandzeit::erlaubt($versandfertigAm)) {
            return false;
        }

        return $bewerbung->getSichtung()->istBewerbenGewuenscht() || $bewerbung->istVonHandFreigegeben();
    }
}

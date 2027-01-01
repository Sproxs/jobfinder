<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Wartegrund;
use App\Service\AutomatischeBewerbung\Versandabstand;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\ZufallAttrappe;
use PHPUnit\Framework\TestCase;

/**
 * Bewerbungen einzeln und zu krummen Uhrzeiten (Konzept § 4.12, #333): Beginn je Konto und Tag zwischen 7:01 und 7:15,
 * danach 3 bis 12 Minuten Abstand; Wunsch „Bewerben“ (#344) und „Abschicken“ ohne Abstand, wenn am selben Tag in den
 * Versandzeiten versandfertig geworden. „Gemerkt“ allein wartet den Abstand ab wie „Neu“.
 */
final class VersandabstandTest extends TestCase
{
    private static function zeit(string $berlin): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($berlin, new \DateTimeZone('Europe/Berlin')))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function konto(): Jobsuchender
    {
        return new Jobsuchender('anna@example.org', self::zeit('2026-12-01 10:00'));
    }

    private static function bewerbung(Jobsuchender $konto, string $versandfertigAm, Bewerbungsstand $stand = Bewerbungsstand::Neu, bool $vonHand = false, bool $bewerben = false): AutomatischeBewerbung
    {
        $am = self::zeit('2026-12-01 10:00');
        $sichtung = new Sichtung($konto, new Stelle('Muster GmbH', 'PHP-Entwickler', $am), $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        if ($bewerben) {
            $sichtung->bewerbenWuenschen($am);
        }
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        if ($vonHand) {
            $bewerbung->abschliessen([Wartegrund::PruefungNichtBestanden], null, self::zeit($versandfertigAm));
            $bewerbung->freigeben('pruefsumme', self::zeit($versandfertigAm));
        } else {
            $bewerbung->abschliessen([], null, self::zeit($versandfertigAm));
        }

        return $bewerbung;
    }

    public function testDerBeginnLiegtZwischen701Und715UndWirdJeTagNurEinmalGewuerfelt(): void
    {
        $zufall = new ZufallAttrappe([7 * 60 + 13]);
        $abstand = new Versandabstand($zufall);
        $konto = self::konto();

        $abstand->beginnFestlegen($konto, self::zeit('2026-12-31 07:00:20'));
        self::assertEquals(self::zeit('2026-12-31 07:07:13'), $konto->getVersandbeginn());
        self::assertSame([[60, 15 * 60]], $zufall->aufrufe, 'in Sekunden nach 7:00, zwischen 7:01 und 7:15');

        // Jede weitere Prüfung desselben Tages behält ihn
        $abstand->beginnFestlegen($konto, self::zeit('2026-12-31 07:03:00'));
        $abstand->beginnFestlegen($konto, self::zeit('2026-12-31 21:59:00'));
        self::assertEquals(self::zeit('2026-12-31 07:07:13'), $konto->getVersandbeginn());
        self::assertCount(1, $zufall->aufrufe);

        // Am nächsten Tag neu
        $zufall->werte = [15 * 60];
        $abstand->beginnFestlegen($konto, self::zeit('2027-01-01 07:00:00'));
        self::assertEquals(self::zeit('2027-01-01 07:15:00'), $konto->getVersandbeginn());
    }

    public function testVorDemBeginnGehtNichtsRausAuchNichtNachBewerben(): void
    {
        $abstand = new Versandabstand(new ZufallAttrappe([10 * 60]));
        $konto = self::konto();
        $interessant = self::bewerbung($konto, '2026-12-31 07:00:30', bewerben: true);
        $abstand->beginnFestlegen($konto, self::zeit('2026-12-31 07:01:00'));

        self::assertTrue(Versandabstand::sofort($interessant, self::zeit('2026-12-31 07:05:00')));
        self::assertFalse(Versandabstand::darf($konto, $interessant, self::zeit('2026-12-31 07:09:59')));
        self::assertTrue(Versandabstand::darf($konto, $interessant, self::zeit('2026-12-31 07:10:00')));
    }

    public function testOhneFestgelegtenBeginnGehtNichtsRaus(): void
    {
        $konto = self::konto();
        $bewerbung = self::bewerbung($konto, '2026-12-30 20:00');

        self::assertFalse(Versandabstand::darf($konto, $bewerbung, self::zeit('2026-12-31 12:00')));

        // Ein Beginn von gestern gilt heute nicht
        (new Versandabstand(new ZufallAttrappe()))->beginnFestlegen($konto, self::zeit('2026-12-30 08:00'));
        self::assertFalse(Versandabstand::darf($konto, $bewerbung, self::zeit('2026-12-31 12:00')));
    }

    public function testNachJederMailWartetDieNaechsteDreiBisZwoelfMinuten(): void
    {
        $zufall = new ZufallAttrappe([60, 4 * 60 + 7]);
        $abstand = new Versandabstand($zufall);
        $konto = self::konto();
        $bewerbung = self::bewerbung($konto, '2026-12-30 20:00');
        $abstand->beginnFestlegen($konto, self::zeit('2026-12-31 07:00'));
        self::assertTrue(Versandabstand::darf($konto, $bewerbung, self::zeit('2026-12-31 07:01:00')));

        $abstand->nachVersand($konto, self::zeit('2026-12-31 07:01:00'));

        self::assertSame([3 * 60, 12 * 60], $zufall->aufrufe[1], 'Abstand in Sekunden');
        self::assertEquals(self::zeit('2026-12-31 07:05:07'), $konto->getNaechsterVersandAb());
        self::assertFalse(Versandabstand::darf($konto, $bewerbung, self::zeit('2026-12-31 07:05:06')));
        self::assertTrue(Versandabstand::darf($konto, $bewerbung, self::zeit('2026-12-31 07:05:07')));
    }

    public function testBewerbenUndAbschickenWartenKeinenAbstandAbWennHeuteInDenVersandzeitenVersandfertigGemerktSchon(): void
    {
        $abstand = new Versandabstand(new ZufallAttrappe([60, 12 * 60]));
        $konto = self::konto();
        $abstand->beginnFestlegen($konto, self::zeit('2026-12-31 07:00'));
        $abstand->nachVersand($konto, self::zeit('2026-12-31 10:00'));
        $jetzt = self::zeit('2026-12-31 10:01');

        $gewuenscht = self::bewerbung($konto, '2026-12-31 09:30', bewerben: true);
        $gemerktGewuenscht = self::bewerbung($konto, '2026-12-31 09:30', Bewerbungsstand::Interessant, bewerben: true);
        $abgeschickt = self::bewerbung($konto, '2026-12-31 09:30', vonHand: true);
        $neu = self::bewerbung($konto, '2026-12-31 09:30');
        $gemerkt = self::bewerbung($konto, '2026-12-31 09:30', Bewerbungsstand::Interessant);
        self::assertTrue(Versandabstand::darf($konto, $gewuenscht, $jetzt));
        self::assertTrue(Versandabstand::darf($konto, $gemerktGewuenscht, $jetzt));
        self::assertTrue(Versandabstand::darf($konto, $abgeschickt, $jetzt));
        self::assertFalse(Versandabstand::darf($konto, $neu, $jetzt), 'ohne eigenes Zutun wartet sie den Abstand ab');
        self::assertFalse(Versandabstand::darf($konto, $gemerkt, $jetzt), 'gemerkt ohne „Bewerben“ auch (#344)');

        // Über Nacht oder gestern versandfertig: auch nach „Bewerben“ und „Abschicken“ mit Abstand
        self::assertFalse(Versandabstand::sofort(self::bewerbung($konto, '2026-12-31 06:59', bewerben: true), $jetzt));
        self::assertFalse(Versandabstand::sofort(self::bewerbung($konto, '2026-12-30 21:00', bewerben: true), $jetzt));
        self::assertFalse(Versandabstand::sofort(self::bewerbung($konto, '2026-12-30 22:30', vonHand: true), $jetzt));
        self::assertFalse(Versandabstand::darf($konto, self::bewerbung($konto, '2026-12-30 21:00', bewerben: true), $jetzt));
    }
}

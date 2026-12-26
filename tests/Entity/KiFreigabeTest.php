<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFunktion;
use PHPUnit\Framework\TestCase;

/**
 * Tageslimit, Funktionen, Zustimmung je Funktion und Ende einer KI-Freigabe (ADR 0008, #287).
 */
final class KiFreigabeTest extends TestCase
{
    public function testDasWirksameTageslimitIstDasDesAdminsOderDerKleinereWertDesJobsuchenden(): void
    {
        $freigabe = self::freigabe(50);
        self::assertSame(50, $freigabe->wirksamesTageslimit());

        $freigabe->tageslimitSenken(10);
        self::assertSame(10, $freigabe->wirksamesTageslimit());

        $freigabe->tageslimitSenken(null);
        self::assertSame(50, $freigabe->wirksamesTageslimit());
    }

    public function testDerJobsuchendeKannNichtUeberDasTageslimitDesAdminsGehen(): void
    {
        $freigabe = self::freigabe(50);

        $this->expectException(\InvalidArgumentException::class);
        $freigabe->tageslimitSenken(51);
    }

    public function testSenktDerAdminUnterDenWertDesJobsuchendenGiltSeiner(): void
    {
        $freigabe = self::freigabe(50);
        $freigabe->tageslimitSenken(20);

        $freigabe->tageslimitAendern(100);
        self::assertSame(20, $freigabe->wirksamesTageslimit(), 'ein kleinerer Wert des Jobsuchenden bleibt');

        $freigabe->tageslimitAendern(5);
        self::assertSame(5, $freigabe->wirksamesTageslimit());
        self::assertNull($freigabe->getTageslimitJobsuchender());
    }

    public function testEinNegativesTageslimitGibtEsNicht(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::freigabe(-1);
    }

    public function testBeimErteilenGeltenNurDieGewaehltenFunktionenUndErstDieZustimmungMachtSieWirksam(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Vorausfuellen]);
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->funktionen());
        self::assertFalse($freigabe->hatFunktion(KiFunktion::Bewerten));
        self::assertSame('2026-12-10 09:00', $freigabe->erteiltAmFuer(KiFunktion::Vorausfuellen)?->format('Y-m-d H:i'));
        self::assertNull($freigabe->erteiltAmFuer(KiFunktion::Bewerten));
        self::assertFalse($freigabe->istZugestimmtFuer(KiFunktion::Vorausfuellen));
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->wartendeFunktionen());

        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->zustimmen([KiFunktion::Vorausfuellen, KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-10 10:00:00')));
        self::assertSame([], $freigabe->zustimmen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-11 10:00:00')));
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Vorausfuellen));
        self::assertFalse($freigabe->istZugestimmtFuer(KiFunktion::Bewerten), 'eine nicht erteilte Funktion bekommt keine Zustimmung');
        self::assertSame('2026-12-10 10:00', $freigabe->zugestimmtAmFuer(KiFunktion::Vorausfuellen)?->format('Y-m-d H:i'), 'der erste Zeitpunkt bleibt');
        self::assertSame([], $freigabe->wartendeFunktionen());
    }

    public function testDieZustimmungGiltJeFunktionMitEigenemZeitpunktUndNurFuerDieGezeigten(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen]);

        $freigabe->zustimmen([KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-10 10:00:00'));
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Bewerten));
        self::assertFalse($freigabe->istZugestimmtFuer(KiFunktion::Vorausfuellen), 'nur die gezeigte Funktion');

        $freigabe->zustimmen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-12 08:00:00'));
        self::assertSame('2026-12-10 10:00', $freigabe->zugestimmtAmFuer(KiFunktion::Bewerten)?->format('Y-m-d H:i'));
        self::assertSame('2026-12-12 08:00', $freigabe->zugestimmtAmFuer(KiFunktion::Vorausfuellen)?->format('Y-m-d H:i'));
        self::assertSame([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], $freigabe->zugestimmteFunktionen());
    }

    public function testEineDazugeschalteteFunktionWartetAuchWennSieFrueherSchonFreigegebenWarUndDieAnderenLaufenWeiter(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen]);
        $freigabe->zustimmen(KiFunktion::cases(), new \DateTimeImmutable('2026-12-10 10:00:00'));

        self::assertSame([[], [KiFunktion::Vorausfuellen]], $freigabe->funktionenSetzen([KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-11 10:00:00')));
        self::assertFalse($freigabe->hatFunktion(KiFunktion::Vorausfuellen));
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Bewerten));

        self::assertSame([[KiFunktion::Vorausfuellen], []], $freigabe->funktionenSetzen([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-12 10:00:00')));
        self::assertFalse($freigabe->istZugestimmtFuer(KiFunktion::Vorausfuellen), 'neu zustimmen');
        self::assertSame('2026-12-12 10:00', $freigabe->erteiltAmFuer(KiFunktion::Vorausfuellen)?->format('Y-m-d H:i'));
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Bewerten), 'läuft ohne Unterbrechung weiter');
        self::assertSame('2026-12-10 10:00', $freigabe->zugestimmtAmFuer(KiFunktion::Bewerten)?->format('Y-m-d H:i'));
        self::assertSame('2026-12-10 09:00', $freigabe->erteiltAmFuer(KiFunktion::Bewerten)?->format('Y-m-d H:i'));

        self::assertSame([[], []], $freigabe->funktionenSetzen([KiFunktion::Vorausfuellen, KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-13 10:00:00')), 'unverändert');
    }

    public function testOhneFunktionGibtEsKeineFreigabe(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::freigabe(50, []);
    }

    public function testEineFunktionLaesstSichEinzelnEntfernen(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen]);

        self::assertTrue($freigabe->funktionEntfernen(KiFunktion::Bewerten));
        self::assertFalse($freigabe->funktionEntfernen(KiFunktion::Bewerten));
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->funktionen());

        $this->expectException(\LogicException::class);
        $freigabe->funktionEntfernen(KiFunktion::Vorausfuellen);
    }

    public function testWechseltDerAdminVonEinerFunktionZurAnderenGiltNurDieNeue(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten]);

        self::assertSame([[KiFunktion::Vorausfuellen], [KiFunktion::Bewerten]], $freigabe->funktionenSetzen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-11 10:00:00')));

        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->funktionen());
    }

    public function testEineBeendeteFreigabeWirktNichtUndEinNeuesErteilenBeginntVonVorn(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen]);
        $freigabe->zustimmen(KiFunktion::cases(), new \DateTimeImmutable('2026-12-10 10:00:00'));

        $freigabe->beenden(new \DateTimeImmutable('2026-12-12 10:00:00'));
        self::assertTrue($freigabe->istBeendet());
        self::assertFalse($freigabe->istZugestimmtFuer(KiFunktion::Bewerten), 'eine beendete Freigabe wirkt nicht');
        self::assertSame([], $freigabe->funktionen());

        $anderer = new Jobsuchender('andere@example.org', new \DateTimeImmutable());
        $freigabe->neuErteilen($anderer, 7, [KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-13 10:00:00'));
        self::assertFalse($freigabe->istBeendet());
        self::assertSame([KiFunktion::Bewerten], $freigabe->funktionen());
        self::assertFalse($freigabe->istZugestimmtFuer(KiFunktion::Bewerten), 'neu zustimmen');
        self::assertSame($anderer, $freigabe->getAdmin());
        self::assertSame(7, $freigabe->wirksamesTageslimit());
    }

    public function testEinerBeendetenFreigabeKannNiemandZustimmen(): void
    {
        $freigabe = self::freigabe(50);
        $freigabe->beenden(new \DateTimeImmutable('2026-12-12 10:00:00'));

        $this->expectException(\LogicException::class);
        $freigabe->zustimmen(KiFunktion::cases(), new \DateTimeImmutable('2026-12-12 11:00:00'));
    }

    public function testEineZeileDerVersionVorDenFunktionenGiltFuerBewertenUndVorausfuellenMitIhremStand(): void
    {
        // Wie die Version vor #287 sie anlegt (während des Deployments oder nach einem Rollback, Konzept § 4.10):
        // ohne Spalten je Funktion
        $freigabe = self::freigabe(50);
        foreach (['bewertenErteiltAm', 'bewertenZugestimmtAm', 'vorausfuellenErteiltAm', 'vorausfuellenZugestimmtAm'] as $spalte) {
            (new \ReflectionProperty(KiFreigabe::class, $spalte))->setValue($freigabe, null);
        }
        (new \ReflectionProperty(KiFreigabe::class, 'zugestimmtAm'))->setValue($freigabe, new \DateTimeImmutable('2026-12-10 10:00:00'));

        self::assertSame([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], $freigabe->funktionen());
        self::assertSame('2026-12-10 10:00', $freigabe->zugestimmtAmFuer(KiFunktion::Vorausfuellen)?->format('Y-m-d H:i'));
        self::assertSame('2026-12-10 09:00', $freigabe->erteiltAmFuer(KiFunktion::Bewerten)?->format('Y-m-d H:i'));

        // Die erste Änderung schreibt den Stand in die Spalten je Funktion
        $freigabe->funktionEntfernen(KiFunktion::Vorausfuellen);
        self::assertSame([KiFunktion::Bewerten], $freigabe->funktionen());
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Bewerten));
    }

    public function testErteiltDieVersionDavorNachEinemRollbackNeuGeltenDieAltenSpaltenJeFunktionNicht(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten]);
        $freigabe->zustimmen([KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-10 10:00:00'));
        // Wie die Version vor #287: beenden() setzt nur „beendet am“, neuErteilen() setzt „erteilt am“ neu, „beendet
        // am“ und „zugestimmt am“ auf null; die Spalten je Funktion kennt sie nicht (Konzept § 4.10)
        (new \ReflectionProperty(KiFreigabe::class, 'erteiltAm'))->setValue($freigabe, new \DateTimeImmutable('2026-12-12 09:00:00'));
        (new \ReflectionProperty(KiFreigabe::class, 'zugestimmtAm'))->setValue($freigabe, null);

        self::assertSame([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], $freigabe->funktionen(), 'die Version davor gibt alles frei');
        self::assertSame([], $freigabe->zugestimmteFunktionen(), 'die alte Zustimmung zum Bewerten gilt nicht');
        self::assertSame('2026-12-12 09:00', $freigabe->erteiltAmFuer(KiFunktion::Bewerten)?->format('Y-m-d H:i'));

        // Stimmt der Jobsuchende in der Version davor zu, gilt das für beide Funktionen
        (new \ReflectionProperty(KiFreigabe::class, 'zugestimmtAm'))->setValue($freigabe, new \DateTimeImmutable('2026-12-12 10:00:00'));
        self::assertSame([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], $freigabe->zugestimmteFunktionen());
        self::assertSame('2026-12-12 10:00', $freigabe->zugestimmtAmFuer(KiFunktion::Vorausfuellen)?->format('Y-m-d H:i'));

        // Die erste Änderung in der neuen Version schreibt diesen Stand in die Spalten je Funktion
        $freigabe->funktionEntfernen(KiFunktion::Vorausfuellen);
        self::assertSame([KiFunktion::Bewerten], $freigabe->zugestimmteFunktionen());
        self::assertSame('2026-12-12 10:00', $freigabe->zugestimmtAmFuer(KiFunktion::Bewerten)?->format('Y-m-d H:i'));
    }

    public function testIstZugestimmtAmLeerObwohlBeidenFunktionenZugestimmtIstGiltKeineZustimmung(): void
    {
        $freigabe = self::freigabe(50);
        $freigabe->zustimmen(KiFunktion::cases(), new \DateTimeImmutable('2026-12-10 10:00:00'));
        // Nur die Version davor leert „zugestimmt am“, obwohl beiden Funktionen zugestimmt ist (neuErteilen())
        (new \ReflectionProperty(KiFreigabe::class, 'zugestimmtAm'))->setValue($freigabe, null);

        self::assertSame([], $freigabe->zugestimmteFunktionen());
    }

    /**
     * Die Version vor #287 liest „zugestimmt am“ als Zustimmung zur ganzen Freigabe und schickt dann auch Vorausfüllen
     * über den Key des Admins (Konzept § 4.10). Die Spalte steht deshalb nur, wenn der Jobsuchende Bewerten und
     * Vorausfüllen zugestimmt hat, mit der späteren der beiden Zustimmungen; sonst ist sie leer.
     */
    public function testDieSpalteZugestimmtAmDerVersionDavorStehtNurBeiZustimmungZuBeidenFunktionen(): void
    {
        $zugestimmtAm = new \ReflectionProperty(KiFreigabe::class, 'zugestimmtAm');
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten]);
        $freigabe->zustimmen([KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-10 10:00:00'));
        self::assertNull($zugestimmtAm->getValue($freigabe), 'nur Bewerten freigegeben: die Version davor darf nicht vorausfüllen');
        self::assertSame([KiFunktion::Bewerten], $freigabe->zugestimmteFunktionen(), 'die neue Version bewertet trotzdem');

        $freigabe->funktionenSetzen(KiFunktion::cases(), new \DateTimeImmutable('2026-12-11 10:00:00'));
        self::assertNull($zugestimmtAm->getValue($freigabe), 'Vorausfüllen wartet auf Zustimmung');
        self::assertSame([KiFunktion::Bewerten], $freigabe->zugestimmteFunktionen());
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->wartendeFunktionen());

        $freigabe->zustimmen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-11 11:00:00'));
        self::assertEquals(new \DateTimeImmutable('2026-12-11 11:00:00'), $zugestimmtAm->getValue($freigabe), 'die spätere der beiden Zustimmungen');
        self::assertSame(KiFunktion::cases(), $freigabe->zugestimmteFunktionen());

        $freigabe->funktionEntfernen(KiFunktion::Vorausfuellen);
        self::assertNull($zugestimmtAm->getValue($freigabe));
        self::assertSame([KiFunktion::Bewerten], $freigabe->zugestimmteFunktionen());

        $freigabe = self::freigabe(50, [KiFunktion::Vorausfuellen]);
        $freigabe->zustimmen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-10 10:00:00'));
        self::assertNull($zugestimmtAm->getValue($freigabe), 'nur Vorausfüllen freigegeben: die Version davor darf nicht bewerten');
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->zugestimmteFunktionen());
    }

    /**
     * Ist „zugestimmt am“ leer, weil nicht beiden Funktionen zugestimmt ist, und stimmt der Jobsuchende in der Version
     * davor zu (dort: der ganzen Freigabe), ändert das in der neuen Version nichts: Sie gibt dadurch keine Funktion frei,
     * die der Admin nicht freigegeben hat, und nimmt keine Zustimmung an, die der Jobsuchende hier nicht gegeben hat.
     */
    public function testEineZustimmungInDerVersionDavorGibtInDerNeuenVersionNichtsFrei(): void
    {
        $freigabe = self::freigabe(50, [KiFunktion::Bewerten]);
        $freigabe->zustimmen([KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-10 10:00:00'));
        // Wie die Version vor #287: zustimmen() setzt „zugestimmt am“, wenn es leer ist
        (new \ReflectionProperty(KiFreigabe::class, 'zugestimmtAm'))->setValue($freigabe, new \DateTimeImmutable('2026-12-12 10:00:00'));

        self::assertSame([KiFunktion::Bewerten], $freigabe->funktionen());
        self::assertSame('2026-12-10 10:00', $freigabe->zugestimmtAmFuer(KiFunktion::Bewerten)?->format('Y-m-d H:i'));

        $freigabe = self::freigabe(50);
        $freigabe->zustimmen([KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-10 10:00:00'));
        (new \ReflectionProperty(KiFreigabe::class, 'zugestimmtAm'))->setValue($freigabe, new \DateTimeImmutable('2026-12-12 10:00:00'));

        self::assertSame([KiFunktion::Bewerten], $freigabe->zugestimmteFunktionen());
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->wartendeFunktionen());
    }

    /**
     * @param list<KiFunktion>|null $funktionen null = alle
     */
    private static function freigabe(int $tageslimit, ?array $funktionen = null): KiFreigabe
    {
        return new KiFreigabe(
            new Jobsuchender('anna@example.org', new \DateTimeImmutable()),
            new Jobsuchender('admin@example.org', new \DateTimeImmutable()),
            $tageslimit,
            $funktionen ?? KiFunktion::cases(),
            new \DateTimeImmutable('2026-12-10 09:00:00'),
        );
    }
}

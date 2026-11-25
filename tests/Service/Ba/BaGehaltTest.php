<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\BaGehalt;
use App\Service\Gehalt\Gehalt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BaGehaltTest extends TestCase
{
    private const string VERGUETUNG = __DIR__.'/../../Fixtures/ba/verguetung.json';

    /**
     * Jede der Kombinationen aus `tests/Fixtures/ba/verguetung.json` als eigener Fall.
     * Die erwarteten Werte stehen in der Regel ausgeschrieben im Provider.
     *
     * @param array<string, mixed> $angaben
     */
    #[DataProvider('verguetungAusFixture')]
    public function testLiestJedeVerguetungAusDerFixture(array $angaben, ?Gehalt $erwartet): void
    {
        self::assertEquals($erwartet, (new BaGehalt())->lesen($angaben));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?Gehalt}>
     */
    public static function verguetungAusFixture(): iterable
    {
        $inhalt = file_get_contents(self::VERGUETUNG);
        self::assertIsString($inhalt);
        $fixture = json_decode($inhalt, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);
        self::assertIsArray($fixture['werte']);

        foreach ($fixture['werte'] as $nr => $wert) {
            self::assertIsArray($wert);
            $angaben = $wert['angaben'];
            self::assertIsArray($angaben);
            /** @var array<string, mixed> $angaben */
            $name = \sprintf('#%02d %s', $nr, json_encode($angaben, \JSON_PRESERVE_ZERO_FRACTION));

            yield $name => [$angaben, self::erwartet($angaben)];
        }
    }

    /**
     * Die Regel aus dem Ticket, bewusst schlicht ausgeschrieben.
     *
     * @param array<string, mixed> $a
     */
    private static function erwartet(array $a): ?Gehalt
    {
        $faktor = 'STUNDENLOHN' === $a['verguetungsangabe'] ? 40 * 52 : 1;
        $hochgerechnet = 'STUNDENLOHN' === $a['verguetungsangabe'];

        return match ([$a['verguetungsangabe'], $a['artDerVerguetung'] ?? null]) {
            ['KEINE_ANGABEN', null] => null,
            ['JAHRESGEHALT', 'GEHALTSSPANNE'], ['STUNDENLOHN', 'GEHALTSSPANNE'] => new Gehalt(
                (int) round(self::zahl($a['gehaltsspanneVon']) * $faktor),
                (int) round(self::zahl($a['gehaltsspanneBis']) * $faktor),
                $hochgerechnet,
            ),
            ['JAHRESGEHALT', 'FESTGEHALT'], ['STUNDENLOHN', 'FESTGEHALT'] => new Gehalt(
                (int) round(self::zahl($a['festgehalt']) * $faktor),
                (int) round(self::zahl($a['festgehalt']) * $faktor),
                $hochgerechnet,
            ),
            default => self::fail('Unerwartete Kombination in der Fixture: '.json_encode($a)),
        };
    }

    private static function zahl(mixed $wert): float
    {
        self::assertTrue(\is_int($wert) || \is_float($wert));

        return (float) $wert;
    }

    public function testFixtureEnthaeltAlleBekanntenKombinationen(): void
    {
        $arten = [];
        foreach (self::verguetungAusFixture() as [$angaben]) {
            $angabe = $angaben['verguetungsangabe'] ?? null;
            $art = $angaben['artDerVerguetung'] ?? null;
            $arten[\sprintf('%s/%s', \is_string($angabe) ? $angabe : '-', \is_string($art) ? $art : '-')] = true;
        }
        ksort($arten);

        self::assertCount(92, iterator_to_array(self::verguetungAusFixture()));
        self::assertSame(
            ['JAHRESGEHALT/FESTGEHALT', 'JAHRESGEHALT/GEHALTSSPANNE', 'KEINE_ANGABEN/-', 'STUNDENLOHN/FESTGEHALT', 'STUNDENLOHN/GEHALTSSPANNE'],
            array_keys($arten),
        );
    }

    /**
     * @param array<string, mixed> $angaben
     */
    #[DataProvider('bekannt')]
    public function testLiestGehalt(array $angaben, int $min, int $max, bool $hochgerechnet): void
    {
        $gehalt = (new BaGehalt())->lesen($angaben);

        self::assertNotNull($gehalt);
        self::assertSame($min, $gehalt->min);
        self::assertSame($max, $gehalt->max);
        self::assertSame($hochgerechnet, $gehalt->hochgerechnet);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, int, bool}>
     */
    public static function bekannt(): iterable
    {
        yield 'Jahresgehalt als Spanne' => [
            ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 40000.0, 'gehaltsspanneBis' => 50000.0],
            40000, 50000, false,
        ];
        yield 'Jahresgehalt als Spanne mit ganzen Zahlen' => [
            ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 50000, 'gehaltsspanneBis' => 75000],
            50000, 75000, false,
        ];
        yield 'Jahresgehalt fest' => [
            ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 48000.0],
            48000, 48000, false,
        ];
        yield 'Jahresgehalt mit Cent wird auf ganze Euro gerundet' => [
            ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 45999.5],
            46000, 46000, false,
        ];
        yield 'Spanne mit gleichen Werten' => [
            ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 60000.0, 'gehaltsspanneBis' => 60000.0],
            60000, 60000, false,
        ];
        yield 'Stundenlohn als Spanne' => [
            ['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 16.0, 'gehaltsspanneBis' => 18.0],
            33280, 37440, true,
        ];
        yield 'Stundenlohn mit Cent (15,33 × 2080 = 31.886,40)' => [
            ['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 15.33, 'gehaltsspanneBis' => 15.67],
            31886, 32594, true,
        ];
        yield 'Stundenlohn fest als ganze Zahl' => [
            ['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 20],
            41600, 41600, true,
        ];
        yield 'Stundenlohn fest als Kommazahl' => [
            ['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 20.0],
            41600, 41600, true,
        ];
        yield 'weitere Felder der Anzeige stören nicht' => [
            ['titel' => 'Entwickler', 'verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 52000, 'gehaltsspanneVon' => 1.0],
            52000, 52000, false,
        ];
    }

    public function testGanzeZahlUndKommazahlErgebenDasselbe(): void
    {
        $leser = new BaGehalt();

        foreach ([['JAHRESGEHALT', 50000, 50000.0], ['STUNDENLOHN', 15, 15.0], ['STUNDENLOHN', 16, 16.0]] as [$angabe, $ganz, $komma]) {
            self::assertEquals(
                $leser->lesen(['verguetungsangabe' => $angabe, 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => $ganz]),
                $leser->lesen(['verguetungsangabe' => $angabe, 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => $komma]),
            );
            self::assertEquals(
                $leser->lesen(['verguetungsangabe' => $angabe, 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => $ganz, 'gehaltsspanneBis' => $ganz]),
                $leser->lesen(['verguetungsangabe' => $angabe, 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => $komma, 'gehaltsspanneBis' => $komma]),
            );
        }
    }

    /**
     * @param array<string, mixed> $angaben
     */
    #[DataProvider('unbekannt')]
    public function testUnbekannt(array $angaben): void
    {
        self::assertNull((new BaGehalt())->lesen($angaben));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unbekannt(): iterable
    {
        yield 'KEINE_ANGABEN' => [['verguetungsangabe' => 'KEINE_ANGABEN']];
        yield 'KEINE_ANGABEN trotz Beträgen' => [['verguetungsangabe' => 'KEINE_ANGABEN', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 50000]];
        yield 'keine Vergütungsfelder' => [[]];
        yield 'verguetungsangabe null' => [['verguetungsangabe' => null, 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 50000]];
        yield 'künftiges MONATSGEHALT' => [['verguetungsangabe' => 'MONATSGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 4000]];
        yield 'unbekannte verguetungsangabe' => [['verguetungsangabe' => 'WOCHENLOHN', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 800]];
        yield 'Kleinschreibung ist unbekannt' => [['verguetungsangabe' => 'jahresgehalt', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 50000]];
        yield 'artDerVerguetung fehlt' => [['verguetungsangabe' => 'JAHRESGEHALT', 'festgehalt' => 50000]];
        yield 'unbekannte artDerVerguetung' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'TARIF', 'festgehalt' => 50000]];
        yield 'Festgehalt fehlt' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT']];
        yield 'Festgehalt null' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => null]];
        yield 'Festgehalt 0' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 0]];
        yield 'Festgehalt 0.0' => [['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 0.0]];
        yield 'Festgehalt negativ' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => -50000]];
        yield 'Festgehalt als Text' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => '50000']];
        yield 'Festgehalt als Wahrheitswert' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => true]];
        yield 'Festgehalt unendlich' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => \INF]];
        yield 'Festgehalt NAN' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => \NAN]];
        yield 'Festgehalt statt Spanne' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'festgehalt' => 50000]];
        yield 'Spanne statt Festgehalt' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'gehaltsspanneVon' => 40000, 'gehaltsspanneBis' => 50000]];
        yield 'Spanne ohne Bis' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 40000.0]];
        yield 'Spanne ohne Von' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneBis' => 50000.0]];
        yield 'Spanne mit Von 0' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 0.0, 'gehaltsspanneBis' => 50000.0]];
        yield 'Spanne mit negativem Bis' => [['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 15.0, 'gehaltsspanneBis' => -1.0]];
        yield 'Spanne verkehrt herum' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 60000.0, 'gehaltsspanneBis' => 50000.0]];
        yield 'Betrag rundet auf 0' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 0.4]];
        yield 'Jahresgehalt passt nicht in die Datenbank' => [['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 3000000000.0]];
        yield 'hochgerechneter Stundenlohn passt nicht in die Datenbank' => [['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 15.0, 'gehaltsspanneBis' => 2000000.0]];
    }

    public function testGegenDasMindestgehaltZaehltDerObereWert(): void
    {
        $gehalt = (new BaGehalt())->lesen(
            ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 40000.0, 'gehaltsspanneBis' => 50000.0],
        );

        self::assertNotNull($gehalt);
        self::assertSame(50000, $gehalt->wertFuerMindestgehalt());
    }
}

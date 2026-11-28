<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Arbeitsmodell;
use App\Entity\RemoteModus;
use App\Service\Sichtung\Ortslage;
use App\Service\Sichtung\Ortsregel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tabelle „Ortskriterium nach Remote-Modus“ (Konzept § 4.5, ADR 0003): jede Zelle für jedes Arbeitsmodell,
 * im und außerhalb des Umkreises.
 */
final class OrtsregelTest extends TestCase
{
    private const int UMKREIS = 30;
    private const int IM_UMKREIS = 12;
    private const int AUSSERHALB = 142;

    /**
     * Pro Remote-Modus und Lage: welche Arbeitsmodelle durchkommen.
     *
     * @return array<string, array{RemoteModus, int, list<Arbeitsmodell>}>
     */
    private static function tabelle(): array
    {
        return [
            'egal, im Umkreis' => [RemoteModus::Egal, self::IM_UMKREIS, Arbeitsmodell::cases()],
            'egal, außerhalb' => [RemoteModus::Egal, self::AUSSERHALB, [Arbeitsmodell::Remote]],
            'remote oder hybrid, im Umkreis' => [RemoteModus::RemoteOderHybrid, self::IM_UMKREIS, [Arbeitsmodell::Remote, Arbeitsmodell::Hybrid, Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::Unbekannt]],
            'remote oder hybrid, außerhalb' => [RemoteModus::RemoteOderHybrid, self::AUSSERHALB, [Arbeitsmodell::Remote]],
            // „nur remote“ hat keinen Umkreis; die Entfernung spielt keine Rolle
            'nur remote, nah' => [RemoteModus::NurRemote, self::IM_UMKREIS, [Arbeitsmodell::Remote, Arbeitsmodell::HomeofficeMoeglich]],
            'nur remote, fern' => [RemoteModus::NurRemote, self::AUSSERHALB, [Arbeitsmodell::Remote, Arbeitsmodell::HomeofficeMoeglich]],
        ];
    }

    /**
     * @return iterable<string, array{RemoteModus, int, Arbeitsmodell, bool}>
     */
    public static function zellen(): iterable
    {
        foreach (self::tabelle() as $zelle => [$modus, $entfernung, $durchgelassen]) {
            foreach (Arbeitsmodell::cases() as $arbeitsmodell) {
                yield $zelle.', '.$arbeitsmodell->bezeichnung() => [$modus, $entfernung, $arbeitsmodell, \in_array($arbeitsmodell, $durchgelassen, true)];
            }
        }
    }

    #[DataProvider('zellen')]
    public function testJedeZelleDerTabelle(RemoteModus $modus, int $entfernung, Arbeitsmodell $arbeitsmodell, bool $bestanden): void
    {
        $grund = self::pruefen($modus, $arbeitsmodell, new Ortslage(true, true, $entfernung));

        if ($bestanden) {
            self::assertNull($grund);
        } else {
            self::assertNotNull($grund);
        }
    }

    public function testGenauAufDerGrenzeIstImUmkreis(): void
    {
        self::assertNull(self::pruefen(RemoteModus::Egal, Arbeitsmodell::Unbekannt, new Ortslage(true, true, self::UMKREIS)));
        self::assertNotNull(self::pruefen(RemoteModus::Egal, Arbeitsmodell::Unbekannt, new Ortslage(true, true, self::UMKREIS + 1)));
    }

    /**
     * @return iterable<string, array{RemoteModus, Arbeitsmodell, bool}>
     */
    public static function ohneWohnort(): iterable
    {
        foreach ([RemoteModus::Egal, RemoteModus::RemoteOderHybrid, RemoteModus::NurRemote] as $modus) {
            foreach (Arbeitsmodell::cases() as $arbeitsmodell) {
                $bestanden = RemoteModus::NurRemote !== $modus || \in_array($arbeitsmodell, [Arbeitsmodell::Remote, Arbeitsmodell::HomeofficeMoeglich], true);
                yield $modus->bezeichnung().', '.$arbeitsmodell->bezeichnung() => [$modus, $arbeitsmodell, $bestanden];
            }
        }
    }

    /**
     * Ohne Wohnort mit Koordinaten entfällt das Ortskriterium bei „egal“ und „remote oder hybrid“;
     * „nur remote“ gilt weiter.
     */
    #[DataProvider('ohneWohnort')]
    public function testOhneWohnortEntfaelltDasOrtskriteriumAusserBeiNurRemote(RemoteModus $modus, Arbeitsmodell $arbeitsmodell, bool $bestanden): void
    {
        foreach ([true, false] as $stelleHatKoordinaten) {
            $grund = self::pruefen($modus, $arbeitsmodell, new Ortslage(false, $stelleHatKoordinaten, null));

            if ($bestanden) {
                self::assertNull($grund);
            } else {
                self::assertSame(\sprintf('Arbeitsmodell %s (nur remote)', $arbeitsmodell->bezeichnung()), $grund);
            }
        }
    }

    /**
     * Hat kein Ort der Stelle Koordinaten, gilt sie als im Umkreis.
     *
     * @return iterable<string, array{RemoteModus, Arbeitsmodell, bool}>
     */
    public static function ohneKoordinaten(): iterable
    {
        foreach (self::tabelle() as $zelle => [$modus, $entfernung, $durchgelassen]) {
            if (self::IM_UMKREIS !== $entfernung) {
                continue;
            }
            foreach (Arbeitsmodell::cases() as $arbeitsmodell) {
                yield $zelle.', '.$arbeitsmodell->bezeichnung() => [$modus, $arbeitsmodell, \in_array($arbeitsmodell, $durchgelassen, true)];
            }
        }
    }

    #[DataProvider('ohneKoordinaten')]
    public function testOhneKoordinatenGiltDieStelleAlsImUmkreis(RemoteModus $modus, Arbeitsmodell $arbeitsmodell, bool $bestanden): void
    {
        $grund = self::pruefen($modus, $arbeitsmodell, new Ortslage(true, false, null));

        if ($bestanden) {
            self::assertNull($grund);
        } else {
            self::assertNotNull($grund);
            self::assertStringContainsString('Ort ohne Koordinaten', $grund);
        }
    }

    public function testFiltergrundAusserhalbNenntEntfernungUmkreisUndArbeitsmodell(): void
    {
        self::assertSame(
            '142 km entfernt (Umkreis 30 km), Arbeitsmodell unbekannt',
            self::pruefen(RemoteModus::Egal, Arbeitsmodell::Unbekannt, new Ortslage(true, true, 142)),
        );
        self::assertSame(
            '142 km entfernt (Umkreis 30 km), Arbeitsmodell Homeoffice möglich',
            self::pruefen(RemoteModus::RemoteOderHybrid, Arbeitsmodell::HomeofficeMoeglich, new Ortslage(true, true, 142)),
        );
    }

    public function testFiltergrundVorOrtImUmkreis(): void
    {
        self::assertSame(
            'Arbeitsmodell vor Ort, 12 km entfernt (Umkreis 30 km)',
            self::pruefen(RemoteModus::RemoteOderHybrid, Arbeitsmodell::VorOrt, new Ortslage(true, true, 12)),
        );
        self::assertSame(
            'Arbeitsmodell vor Ort, Ort ohne Koordinaten (gilt als im Umkreis 30 km)',
            self::pruefen(RemoteModus::RemoteOderHybrid, Arbeitsmodell::VorOrt, new Ortslage(true, false, null)),
        );
    }

    public function testFiltergrundNurRemote(): void
    {
        self::assertSame(
            'Arbeitsmodell unbekannt (nur remote), 142 km entfernt',
            self::pruefen(RemoteModus::NurRemote, Arbeitsmodell::Unbekannt, new Ortslage(true, true, 142)),
        );
        self::assertSame(
            'Arbeitsmodell hybrid (nur remote), Ort ohne Koordinaten',
            self::pruefen(RemoteModus::NurRemote, Arbeitsmodell::Hybrid, new Ortslage(true, false, null)),
        );
    }

    public function testOrtslageOhneWohnortOderKoordinatenHatKeineEntfernung(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Ortslage(true, false, 12);
    }

    public function testOrtslageMitWohnortUndKoordinatenBrauchtEineEntfernung(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Ortslage(true, true, null);
    }

    private static function pruefen(RemoteModus $modus, Arbeitsmodell $arbeitsmodell, Ortslage $lage): ?string
    {
        return (new Ortsregel())->grund($modus, $modus->hatUmkreis() ? self::UMKREIS : null, $arbeitsmodell, $lage);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewertung;

use App\Entity\Arbeitsmodell;
use App\Entity\Konfidenz;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Bewertung\UngueltigeBewertungsantwort;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BewertungsantwortTest extends TestCase
{
    public function testLiestEineVollstaendigeAntwort(): void
    {
        $antwort = Bewertungsantwort::pruefen(self::gueltig());

        self::assertSame(78, $antwort->score);
        self::assertSame('Symfony-Erfahrung direkt gefragt, hybrid.', $antwort->begruendung);
        self::assertSame(['Symfony', 'Hybrid'], $antwort->pro);
        self::assertSame(['5 Jahre Erfahrung gefordert'], $antwort->contra);
        self::assertSame(Konfidenz::Hoch, $antwort->konfidenz);
        self::assertSame(55000, $antwort->ausText->gehaltMin);
        self::assertSame(65000, $antwort->ausText->gehaltMax);
        self::assertSame(Arbeitsmodell::Hybrid, $antwort->ausText->arbeitsmodell);
        self::assertSame(['Symfony', 'Vue.js', 'Docker'], $antwort->ausText->techStack);
        self::assertSame('mid', $antwort->ausText->seniority);
    }

    public function testAlleAngabenAusDemTextSindOptional(): void
    {
        $ohneAusText = self::gueltig();
        unset($ohneAusText['aus_text']);
        $leer = self::gueltig(['aus_text' => []]);
        $mitNull = self::gueltig(['aus_text' => ['gehalt_min' => null, 'gehalt_max' => null, 'arbeitsmodell' => null, 'tech_stack' => null, 'seniority' => null]]);

        foreach ([$ohneAusText, $leer, $mitNull] as $daten) {
            $ausText = Bewertungsantwort::pruefen($daten)->ausText;

            self::assertNull($ausText->gehaltMin);
            self::assertNull($ausText->gehaltMax);
            self::assertNull($ausText->arbeitsmodell);
            self::assertSame([], $ausText->techStack);
            self::assertNull($ausText->seniority);
            self::assertTrue($ausText->istLeer());
        }
    }

    public function testEinzelneAngabenAusDemTextReichen(): void
    {
        $ausText = Bewertungsantwort::pruefen(self::gueltig(['aus_text' => ['gehalt_max' => 70000]]))->ausText;

        self::assertNull($ausText->gehaltMin);
        self::assertSame(70000, $ausText->gehaltMax);
        self::assertNull($ausText->arbeitsmodell);
        self::assertFalse($ausText->istLeer());
    }

    public function testScoreAnDenGrenzen(): void
    {
        self::assertSame(0, Bewertungsantwort::pruefen(self::gueltig(['score' => 0]))->score);
        self::assertSame(100, Bewertungsantwort::pruefen(self::gueltig(['score' => 100]))->score);
    }

    public function testJedeKonfidenzAusDerListe(): void
    {
        foreach (['niedrig' => Konfidenz::Niedrig, 'mittel' => Konfidenz::Mittel, 'hoch' => Konfidenz::Hoch] as $wert => $konfidenz) {
            self::assertSame($konfidenz, Bewertungsantwort::pruefen(self::gueltig(['konfidenz' => $wert]))->konfidenz);
        }
    }

    public function testJedesArbeitsmodellAusDemGlossar(): void
    {
        foreach ([Arbeitsmodell::Remote, Arbeitsmodell::Hybrid, Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::VorOrt] as $arbeitsmodell) {
            $ausText = Bewertungsantwort::pruefen(self::gueltig(['aus_text' => ['arbeitsmodell' => $arbeitsmodell->value]]))->ausText;

            self::assertSame($arbeitsmodell, $ausText->arbeitsmodell);
        }
    }

    public function testUnbekanntesArbeitsmodellIstKeineAngabe(): void
    {
        $ausText = Bewertungsantwort::pruefen(self::gueltig(['aus_text' => ['arbeitsmodell' => 'unbekannt']]))->ausText;

        self::assertNull($ausText->arbeitsmodell);
    }

    public function testTexteWerdenBereinigt(): void
    {
        $antwort = Bewertungsantwort::pruefen(self::gueltig([
            'begruendung' => "  Passt gut.\n",
            'pro' => [' Symfony ', '', 'Hybrid'],
            'contra' => ['  '],
            'aus_text' => ['tech_stack' => [' PHP', 'php', '', 'Docker '], 'seniority' => '  '],
        ]));

        self::assertSame('Passt gut.', $antwort->begruendung);
        self::assertSame(['Symfony', 'Hybrid'], $antwort->pro);
        self::assertSame([], $antwort->contra);
        self::assertSame(['PHP', 'Docker'], $antwort->ausText->techStack);
        self::assertNull($antwort->ausText->seniority);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function ungueltigeAntworten(): iterable
    {
        $ohne = static function (string $feld): array {
            $daten = self::gueltig();
            unset($daten[$feld]);

            return $daten;
        };

        yield 'Score fehlt' => [$ohne('score'), 'score'];
        yield 'Score über 100' => [self::gueltig(['score' => 101]), 'score'];
        yield 'Score negativ' => [self::gueltig(['score' => -1]), 'score'];
        yield 'Score mit Komma' => [self::gueltig(['score' => 78.5]), 'score'];
        yield 'Score als Kommazahl' => [self::gueltig(['score' => 78.0]), 'score'];
        yield 'Score als Text' => [self::gueltig(['score' => '78']), 'score'];
        yield 'Score als Wahrheitswert' => [self::gueltig(['score' => true]), 'score'];
        yield 'Begründung fehlt' => [$ohne('begruendung'), 'begruendung'];
        yield 'Begründung leer' => [self::gueltig(['begruendung' => '  ']), 'begruendung'];
        yield 'Begründung keine Zeichenkette' => [self::gueltig(['begruendung' => ['a']]), 'begruendung'];
        yield 'Pro fehlt' => [$ohne('pro'), 'pro'];
        yield 'Pro keine Liste' => [self::gueltig(['pro' => 'Symfony']), 'pro'];
        yield 'Pro mit Zahl' => [self::gueltig(['pro' => ['Symfony', 3]]), 'pro'];
        yield 'Contra als Objekt' => [self::gueltig(['contra' => ['a' => 'b']]), 'contra'];
        yield 'Konfidenz fehlt' => [$ohne('konfidenz'), 'konfidenz'];
        yield 'Konfidenz nicht in der Liste' => [self::gueltig(['konfidenz' => 'sehr hoch']), 'konfidenz'];
        yield 'Konfidenz groß geschrieben' => [self::gueltig(['konfidenz' => 'Hoch']), 'konfidenz'];
        yield 'Angaben aus dem Text als Liste' => [self::gueltig(['aus_text' => ['hybrid']]), 'aus_text'];
        yield 'Angaben aus dem Text als Text' => [self::gueltig(['aus_text' => 'hybrid']), 'aus_text'];
        yield 'Gehalt als Text' => [self::gueltig(['aus_text' => ['gehalt_min' => '55000']]), 'gehalt_min'];
        yield 'Gehalt null Euro' => [self::gueltig(['aus_text' => ['gehalt_max' => 0]]), 'gehalt_max'];
        yield 'Gehalt negativ' => [self::gueltig(['aus_text' => ['gehalt_min' => -100]]), 'gehalt_min'];
        yield 'Gehalt mit Komma' => [self::gueltig(['aus_text' => ['gehalt_min' => 55000.5]]), 'gehalt_min'];
        yield 'Gehalt min über max' => [self::gueltig(['aus_text' => ['gehalt_min' => 70000, 'gehalt_max' => 60000]]), 'gehalt_min'];
        yield 'Arbeitsmodell nicht im Glossar' => [self::gueltig(['aus_text' => ['arbeitsmodell' => 'teilweise remote']]), 'arbeitsmodell'];
        yield 'Tech-Stack als Text' => [self::gueltig(['aus_text' => ['tech_stack' => 'PHP, Symfony']]), 'tech_stack'];
        yield 'Tech-Stack mit Zahl' => [self::gueltig(['aus_text' => ['tech_stack' => ['PHP', 8]]]), 'tech_stack'];
        yield 'Seniority als Zahl' => [self::gueltig(['aus_text' => ['seniority' => 3]]), 'seniority'];
        yield 'Unbekanntes Feld' => [self::gueltig(['bewertung' => 'gut']), 'bewertung'];
        yield 'Unbekanntes Feld in den Angaben' => [self::gueltig(['aus_text' => ['branche' => 'IT']]), 'branche'];
    }

    /**
     * @param array<string, mixed> $daten
     */
    #[DataProvider('ungueltigeAntworten')]
    public function testUngueltigeAntwortWirdAbgelehnt(array $daten, string $feld): void
    {
        $this->expectException(UngueltigeBewertungsantwort::class);
        $this->expectExceptionMessage($feld);

        Bewertungsantwort::pruefen($daten);
    }

    public function testSchemaVerlangtDieFelderDerAntwort(): void
    {
        $schema = Bewertungsantwort::SCHEMA;

        self::assertSame('object', $schema['type']);
        self::assertSame(['additionalProperties' => false], array_intersect_key($schema, ['additionalProperties' => true]));
        self::assertSame(['score', 'begruendung', 'pro', 'contra', 'konfidenz', 'aus_text'], $schema['required']);
        self::assertSame(['niedrig', 'mittel', 'hoch'], $schema['properties']['konfidenz']['enum']);
        self::assertSame(array_map(static fn (Arbeitsmodell $a): string => $a->value, Arbeitsmodell::cases()), $schema['properties']['aus_text']['properties']['arbeitsmodell']['enum']);
        self::assertSame(['gehalt_min', 'gehalt_max', 'arbeitsmodell', 'tech_stack', 'seniority'], array_keys($schema['properties']['aus_text']['properties']));
        self::assertArrayNotHasKey('required', $schema['properties']['aus_text']);
    }

    /**
     * Die Beispielantwort aus Konzept § 4.6, einzelne Felder ersetzt.
     *
     * @param array<string, mixed> $ersetzen
     *
     * @return array<string, mixed>
     */
    private static function gueltig(array $ersetzen = []): array
    {
        return array_replace([
            'score' => 78,
            'begruendung' => 'Symfony-Erfahrung direkt gefragt, hybrid.',
            'pro' => ['Symfony', 'Hybrid'],
            'contra' => ['5 Jahre Erfahrung gefordert'],
            'konfidenz' => 'hoch',
            'aus_text' => [
                'gehalt_min' => 55000,
                'gehalt_max' => 65000,
                'arbeitsmodell' => 'hybrid',
                'tech_stack' => ['Symfony', 'Vue.js', 'Docker'],
                'seniority' => 'mid',
            ],
        ], $ersetzen);
    }
}

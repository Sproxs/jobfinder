<?php

declare(strict_types=1);

namespace App\Tests\Service\Arbeitnow;

use App\Entity\Arbeitsmodell;
use App\Service\Arbeitnow\ArbeitnowNormalisierung;
use App\Service\Arbeitnow\UnbrauchbareArbeitnowAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Normalisieren einer Arbeitnow-Anzeige (Konzept § 4.3 „Arbeitnow“, Felder laut docs/quellen.md). Die Einträge sind
 * im Test gebaut, mit den Feldern des Feeds.
 */
final class ArbeitnowNormalisierungTest extends TestCase
{
    public function testUebernimmtDieFelderDesFeeds(): void
    {
        $eintrag = self::eintrag();

        $anzeige = (new ArbeitnowNormalisierung())->normalisieren($eintrag);

        self::assertSame('arbeitnow', $anzeige->quelle);
        self::assertSame('php-entwickler-beispiel-gmbh-berlin-123', $anzeige->externeId);
        self::assertSame('Beispiel GmbH', $anzeige->firma);
        self::assertSame('PHP-Entwickler (m/w/d)', $anzeige->titel);
        self::assertSame('https://www.arbeitnow.com/jobs/companies/beispiel-gmbh/php-entwickler-beispiel-gmbh-berlin-123', $anzeige->url);
        self::assertEquals(new \DateTimeImmutable('@1766052000'), $anzeige->veroeffentlichtAm);
        self::assertSame(['eintrag' => $eintrag], $anzeige->rohdaten);
        self::assertEquals([new NormalisierterOrt('Berlin')], $anzeige->orte);
        self::assertSame(Arbeitsmodell::Unbekannt, $anzeige->arbeitsmodell);
        // Kein Gehaltsfeld, keine Branche, keine Vermittler-Flags
        self::assertNull($anzeige->gehaltMin);
        self::assertNull($anzeige->gehaltMax);
        self::assertFalse($anzeige->gehaltHochgerechnet);
        self::assertNull($anzeige->branche);
        self::assertNull($anzeige->istVermittlerstelle);
        self::assertNull($anzeige->hinzugefuegtVon);
    }

    public function testBeschreibungWirdAusDemHtmlZuMarkdown(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag([
            'description' => '<p>Wir suchen <strong>dich</strong>.</p><h2>Aufgaben</h2><ul><li>PHP &amp; Symfony</li><li>Tests</li></ul><script>alert(1)</script>',
        ]));

        self::assertSame("Wir suchen dich.\n\n## Aufgaben\n\n- PHP & Symfony\n- Tests", $anzeige->beschreibung);
    }

    public function testLeereBeschreibungIstUnbekannt(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['description' => '<p> </p>']));

        self::assertNull($anzeige->beschreibung);
    }

    public function testRemoteWirdArbeitsmodellRemote(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['remote' => true]));

        self::assertSame(Arbeitsmodell::Remote, $anzeige->arbeitsmodell);
    }

    public function testMehrereOrteGetrenntDurchSemikolon(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['location' => 'Berlin; München ;; Hamburg ']));

        self::assertEquals([new NormalisierterOrt('Berlin'), new NormalisierterOrt('München'), new NormalisierterOrt('Hamburg')], $anzeige->orte);
    }

    public function testDoppelterOrtZaehltEinmal(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['location' => 'Berlin;Berlin']));

        self::assertEquals([new NormalisierterOrt('Berlin')], $anzeige->orte);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function ohneOrt(): iterable
    {
        yield 'leer' => [['location' => '']];
        yield 'nur Leerraum und Trenner' => [['location' => ' ; ']];
        yield 'null' => [['location' => null]];
        yield 'fehlt' => [['location' => self::FEHLT]];
    }

    /**
     * Ohne Ort und nicht remote verwirft der Adapter die Anzeige (Konzept § 4.3, ADR 0003).
     *
     * @param array<string, mixed> $felder
     */
    #[DataProvider('ohneOrt')]
    public function testOhneOrtUndNichtRemoteWirdVerworfen(array $felder): void
    {
        $this->expectException(UnbrauchbareArbeitnowAnzeige::class);
        $this->expectExceptionMessage('ohne Ort und nicht remote');

        (new ArbeitnowNormalisierung())->normalisieren(self::eintrag($felder));
    }

    /**
     * @param array<string, mixed> $felder
     */
    #[DataProvider('ohneOrt')]
    public function testOhneOrtAberRemoteBleibt(array $felder): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag([...$felder, 'remote' => true]));

        self::assertSame([], $anzeige->orte);
        self::assertSame(Arbeitsmodell::Remote, $anzeige->arbeitsmodell);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unbrauchbar(): iterable
    {
        yield 'ohne slug' => [['slug' => self::FEHLT], 'ohne slug'];
        yield 'leerer slug' => [['slug' => ' '], 'ohne slug'];
        yield 'ohne Firma' => [['company_name' => self::FEHLT], 'ohne Firma'];
        yield 'ohne Titel' => [['title' => ''], 'ohne Titel'];
    }

    /**
     * @param array<string, mixed> $felder
     */
    #[DataProvider('unbrauchbar')]
    public function testOhneSlugFirmaOderTitelUnbrauchbar(array $felder, string $grund): void
    {
        $this->expectException(UnbrauchbareArbeitnowAnzeige::class);
        $this->expectExceptionMessage($grund);

        (new ArbeitnowNormalisierung())->normalisieren(self::eintrag($felder));
    }

    public function testOhneOderMitKaputtemDatumUnbekannt(): void
    {
        $normalisierung = new ArbeitnowNormalisierung();

        self::assertNull($normalisierung->normalisieren(self::eintrag(['created_at' => self::FEHLT]))->veroeffentlichtAm);
        self::assertNull($normalisierung->normalisieren(self::eintrag(['created_at' => 'gestern']))->veroeffentlichtAm);
    }

    public function testErstelltAmLiestDenUnixZeitstempel(): void
    {
        self::assertSame(1766052000, ArbeitnowNormalisierung::erstelltAm(self::eintrag())?->getTimestamp());
        self::assertNull(ArbeitnowNormalisierung::erstelltAm(self::eintrag(['created_at' => null])));
    }

    private const string FEHLT = "\0fehlt";

    /**
     * Ein Eintrag mit allen Feldern des Feeds; FEHLT entfernt ein Feld.
     *
     * @param array<string, mixed> $felder
     *
     * @return array<string, mixed>
     */
    private static function eintrag(array $felder = []): array
    {
        $eintrag = [
            'slug' => 'php-entwickler-beispiel-gmbh-berlin-123',
            'company_name' => 'Beispiel GmbH',
            'title' => 'PHP-Entwickler (m/w/d)',
            'description' => '<p>Text</p>',
            'remote' => false,
            'url' => 'https://www.arbeitnow.com/jobs/companies/beispiel-gmbh/php-entwickler-beispiel-gmbh-berlin-123',
            'tags' => ['IT'],
            'job_types' => ['Vollzeit'],
            'location' => 'Berlin',
            'created_at' => 1766052000,
            ...$felder,
        ];

        return array_filter($eintrag, static fn (mixed $wert): bool => self::FEHLT !== $wert);
    }
}

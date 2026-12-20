<?php

declare(strict_types=1);

namespace App\Tests\Service\Arbeitnow;

use App\Entity\Arbeitsmodell;
use App\Service\Arbeitnow\ArbeitnowNormalisierung;
use App\Service\Arbeitnow\UnbrauchbareArbeitnowAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Tests\Fixtures\ArbeitnowFixturesTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Normalisieren einer Arbeitnow-Anzeige (Konzept § 4.3 „Arbeitnow“, Felder laut docs/quellen.md): die gespeicherte
 * echte Seite aus tests/Fixtures/arbeitnow/ und im Test gebaute Einträge mit den Feldern des Feeds.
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

    /**
     * Manche Anzeigen liefern ihr HTML noch einmal als Entitäten kodiert (`&lt;p&gt;…`, im Feed vom 19.12.2026 35 von
     * 300), mit einem angehängten echten Absatz von Arbeitnow. Auch daraus wird Markdown ohne Tags.
     */
    public function testAlsEntitaetenKodiertesHtmlWirdAuchMarkdown(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag([
            'description' => '&lt;p&gt;Wir suchen &lt;strong&gt;dich&lt;/strong&gt;.&lt;/p&gt;&lt;h2&gt;Aufgaben&lt;/h2&gt;&lt;ul&gt;&lt;li&gt;PHP &amp;amp; Symfony&lt;/li&gt;&lt;/ul&gt;<p>Find <a href="https://www.arbeitnow.com">Jobs in Germany</a> on Arbeitnow</p>',
        ]));

        self::assertSame("Wir suchen dich.\n\n## Aufgaben\n\n- PHP & Symfony\n\nFind Jobs in Germany on Arbeitnow", $anzeige->beschreibung);
    }

    public function testSpitzeKlammernAlsTextBleibenErhalten(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag([
            'description' => '<p>Gehalt &lt; 60.000 € &amp; Code wie &lt;b&gt; gehört nicht hierher</p>',
        ]));

        self::assertSame('Gehalt < 60.000 € & Code wie <b> gehört nicht hierher', $anzeige->beschreibung);
    }

    /**
     * Die gespeicherte echte Seite: Anzeigen ohne Ort, die nicht remote sind, werden verworfen; alle anderen haben
     * Firma, Titel, Datum und eine Beschreibung ohne HTML.
     */
    public function testNormalisiertDieGespeicherteSeite(): void
    {
        $normalisierung = new ArbeitnowNormalisierung();
        $anzeigen = [];
        $verworfen = [];
        foreach (ArbeitnowFixturesTest::seite('seite-1.json')['data'] as $eintrag) {
            self::assertIsArray($eintrag);
            try {
                $anzeigen[] = $normalisierung->normalisieren($eintrag);
            } catch (UnbrauchbareArbeitnowAnzeige $e) {
                $verworfen[] = $e->getMessage();
            }
        }

        self::assertSame([
            'senior-forward-deployed-engineer-digital-ai-sovereignty-171841: ohne Ort und nicht remote',
            'freelance-brand-designer-ai-training-468142: ohne Ort und nicht remote',
        ], $verworfen);
        self::assertCount(11, $anzeigen);

        $orte = [];
        foreach ($anzeigen as $anzeige) {
            self::assertNotSame('', $anzeige->firma);
            self::assertNotSame('', $anzeige->titel);
            self::assertNotNull($anzeige->veroeffentlichtAm);
            self::assertNotNull($anzeige->beschreibung, $anzeige->externeId);
            self::assertDoesNotMatchRegularExpression('#</?(?:p|div|span|h\d|ul|li|strong|br|a)\b#i', $anzeige->beschreibung, $anzeige->externeId);
            self::assertStringNotContainsString('&lt;', $anzeige->beschreibung, $anzeige->externeId);
            $orte[$anzeige->externeId] = [array_map(static fn (NormalisierterOrt $ort): string => $ort->label, $anzeige->orte), $anzeige->arbeitsmodell];
        }

        self::assertSame([['Berlin', 'Munich'], Arbeitsmodell::Unbekannt], $orte['senior-account-executive-enterprise-sales-berlin-munich-195193']);
        self::assertSame([['Lyon 🇫🇷'], Arbeitsmodell::Unbekannt], $orte['senior-software-engineer-reporting-ia-f-h-lyon-307514']);
        // „Remote“ und „Homeoffice“ in `location` sind kein Ort
        self::assertSame([[], Arbeitsmodell::Remote], $orte['remote-junior-software-data-engineer-288655']);
        self::assertSame([[], Arbeitsmodell::Remote], $orte['remote-cloud-devsecops-engineer-software-supply-chain-security-bonn-410904']);
        self::assertSame('Senior Java Fullstack Developer (m/w/d)', $anzeigen[2]->titel);
        self::assertSame('virtual7 GmbH', $anzeigen[2]->firma);
        self::assertSame('https://www.arbeitnow.com/jobs/companies/virtual7-gmbh/senior-java-fullstack-developer-hamburg-322009', $anzeigen[2]->url);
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
     * @return iterable<string, array{string}>
     */
    public static function platzhalterStattOrt(): iterable
    {
        foreach (['Remote', 'remote', 'REMOTE', 'Homeoffice', 'Home Office', 'Home-Office', 'Remote job', 'Fully Remote', '100% Remote', 'Remote (EU)', 'Work from home', 'Anywhere', 'Poste à distance', 'Télétravail', 'Mobiles Arbeiten'] as $platzhalter) {
            yield $platzhalter => [$platzhalter];
        }
    }

    /**
     * Teile von `location` wie „Remote“ oder „Homeoffice“ sind kein Ort: Sie werden nicht geocodiert und stehen nicht
     * als Ort an der Stelle; bei einer Remote-Anzeige bleibt sie ohne Ort.
     */
    #[DataProvider('platzhalterStattOrt')]
    public function testPlatzhalterIstKeinOrt(string $platzhalter): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['location' => $platzhalter, 'remote' => true]));

        self::assertSame([], $anzeige->orte);
        self::assertSame(Arbeitsmodell::Remote, $anzeige->arbeitsmodell);
    }

    /**
     * Ist die Anzeige nicht remote, bleibt sie mit einem Platzhalter ohne Ort und wird verworfen (Konzept § 4.3).
     */
    #[DataProvider('platzhalterStattOrt')]
    public function testPlatzhalterOhneRemoteWirdVerworfen(string $platzhalter): void
    {
        $this->expectException(UnbrauchbareArbeitnowAnzeige::class);
        $this->expectExceptionMessage('ohne Ort und nicht remote');

        (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['location' => $platzhalter, 'remote' => false]));
    }

    public function testPlatzhalterNebenEinemOrtFaelltWeg(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['location' => 'Berlin; Remote; Homeoffice']));

        self::assertEquals([new NormalisierterOrt('Berlin')], $anzeige->orte);
    }

    /**
     * Nur ganze Teile sind Platzhalter; ein Ort, der ein solches Wort enthält, bleibt.
     */
    public function testOrtMitAehnlichemNamenBleibt(): void
    {
        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['location' => 'Remoteville; Homeofficestraße 1, Berlin']));

        self::assertEquals([new NormalisierterOrt('Remoteville'), new NormalisierterOrt('Homeofficestraße 1, Berlin')], $anzeige->orte);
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

    /**
     * `slug` und jeder Teil von `location` landen in Spalten mit höchstens 255 Zeichen (`Anzeige.externeId`,
     * `StellenOrt.label`). Ein längerer Wert würde den Lauf beim Speichern abbrechen, also wird die Anzeige verworfen
     * (im Lauf: übersprungen).
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function zuLang(): iterable
    {
        yield 'slug' => [['slug' => str_repeat('a', 256)], 'slug länger als 255 Zeichen'];
        yield 'slug mit Umlauten' => [['slug' => str_repeat('ä', 256)], 'slug länger als 255 Zeichen'];
        yield 'einziger Ort' => [['location' => str_repeat('B', 256)], 'Ort länger als 255 Zeichen'];
        yield 'ein Ort von mehreren' => [['location' => 'Berlin; '.str_repeat('ö', 256)], 'Ort länger als 255 Zeichen'];
        yield 'Ort einer Remote-Anzeige' => [['location' => str_repeat('B', 256), 'remote' => true], 'Ort länger als 255 Zeichen'];
    }

    /**
     * @param array<string, mixed> $felder
     */
    #[DataProvider('zuLang')]
    public function testZuLangerWertWirdVerworfen(array $felder, string $grund): void
    {
        $this->expectException(UnbrauchbareArbeitnowAnzeige::class);
        $this->expectExceptionMessage($grund);

        (new ArbeitnowNormalisierung())->normalisieren(self::eintrag($felder));
    }

    /**
     * Genau 255 Zeichen passen noch, gezählt in Zeichen, nicht in Bytes; Leerraum um den Teil zählt nicht mit.
     */
    public function testHoechstens255ZeichenBleiben(): void
    {
        $slug = str_repeat('ä', 255);
        $ort = str_repeat('ö', 255);

        $anzeige = (new ArbeitnowNormalisierung())->normalisieren(self::eintrag(['slug' => $slug, 'location' => 'Berlin;  '.$ort.'  ']));

        self::assertSame($slug, $anzeige->externeId);
        self::assertEquals([new NormalisierterOrt('Berlin'), new NormalisierterOrt($ort)], $anzeige->orte);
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

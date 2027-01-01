<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Adresstext;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Adressen auf abgerufenen Seiten der Firma (Originalanzeige, Webseite der Firma) für die Auswahl durch die KI (#364):
 * Überschrift des Abschnitts und höchstens 300 Zeichen Umgebung je Seite der Zeile (Regel 3), und Bewerbungs- oder
 * Personaladressen, die die Seite nur für Fragen zur Bewerbung nennt, sind unklar statt anderer Zweck, damit die KI sie
 * wählen darf (Regel 4, K5). Im Anzeigentext bleibt alles, wie es war.
 */
final class SeitenadressenTest extends TestCase
{
    private Bewerbungsadresssuche $suche;

    protected function setUp(): void
    {
        $this->suche = new Bewerbungsadresssuche();
    }

    public function testUeberschriftUndUmgebungHoechstens300ZeichenJeSeite(): void
    {
        $lang = str_repeat('Wir sind ein Team aus Menschen, die gern zusammen arbeiten. ', 20);
        $html = '<h1>Karriere bei der Muster GmbH</h1><p>'.$lang.'</p><h2>Ihr Kontakt</h2><p>Erika Beispiel, Personalreferentin</p>'
            .'<p>Fragen zur Bewerbung? jobs@muster-gmbh.example</p><p>Telefon 0000 000000</p><p>'.$lang.'</p>';

        $fund = $this->fund($this->suche->imAdresstext(Adresstext::ausHtml($html))->funde, 'jobs@muster-gmbh.example');

        self::assertSame('Fragen zur Bewerbung? jobs@muster-gmbh.example', $fund->fundstelle);
        self::assertSame('Ihr Kontakt', $fund->ueberschrift);
        self::assertLessThanOrEqual(Adressfund::UMGEBUNG_MAX, mb_strlen($fund->davor));
        self::assertLessThanOrEqual(Adressfund::UMGEBUNG_MAX, mb_strlen($fund->danach));
        self::assertStringEndsWith("Ihr Kontakt\nErika Beispiel, Personalreferentin", $fund->davor, 'direkt vor der Zeile, samt Namen des Ansprechpartners');
        self::assertStringStartsWith('…', $fund->davor, 'gekürzt, nicht die ganze Seite');
        self::assertStringStartsWith('Telefon 0000 000000', $fund->danach);
        self::assertStringEndsWith('…', $fund->danach);
        self::assertStringNotContainsString('Karriere bei der Muster GmbH', $fund->davor);
    }

    public function testKurzeSeiteGanzOhneKuerzung(): void
    {
        $html = '<p>Muster GmbH</p><p>Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p><p>Wir freuen uns.</p>';

        $fund = $this->fund($this->suche->imAdresstext(Adresstext::ausHtml($html))->funde, 'bewerbung@muster-gmbh.example');

        self::assertSame('', $fund->ueberschrift);
        self::assertSame('Muster GmbH', $fund->davor);
        self::assertSame('Wir freuen uns.', $fund->danach);
    }

    public function testImAnzeigentextKeineUmgebung(): void
    {
        $fund = $this->fund($this->suche->imText("## Kontakt\nMuster GmbH\nBewerbungen bitte an bewerbung@muster-gmbh.example senden.\nWir freuen uns.")->funde, 'bewerbung@muster-gmbh.example');

        self::assertSame(['', '', ''], [$fund->ueberschrift, $fund->davor, $fund->danach]);
    }

    public function testPersonaladresseNurFuerFragenZurBewerbungIstAufDerSeiteUnklar(): void
    {
        $html = '<p>Muster GmbH</p><form><button>Jetzt online bewerben</button></form><p>Fragen zur Bewerbung? jobs@muster-gmbh.example</p>';

        $ergebnis = $this->suche->imAdresstext(Adresstext::ausHtml($html));

        self::assertFalse($ergebnis->portalVerlangt, 'ein Formular allein schließt Mail nicht aus');
        self::assertSame(Adresseinordnung::Unklar, $this->fund($ergebnis->funde, 'jobs@muster-gmbh.example')->einordnung, 'K5: die KI darf sie wählen');
        self::assertSame(Adresseinordnung::AndererZweck, $this->fund($this->suche->imText('Fragen zur Bewerbung? jobs@muster-gmbh.example')->funde, 'jobs@muster-gmbh.example')->einordnung, 'im Anzeigentext unverändert');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function personaladressen(): iterable
    {
        yield 'jobs@' => ['Fragen zur Bewerbung? jobs@muster-gmbh.example', 'jobs@muster-gmbh.example'];
        yield 'karriere@ im Satz' => ['Bei Fragen zur Stelle wende dich an karriere@muster-gmbh.example.', 'karriere@muster-gmbh.example'];
        yield 'bewerbung@' => ['Haben Sie Fragen? bewerbung@muster-gmbh.example', 'bewerbung@muster-gmbh.example'];
        yield 'recruiting@' => ['Für Rückfragen: recruiting@muster-gmbh.example', 'recruiting@muster-gmbh.example'];
        yield 'personal@' => ['Auskunft gibt personal@muster-gmbh.example', 'personal@muster-gmbh.example'];
        yield 'personalabteilung@' => ['Fragen zur Bewerbung? personalabteilung@muster-gmbh.example', 'personalabteilung@muster-gmbh.example'];
    }

    #[DataProvider('personaladressen')]
    public function testPersonaladressenFuerFragen(string $zeile, string $adresse): void
    {
        $ergebnis = $this->suche->imAdresstext(Adresstext::ausHtml('<p>Muster GmbH</p><p>'.$zeile.'</p>'));

        self::assertSame(Adresseinordnung::Unklar, $this->fund($ergebnis->funde, $adresse)->einordnung);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function andererZweck(): iterable
    {
        yield 'info@ für Fragen' => ['Fragen zur Bewerbung? info@muster-gmbh.example', 'info@muster-gmbh.example'];
        yield 'kontakt@ für Fragen' => ['Fragen zur Bewerbung? kontakt@muster-gmbh.example', 'kontakt@muster-gmbh.example'];
        yield 'Datenschutz' => ['Fragen zum Datenschutz? jobs@muster-gmbh.example', 'jobs@muster-gmbh.example'];
        yield 'Datenschutz-Adresse' => ['Fragen zur Bewerbung? datenschutz@muster-gmbh.example', 'datenschutz@muster-gmbh.example'];
        yield 'Barrierefreiheit' => ['Fragen zur Barrierefreiheit? personal@muster-gmbh.example', 'personal@muster-gmbh.example'];
        yield 'fachliche Fragen' => ['Fachliche Fragen zur Stelle beantwortet jobs@muster-gmbh.example', 'jobs@muster-gmbh.example'];
        yield 'verneint' => ['Fragen gern an jobs@muster-gmbh.example, aber keine Bewerbungen an diese Adresse.', 'jobs@muster-gmbh.example'];
        yield 'Person' => ['Fragen zur Bewerbung? erika.beispiel@muster-gmbh.example', 'erika.beispiel@muster-gmbh.example'];
    }

    #[DataProvider('andererZweck')]
    public function testNichtFuerFachlicheFragenDatenschutzBarrierefreiheitUndAllgemeine(string $zeile, string $adresse): void
    {
        $ergebnis = $this->suche->imAdresstext(Adresstext::ausHtml('<p>Muster GmbH</p><p>'.$zeile.'</p>'));

        self::assertSame(Adresseinordnung::AndererZweck, $this->fund($ergebnis->funde, $adresse)->einordnung);
    }

    public function testAusgeschlosseneMailBleibtPortalVerlangt(): void
    {
        $ergebnis = $this->suche->imAdresstext(Adresstext::ausHtml('<p>Muster GmbH</p><p>Bitte keine Bewerbungen per E-Mail, nur über unser Formular.</p><p>Fragen zur Bewerbung? jobs@muster-gmbh.example</p>'));

        self::assertTrue($ergebnis->portalVerlangt);
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    /**
     * @param list<Adressfund> $funde
     */
    private function fund(array $funde, string $adresse): Adressfund
    {
        foreach ($funde as $fund) {
            if ($fund->adresse === $adresse) {
                return $fund;
            }
        }
        self::fail($adresse.' nicht gefunden');
    }
}

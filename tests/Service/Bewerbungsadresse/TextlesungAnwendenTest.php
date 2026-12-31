<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Fundort;
use PHPUnit\Framework\TestCase;

/**
 * Was das Lesen des Anzeigentexts durch die KI an den Adressen der festen Regeln ändert (#326, Konzept § 4.12): Die
 * gewählte Adresse wird die einzige zum Bewerben, als Wahl der KI kenntlich; schließt die Anzeige Mail aus, gibt es
 * keine Bewerbungsadresse; offen, gescheitert oder „keine“ ändern nichts.
 */
final class TextlesungAnwendenTest extends TestCase
{
    public function testDieGewaehlteAdresseWirdDieBewerbungsadresseUndIstAlsWahlDerKiKenntlich(): void
    {
        $auswahl = Adressauswahl::gewaehlt('erika.muster@firma.example', 'Die Anzeige bittet um Bewerbungen an diese Adresse.', fundstelle: 'erika.muster@firma.example');

        $ergebnis = $auswahl->anwendenImText(self::regeln());

        self::assertSame(Adressstand::Bewerbungsadresse, $ergebnis->stand());
        $adresse = $ergebnis->bewerbungsadresse();
        self::assertNotNull($adresse);
        self::assertSame('erika.muster@firma.example', $adresse->adresse);
        self::assertTrue($adresse->vonKi);
        self::assertSame(Fundort::Anzeigentext, $adresse->fundort);
        self::assertSame('erika.muster@firma.example', $adresse->fundstelle, 'die Zeile der Regeln');
        self::assertFalse($ergebnis->funde[1]->vonKi, 'die übrigen bleiben bei den Regeln');
    }

    public function testMehrereZumBewerbenWerdenNebenDerWahlUnklar(): void
    {
        $regeln = new Adressergebnis([
            new Adressfund('jobs@firma.example', Adresseinordnung::ZumBewerben, 'Bewerbung an jobs@firma.example', false),
            new Adressfund('karriere@firma.example', Adresseinordnung::ZumBewerben, 'oder an karriere@firma.example', false),
        ], false);

        $ergebnis = Adressauswahl::gewaehlt('karriere@firma.example', 'Neuere Angabe.')->anwendenImText($regeln);

        self::assertSame('karriere@firma.example', $ergebnis->bewerbungsadresse()?->adresse);
        self::assertSame(Adresseinordnung::Unklar, $ergebnis->funde[0]->einordnung);
    }

    public function testSchliesstDieAnzeigeMailAusGibtEsKeineBewerbungsadresse(): void
    {
        $auswahl = Adressauswahl::gewaehlt(null, 'Die Anzeige nimmt keine Bewerbungen per Mail an.', mailAusgeschlossen: true);

        $ergebnis = $auswahl->anwendenImText(self::regeln());

        self::assertNull($ergebnis->bewerbungsadresse());
        self::assertTrue($ergebnis->portalVerlangt, 'wie „Portal verlangt“: auch aus der Originalanzeige keine');
        $original = new Adressergebnis([new Adressfund('jobs@firma.example', Adresseinordnung::ZumBewerben, 'Bewerbung an jobs@firma.example', false, Fundort::Originalanzeige)], false);
        self::assertNull($ergebnis->mitOriginalanzeige($original)->bewerbungsadresse());
    }

    public function testOffenGescheitertUndKeineAendernNichts(): void
    {
        $regeln = self::regeln();

        foreach ([Adressauswahl::offen(7, new \DateTimeImmutable('2026-12-31 10:00:00')), Adressauswahl::gescheitert(), Adressauswahl::gewaehlt(null, 'Nichts eindeutig.'), Adressauswahl::regeln()] as $auswahl) {
            self::assertEquals($regeln, $auswahl->anwendenImText($regeln));
        }
    }

    public function testEineBewerbungsadresseDerRegelnBleibt(): void
    {
        $regeln = new Adressergebnis([new Adressfund('jobs@firma.example', Adresseinordnung::ZumBewerben, 'Bewerbung an jobs@firma.example', false)], false);

        self::assertEquals($regeln, Adressauswahl::gewaehlt(null, 'Mail ausgeschlossen.', mailAusgeschlossen: true)->anwendenImText($regeln));
        self::assertEquals($regeln, Adressauswahl::gewaehlt('andere@firma.example', '…', fundstelle: 'andere@firma.example')->anwendenImText($regeln));
    }

    public function testEineAdresseNurImTextOhneFundDerRegelnKommtMitIhrerZeileDazu(): void
    {
        $adresse = Adressauswahl::gewaehlt('team@firma.example', 'Bewerbung an das Team.', fundstelle: 'Schick uns eine E-Mail an team@firma.example')->anwendenImText(new Adressergebnis([], false))->bewerbungsadresse();

        self::assertNotNull($adresse);
        self::assertSame('team@firma.example', $adresse->adresse);
        self::assertSame('Schick uns eine E-Mail an team@firma.example', $adresse->fundstelle);
    }

    public function testHinweisFuerDieDetailansicht(): void
    {
        self::assertNull(Adressauswahl::regeln()->hinweisImText());
        self::assertSame('Die KI hat jobs@firma.example im Anzeigentext als Bewerbungsadresse gewählt. Begründung: Bewerbung an diese Adresse.', Adressauswahl::gewaehlt('jobs@firma.example', 'Bewerbung an diese Adresse.')->hinweisImText());
        self::assertStringContainsString('schließt eine Bewerbung per Mail aus', (string) Adressauswahl::gewaehlt(null, 'Nur Portal.', mailAusgeschlossen: true)->hinweisImText());
        self::assertStringContainsString('keine eindeutige Bewerbungsadresse', (string) Adressauswahl::gewaehlt(null, 'Keine.')->hinweisImText());
        self::assertStringContainsString('liest den Anzeigentext noch', (string) Adressauswahl::offen(1, new \DateTimeImmutable())->hinweisImText());
        self::assertStringContainsString('gescheitert', (string) Adressauswahl::gescheitert()->hinweisImText());
    }

    private static function regeln(): Adressergebnis
    {
        return new Adressergebnis([
            new Adressfund('erika.muster@firma.example', Adresseinordnung::Unklar, 'erika.muster@firma.example', false),
            new Adressfund('datenschutz@firma.example', Adresseinordnung::AndererZweck, 'Datenschutz: datenschutz@firma.example', false),
        ], false);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Llm\ApiKeyVerschluesselung;
use PHPUnit\Framework\TestCase;

/**
 * Erkannte Bewerbungsadressen an der Anzeige (#299, Entscheidung des PO vom 29.12.2026, Frage 2: an der Anzeige
 * speichern): verschlüsselt, nur für genau den Text, aus dem sie stammen, und nur aus Anzeigen, die der Jobsuchende sehen
 * darf.
 */
final class BewerbungsadressenablageTest extends TestCase
{
    private const string SCHLUESSEL = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const string TEXT = "Wir suchen dich.\n\nBitte senden Sie Ihre Bewerbung an bewerbung (at) example.com.\n\nBei Fragen: team@example.com";

    public function testSpeichertVerschluesseltUndLiestFuerDenselbenText(): void
    {
        $ablage = self::ablage();
        $anzeige = self::baAnzeige(self::TEXT);

        $ablage->anAnzeige($anzeige, self::TEXT);

        $gespeichert = $anzeige->getBewerbungsadressen();
        self::assertNotNull($gespeichert);
        self::assertStringNotContainsString('example.com', $gespeichert);
        self::assertStringNotContainsString('bewerbung', $gespeichert);
        $ergebnis = $ablage->lesen($gespeichert, self::TEXT);
        self::assertNotNull($ergebnis);
        self::assertSame(Adressstand::Bewerbungsadresse, $ergebnis->stand());
        self::assertSame('bewerbung@example.com', $ergebnis->bewerbungsadresse()?->adresse);
        self::assertSame('Bitte senden Sie Ihre Bewerbung an bewerbung (at) example.com.', $ergebnis->bewerbungsadresse()->fundstelle);
        self::assertEquals((new Bewerbungsadresssuche())->imText(self::TEXT), $ergebnis);
        // Für einen anderen Text gilt das Gespeicherte nicht.
        self::assertNull($ablage->lesen($gespeichert, self::TEXT.' '));
    }

    public function testDieAnsichtNimmtDasGespeicherteDerSichtbarenAnzeige(): void
    {
        $ablage = self::ablage();
        $anzeige = self::baAnzeige(self::TEXT);
        // Gespeichert ist ein anderes Ergebnis für genau diesen Text: Die Ansicht muss es aus der Anzeige lesen, nicht
        // aus dem Text neu bestimmen.
        $anzeige->bewerbungsadressenSetzen(self::verschluesselung()->verschluesseln((string) json_encode([
            'format' => 1,
            'text' => hash('sha256', self::TEXT),
            'portal_verlangt' => false,
            'funde' => [['adresse' => 'gespeichert@example.com', 'einordnung' => 'zum_bewerben', 'fundstelle' => 'Zeile', 'freemail' => false]],
        ])));

        $ergebnis = $ablage->fuerAnsicht($anzeige->getStelle()->fuerAlle());

        self::assertSame('gespeichert@example.com', $ergebnis->bewerbungsadresse()?->adresse);
    }

    public function testOhnePassendeGespeicherteLiestDieAnsichtDenText(): void
    {
        $ablage = self::ablage();
        // Die Anzeige hat heute einen anderen Text als den, den die Stelle zeigt (die Stelle behält ihre erste
        // Beschreibung).
        $anzeige = self::baAnzeige(self::TEXT);
        $ablage->anAnzeige($anzeige, 'Bewerbungen an neu@example.com');

        $ergebnis = $ablage->fuerAnsicht($anzeige->getStelle()->fuerAlle());

        self::assertSame('bewerbung@example.com', $ergebnis->bewerbungsadresse()?->adresse);
    }

    public function testNurAusAnzeigenDieDerJobsuchendeSehenDarf(): void
    {
        $ablage = self::ablage();
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable('2026-12-01'));
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29'));
        $privat = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-ben', new \DateTimeImmutable('2026-12-29'), $ben);
        $privat->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', 'Bewerbung bitte an geheim@example.com');
        $ablage->anAnzeige($privat, 'Bewerbung bitte an geheim@example.com');

        self::assertSame(Adressstand::Keine, $ablage->fuerAnsicht($stelle->fuer($anna))->stand());
        self::assertSame('geheim@example.com', $ablage->fuerAnsicht($stelle->fuer($ben))->bewerbungsadresse()?->adresse);
    }

    public function testGleicherTextWirdNichtNeuGespeichertGeaenderterSchon(): void
    {
        $ablage = self::ablage();
        $anzeige = self::baAnzeige(self::TEXT);
        $ablage->anAnzeige($anzeige, self::TEXT);
        $vorher = $anzeige->getBewerbungsadressen();

        $ablage->anAnzeige($anzeige, self::TEXT);
        self::assertSame($vorher, $anzeige->getBewerbungsadressen());

        $ablage->anAnzeige($anzeige, 'Fragen an team@example.com');
        $nachher = $anzeige->getBewerbungsadressen();
        self::assertNotNull($nachher);
        self::assertNotSame($vorher, $nachher);
        $ergebnis = $ablage->lesen($nachher, 'Fragen an team@example.com');
        self::assertSame(Adresseinordnung::AndererZweck, $ergebnis?->funde[0]->einordnung);
    }

    public function testOhneTextOderOhneServerSchluesselIstNichtsGespeichert(): void
    {
        $ablage = self::ablage();
        $anzeige = self::baAnzeige(self::TEXT);
        $ablage->anAnzeige($anzeige, self::TEXT);

        $ablage->anAnzeige($anzeige, null);
        self::assertNull($anzeige->getBewerbungsadressen());

        $ohneSchluessel = new Bewerbungsadressenablage(new Bewerbungsadresssuche(), new ApiKeyVerschluesselung(''));
        $ohneSchluessel->anAnzeige($anzeige, self::TEXT);
        self::assertNull($anzeige->getBewerbungsadressen());
        // Die Ansicht liest dann aus dem Text.
        self::assertSame('bewerbung@example.com', $ohneSchluessel->fuerAnsicht($anzeige->getStelle()->fuerAlle())->bewerbungsadresse()?->adresse);
    }

    public function testNichtEntschluesselbarOderUnbekanntesFormatGiltAlsNichtGespeichert(): void
    {
        $ablage = self::ablage();
        self::assertNull($ablage->lesen('kein verschlüsselter Wert', self::TEXT));
        self::assertNull($ablage->lesen(self::verschluesselung()->verschluesseln('{"format":2}'), self::TEXT));
        $andererSchluessel = new ApiKeyVerschluesselung(base64_encode(str_repeat('x', 32)));
        self::assertNull($ablage->lesen((new Bewerbungsadressenablage(new Bewerbungsadresssuche(), $andererSchluessel))->verschluesselt(self::TEXT), self::TEXT));
    }

    private static function ablage(): Bewerbungsadressenablage
    {
        return new Bewerbungsadressenablage(new Bewerbungsadresssuche(), self::verschluesselung());
    }

    private static function verschluesselung(): ApiKeyVerschluesselung
    {
        return new ApiKeyVerschluesselung(self::SCHLUESSEL);
    }

    private static function baAnzeige(string $stellentext): Anzeige
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29'));
        $stelle->setBeschreibung($stellentext, new \DateTimeImmutable('2026-12-29'));

        return new Anzeige($stelle, 'ba', '10000-1', new \DateTimeImmutable('2026-12-29'));
    }
}

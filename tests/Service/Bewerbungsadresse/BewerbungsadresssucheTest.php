<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Bewerbungsadresse im Anzeigentext (#299, Konzept § 4.12 „Bewerbungsadresse“, Festlegungen 1 und 2): Adressen
 * finden, auch verschleiert, und einordnen: zum Bewerben, anderer Zweck, unklar.
 *
 * Echte Anzeigen: 17 anonymisierte BA-Detailantworten je Fall unter tests/Fixtures/bewerbungsadresse/ (README dort)
 * und die beiden aus tests/Fixtures/ba/, die eine Adresse nennen. Die übrigen Fälle sind nachgebaute Sätze, darunter
 * die Datenschutz-Adresse, die in 599 geprüften Anzeigen nicht vorkam.
 */
final class BewerbungsadresssucheTest extends TestCase
{
    private Bewerbungsadresssuche $suche;

    protected function setUp(): void
    {
        $this->suche = new Bewerbungsadresssuche();
    }

    public function testOhneTextKeineAdresse(): void
    {
        self::assertSame(Adressstand::Keine, $this->suche->imText(null)->stand());
        self::assertSame(Adressstand::Keine, $this->suche->imText('Wir freuen uns auf dich! Jetzt online bewerben.')->stand());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function schreibweisen(): iterable
    {
        yield 'gewöhnlich' => ['Bitte senden Sie Ihre Bewerbung an bewerbung@example.com.', 'bewerbung@example.com'];
        yield '(at)' => ['Bitte senden Sie Ihre Bewerbung an bewerbung (at) example.com', 'bewerbung@example.com'];
        yield '[at] und [dot]' => ['Bitte senden Sie Ihre Bewerbung an bewerbung[at]example[dot]com', 'bewerbung@example.com'];
        yield '(ät) und (punkt)' => ['Bitte senden Sie Ihre Bewerbung an bewerbung (ät) example (punkt) com', 'bewerbung@example.com'];
        yield '{at}' => ['Bitte senden Sie Ihre Bewerbung an bewerbung{at}example.com', 'bewerbung@example.com'];
        yield 'mit Leerzeichen um das @' => ['Bitte senden Sie Ihre Bewerbung an bewerbung @ example.com', 'bewerbung@example.com'];
        yield 'Großbuchstaben' => ['Bitte senden Sie Ihre Bewerbung an Bewerbung@Example.COM', 'bewerbung@example.com'];
        yield 'als Markdown-Link' => ['Bitte senden Sie Ihre Bewerbung an [bewerbung@example.com](mailto:bewerbung@example.com)', 'bewerbung@example.com'];
        yield 'nur als mailto-Link' => ['Bitte senden Sie Ihre Bewerbung per [E-Mail](mailto:bewerbung@example.com).', 'bewerbung@example.com'];
        yield 'fett' => ['Bitte senden Sie Ihre Bewerbung an **bewerbung@example.com**', 'bewerbung@example.com'];
    }

    #[DataProvider('schreibweisen')]
    public function testErkenntSchreibweisen(string $text, string $adresse): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertSame([$adresse], self::adressen($ergebnis));
        self::assertSame($adresse, $ergebnis->bewerbungsadresse()?->adresse);
    }

    public function testDieselbeAdresseZaehltEinmalMitDerBestenEinordnung(): void
    {
        $ergebnis = $this->suche->imText("Bei Fragen: jobs@example.com\n\nIhre Bewerbung senden Sie bitte an jobs@example.com");

        self::assertCount(1, $ergebnis->funde);
        self::assertSame(Adresseinordnung::ZumBewerben, $ergebnis->funde[0]->einordnung);
    }

    public function testFundstelleIstDieZeileAusDemText(): void
    {
        $ergebnis = $this->suche->imText("## Kontakt\n\nIhre Bewerbung senden Sie bitte an bewerbung (at) example.com.\n\nWir freuen uns.");

        self::assertSame('Ihre Bewerbung senden Sie bitte an bewerbung (at) example.com.', $ergebnis->funde[0]->fundstelle);
    }

    public function testLangeZeileWirdUmDieAdresseGekuerzt(): void
    {
        $text = str_repeat('Wir sind ein tolles Team. ', 40).'Bewerbung an bewerbung@example.com. '.str_repeat('Viele Vorteile. ', 40);

        $fundstelle = $this->suche->imText($text)->funde[0]->fundstelle;

        self::assertStringContainsString('bewerbung@example.com', $fundstelle);
        self::assertLessThanOrEqual(260, mb_strlen($fundstelle));
        self::assertStringStartsWith('…', $fundstelle);
        self::assertStringEndsWith('…', $fundstelle);
    }

    /**
     * Echte, anonymisierte BA-Anzeigen je Fall (tests/Fixtures/bewerbungsadresse/README.md).
     *
     * @return iterable<string, array{string, Adressstand, ?string, array<string, Adresseinordnung>}>
     */
    public static function echteAnzeigen(): iterable
    {
        $zb = Adresseinordnung::ZumBewerben;
        $az = Adresseinordnung::AndererZweck;
        $u = Adresseinordnung::Unklar;

        yield 'zum Bewerben: per Mail an bewerbung@' => ['bewerben-1.json', Adressstand::Bewerbungsadresse, 'bewerbung@example.org', ['bewerbung@example.org' => $zb]];
        yield 'zum Bewerben: fett' => ['bewerben-2.json', Adressstand::Bewerbungsadresse, 'bewerbung@example.org', ['bewerbung@example.org' => $zb]];
        yield 'zum Bewerben neben Adresse für Rückfragen' => ['bewerben-3.json', Adressstand::Bewerbungsadresse, 'jobs@example.org', ['e.muster@example.org' => $az, 'jobs@example.org' => $zb]];
        yield 'zum Bewerben: (at) einen Absatz nach dem Hinweis' => ['bewerben-4-at.json', Adressstand::Bewerbungsadresse, 'erika.muster@example.org', ['erika.muster@example.org' => $zb]];
        yield 'info@ im Firmenblock neben bewerbung@' => ['anderer-zweck-1.json', Adressstand::Bewerbungsadresse, 'bewerbung@example.org', ['bewerbung@example.org' => $zb, 'info@example.org' => $az]];
        yield 'info(at) im Firmenblock, bewerbung@ mit Linkziel https://mailto:' => ['anderer-zweck-2-at.json', Adressstand::Bewerbungsadresse, 'bewerbung@example.org', ['bewerbung@example.org' => $zb, 'info@example.org' => $az]];
        yield 'info@ unter „Kontakt“ neben jobs@' => ['anderer-zweck-3.json', Adressstand::Bewerbungsadresse, 'jobs@example.org', ['jobs@example.org' => $zb, 'info@example.org' => $az]];
        yield 'unklar: „Melde dich“, Telefon und info@' => ['unklar-1.json', Adressstand::Unklar, null, ['info@example.org' => $u]];
        yield 'unklar: „Kontakt“, Name und recruiting@' => ['unklar-2.json', Adressstand::Unklar, null, ['recruiting@example.org' => $u]];
        yield 'unklar: online bewerben, bewerbung@ nur im Firmenblock' => ['unklar-3.json', Adressstand::Unklar, null, ['bewerbung@example.org' => $u]];
        yield 'Freemail zum Bewerben: outlook.at' => ['freemail-1.json', Adressstand::Bewerbungsadresse, 'erika.muster.nicht-echt@outlook.at', ['erika.muster.nicht-echt@outlook.at' => $zb]];
        yield 'Freemail zum Bewerben: gmail.com' => ['freemail-2.json', Adressstand::Bewerbungsadresse, 'salon.nicht-echt@gmail.com', ['salon.nicht-echt@gmail.com' => $zb]];
        yield 'Freemail im Firmenblock' => ['freemail-3-unklar.json', Adressstand::Unklar, null, ['erika.muster.nicht-echt@gmx.at' => $u]];
        yield 'angezeigte Adresse und Linkziel verschieden' => ['freemail-4-linkziel.json', Adressstand::Mehrdeutig, null, ['info@example.org' => $zb, 'muster-karosserie.nicht-echt@gmx.de' => $zb]];
        yield 'nur Portal, keine Adresse' => ['portal-1.json', Adressstand::PortalVerlangt, null, []];
        yield 'nur Portal, Adresse für Rückfragen' => ['portal-2-rueckfragen.json', Adressstand::PortalVerlangt, null, ['recruiting@example.org' => $az]];
        yield 'nur Portal, Adresse für inhaltliche Fragen' => ['portal-3.json', Adressstand::PortalVerlangt, null, ['muster@example.org' => $az]];
    }

    /**
     * @param array<string, Adresseinordnung> $einordnungen
     */
    #[DataProvider('echteAnzeigen')]
    public function testEchteAnzeigen(string $datei, Adressstand $stand, ?string $bewerbungsadresse, array $einordnungen): void
    {
        $ergebnis = $this->suche->imText(self::beschreibung('bewerbungsadresse/'.$datei));

        $gefunden = [];
        foreach ($ergebnis->funde as $fund) {
            $gefunden[$fund->adresse] = $fund->einordnung;
        }
        ksort($gefunden);
        ksort($einordnungen);
        self::assertSame($einordnungen, $gefunden);
        self::assertSame($stand, $ergebnis->stand());
        self::assertSame($bewerbungsadresse, $ergebnis->bewerbungsadresse()?->adresse);
    }

    public function testEchteFreemailAnzeigeIstGekennzeichnet(): void
    {
        self::assertTrue($this->suche->imText(self::beschreibung('bewerbungsadresse/freemail-1.json'))->bewerbungsadresse()?->freemail);
        self::assertFalse($this->suche->imText(self::beschreibung('bewerbungsadresse/bewerben-1.json'))->bewerbungsadresse()?->freemail);
    }

    public function testEchteBaAnzeigeMitAdresseNurImFirmenblockIstUnklar(): void
    {
        // tests/Fixtures/ba/details-18700-…: „[E-Mail](mailto:…)“ unter der Anschrift, darüber „Jetzt online bewerben“
        $ergebnis = $this->suche->imText(self::beschreibung('ba/details-18700-103790X356472-S.json'));

        self::assertSame(['kontakt@example.org'], self::adressen($ergebnis));
        self::assertSame(Adresseinordnung::Unklar, $ergebnis->funde[0]->einordnung);
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    public function testEchteBaAnzeigeMitLinkZumTeilenIstAndererZweck(): void
    {
        // tests/Fixtures/ba/details-19157-…: „Stelle teilen: [](<mailto:…?subject&body=Folgenden Job habe ich …>)“
        $ergebnis = $this->suche->imText(self::beschreibung('ba/details-19157-6sa2fhdmcq-S.json'));

        self::assertSame(['kontakt@example.org'], self::adressen($ergebnis));
        self::assertSame(Adresseinordnung::AndererZweck, $ergebnis->funde[0]->einordnung);
        self::assertSame(Adressstand::AndererZweck, $ergebnis->stand());
    }

    /**
     * Festlegung 1: Adressen für Datenschutz, Rückfragen oder Barrierefreiheit und info@ aus dem Impressum zählen nicht.
     *
     * @return iterable<string, array{string}>
     */
    public static function andererZweck(): iterable
    {
        yield 'Datenschutz-Adresse' => ['Informationen zur Verarbeitung Ihrer Daten erhalten Sie unter datenschutz@example.com'];
        yield 'Datenschutzbeauftragter' => ["Unseren Datenschutzbeauftragten erreichen Sie unter:\ndsb@example.com"];
        yield 'Rückfragen' => ['Für Rückfragen steht Ihnen Frau Muster gerne zur Verfügung: e.muster@example.com'];
        yield 'Fragen zur Stelle' => ['Du hast noch Fragen zur Stelle? Schreib an team@example.com'];
        yield 'Fragen zur Bewerbung' => ['Bei Fragen zum Bewerbungsprozess wende dich an recruiting@example.com'];
        yield 'Barrierefreiheit' => ['Fragen zur Barrierefreiheit beantwortet unsere Schwerbehindertenvertretung: sbv@example.com'];
        yield 'info@ aus dem Impressum' => ["Muster GmbH\nGeschäftsführer: Erika Muster, Amtsgericht München HRB 000000\nE-Mail: info@example.com"];
        yield 'Impressum als Überschrift' => ["## Impressum\nMuster GmbH, Musterstraße 1, 80000 München\ninfo@example.com"];
        yield 'Link zum Teilen' => ['[Stelle per E-Mail teilen](mailto:freund@example.com?subject=Job&body=Schau%20mal)'];
        // Ein bloßes „per E-Mail“ ist keine Aufforderung, die Bewerbung dorthin zu schicken (Prüfung von PR #309, Mangel 1)
        yield 'Datenschutz per E-Mail' => ['Hinweise zum Datenschutz erhalten Sie per E-Mail unter kontakt@example.com.'];
        yield 'Barrierefreiheit per E-Mail' => ['Informationen zur Barrierefreiheit per E-Mail: sbv@example.com'];
        yield 'Impressum mit Kontakt per E-Mail' => ["## Impressum\nMuster GmbH, Amtsgericht München HRB 1\nKontakt per E-Mail: info@example.com"];
    }

    #[DataProvider('andererZweck')]
    public function testAndererZweck(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertCount(1, $ergebnis->funde);
        self::assertSame(Adresseinordnung::AndererZweck, $ergebnis->funde[0]->einordnung);
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function zumBewerben(): iterable
    {
        yield 'Unterlagen senden' => ['Senden Sie Ihre vollständigen Unterlagen an karriere@example.com'];
        yield 'bewirb dich per Mail' => ['Bewirb dich jetzt per Mail: hallo@example.com'];
        yield 'Bewerbung und Rückfragen an dieselbe Adresse' => ['Ihre Bewerbung und Rückfragen richten Sie bitte an personal@example.com'];
        yield 'Adresse in der Zeile nach dem Hinweis' => ["Wir freuen uns auf Ihre Bewerbung per E-Mail an:\n\njobs@example.com"];
        yield 'englisch' => ['Please send your application including your CV to jobs@example.com'];
        yield 'Lokalteil karriere@ im Satz ohne weiteren Hinweis' => ['Du erreichst uns unter karriere@example.com'];
        yield 'info@ ausdrücklich zum Bewerben' => ['Bewerbungen bitte an info@example.com'];
        yield 'Schwerbehinderte werden bevorzugt, Bewerbung per Mail' => ["Schwerbehinderte Menschen werden bei gleicher Eignung bevorzugt.\nBitte sende deine Bewerbung an jobs@example.com"];
        yield 'Bewerbungen und Anfragen' => ['Bewerbungen und Anfragen bitte an jobs@example.com'];
        yield 'Fragen und Bewerbungen' => ['Für Fragen und Bewerbungen: jobs@example.com'];
        yield 'Bewerbung und Fragen' => ['Deine Bewerbung und Fragen an jobs@example.com'];
        yield 'Bewerbung oder Rückfragen' => ['Für deine Bewerbung oder Rückfragen erreichst du uns unter jobs@example.com'];
        yield 'Bewerbung per E-Mail an, neben Schwerbehinderung' => ['Schwerbehinderte werden bevorzugt, Ihre Bewerbung per E-Mail an jobs@example.com'];
        yield 'nicht per Post, sondern per Mail' => ['Bitte sende deine Bewerbung nicht per Post, sondern per Mail an jobs@example.com'];
    }

    #[DataProvider('zumBewerben')]
    public function testZumBewerben(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertCount(1, $ergebnis->funde);
        self::assertSame(Adresseinordnung::ZumBewerben, $ergebnis->funde[0]->einordnung);
        self::assertNotNull($ergebnis->bewerbungsadresse());
    }

    public function testLokalteilAlleinInDerZeileGenuegtNicht(): void
    {
        $ergebnis = $this->suche->imText("Muster GmbH\nMusterstraße 1\n80000 München\nKontakt: bewerbung@example.com");

        self::assertSame(Adresseinordnung::Unklar, $ergebnis->funde[0]->einordnung);
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    public function testNachDerAdresseZaehltNurIhrSatz(): void
    {
        $ergebnis = $this->suche->imText('Rückfragen? Dann kontaktiere uns unter team@example.com! Bitte sende uns deine Bewerbung über den Button.');

        self::assertSame(Adresseinordnung::AndererZweck, $ergebnis->funde[0]->einordnung);
    }

    public function testOhneHinweisUnklar(): void
    {
        $ergebnis = $this->suche->imText("Muster GmbH\nMusterstraße 1\n80000 München\nkontakt@example.com");

        self::assertSame(Adresseinordnung::Unklar, $ergebnis->funde[0]->einordnung);
        self::assertSame(Adressstand::Unklar, $ergebnis->stand());
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    public function testMehrereAdressenZumBewerbenSindMehrdeutig(): void
    {
        $ergebnis = $this->suche->imText("Bewerbungen für München an muenchen@example.com.\nBewerbungen für Berlin an berlin@example.com.");

        self::assertSame(Adressstand::Mehrdeutig, $ergebnis->stand());
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    public function testEineAdresseZumBewerbenNebenAnderenZaehlt(): void
    {
        $ergebnis = $this->suche->imText("Bitte senden Sie Ihre Bewerbung an bewerbung@example.com.\n\nFragen? team@example.com\n\nDatenschutz: datenschutz@example.com");

        self::assertSame(Adressstand::Bewerbungsadresse, $ergebnis->stand());
        self::assertSame('bewerbung@example.com', $ergebnis->bewerbungsadresse()?->adresse);
        self::assertCount(3, $ergebnis->funde);
    }

    /**
     * Festlegung 1: Verlangt die Anzeige ausdrücklich das Portal, wird nicht gemailt.
     *
     * @return iterable<string, array{string}>
     */
    public static function portal(): iterable
    {
        yield 'ausschließlich über unser Portal' => ['Bewerbungen nehmen wir ausschließlich über unser Bewerberportal an. Fragen an jobs@example.com'];
        yield 'nur über das Online-Formular' => ['Bitte bewerben Sie sich nur über unser Online-Formular. Kontakt: jobs@example.com'];
        yield 'keine Bewerbungen per E-Mail' => ['Bitte keine Bewerbungen per E-Mail an jobs@example.com, sondern über den Button unten.'];
        yield 'per E-Mail nicht berücksichtigt' => ['Bewerbungen per E-Mail können wir leider nicht berücksichtigen. Bewerbung an jobs@example.com'];
        yield 'ausschließlich online' => ['Bitte bewerben Sie sich ausschließlich online. Ihre Bewerbung an jobs@example.com'];
        yield 'nur online bewerben' => ['Du kannst dich nur online bewerben. Fragen an jobs@example.com'];
        yield 'Bewerbungen nur online' => ['Bewerbungen nur online. Kontakt: jobs@example.com'];
        yield 'Bewerbung bitte nicht per Mail' => ['Wir freuen uns auf deine Bewerbung über unser Portal. Bewerbung bitte nicht per Mail an jobs@example.com'];
        yield 'Unterlagen nicht per E-Mail' => ['Deine Unterlagen bitte nicht per E-Mail schicken. Fragen an jobs@example.com'];
        yield 'nicht per Mail bewerben' => ['Bitte nicht per E-Mail bewerben, Fragen an jobs@example.com'];
        yield 'englisch' => ['Please apply only via our career portal. Applications to jobs@example.com'];
    }

    #[DataProvider('portal')]
    public function testPortalVerlangt(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertTrue($ergebnis->portalVerlangt);
        self::assertSame(Adressstand::PortalVerlangt, $ergebnis->stand());
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    /**
     * „nur online“ zählt nur im Zusammenhang mit dem Bewerben.
     *
     * @return iterable<string, array{string}>
     */
    public static function onlineOhneBewerben(): iterable
    {
        yield 'Team arbeitet nur online' => ["Unser Team arbeitet nur online zusammen.\nBitte senden Sie Ihre Bewerbung an jobs@example.com"];
        yield 'Gespräche nur online' => ["Bewerbungsgespräche finden ausschließlich online statt.\nBitte senden Sie Ihre Bewerbung an jobs@example.com"];
    }

    #[DataProvider('onlineOhneBewerben')]
    public function testOnlineOhneBewerbenVerlangtKeinPortal(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertFalse($ergebnis->portalVerlangt);
        self::assertSame(Adressstand::Bewerbungsadresse, $ergebnis->stand());
        self::assertSame('jobs@example.com', $ergebnis->bewerbungsadresse()?->adresse);
    }

    public function testPortalOhneAdresse(): void
    {
        self::assertSame(Adressstand::PortalVerlangt, $this->suche->imText('Bewerbungen bitte ausschließlich über unser Karriereportal.')->stand());
    }

    /**
     * Festlegung 2: Freemail zählt und ist gekennzeichnet.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function freemail(): iterable
    {
        yield 'gmail.com' => ['muster.jobs@gmail.com', true];
        yield 'googlemail.com' => ['muster.jobs@googlemail.com', true];
        yield 'gmx.de' => ['muster.jobs@gmx.de', true];
        yield 'gmx.net' => ['muster.jobs@gmx.net', true];
        yield 'web.de' => ['muster.jobs@web.de', true];
        yield 't-online.de' => ['muster.jobs@t-online.de', true];
        yield 'outlook.de' => ['muster.jobs@outlook.de', true];
        yield 'hotmail.com' => ['muster.jobs@hotmail.com', true];
        yield 'yahoo.de' => ['muster.jobs@yahoo.de', true];
        yield 'icloud.com' => ['muster.jobs@icloud.com', true];
        yield 'Firmendomain' => ['jobs@example.com', false];
        yield 'Subdomain von web.de zählt nicht' => ['jobs@firma.web.de.example.com', false];
    }

    #[DataProvider('freemail')]
    public function testFreemailZaehltUndIstGekennzeichnet(string $adresse, bool $freemail): void
    {
        $ergebnis = $this->suche->imText('Bitte senden Sie Ihre Bewerbung an '.$adresse);

        self::assertSame($adresse, $ergebnis->bewerbungsadresse()?->adresse);
        self::assertSame($freemail, $ergebnis->bewerbungsadresse()->freemail);
    }

    public function testKeineAdresseAusBildnachweisOderUrl(): void
    {
        $ergebnis = $this->suche->imText("Bild in der Anzeige: @ Erika Muster\nMehr unter https://example.com/@team und [Profil](https://example.com/user@home)");

        self::assertSame(Adressstand::Keine, $ergebnis->stand());
    }

    private static function beschreibung(string $datei): string
    {
        $daten = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/'.$datei), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);
        self::assertIsString($daten['stellenangebotsBeschreibung'] ?? null);

        return $daten['stellenangebotsBeschreibung'];
    }

    /**
     * @return list<string>
     */
    private static function adressen(Adressergebnis $ergebnis): array
    {
        return array_map(static fn ($fund): string => $fund->adresse, $ergebnis->funde);
    }
}

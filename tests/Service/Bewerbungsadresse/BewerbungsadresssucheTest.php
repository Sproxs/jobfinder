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
        // Schicken allein macht eine Adresse nicht zum Bewerben, wenn das Geschickte Fragen sind (Prüfung von PR #309, Stand 28b6da7, Mangel 1)
        yield 'Fragen zur Stelle richten' => ['Fragen zur Stelle richten Sie bitte an Frau Muster, muster@example.com'];
        yield 'Rückfragen richten' => ['Für Rückfragen richten Sie sich bitte an hr@example.com'];
        yield 'bei Fragen eine E-Mail schicken' => ['Bei Fragen schicken Sie uns gerne eine E-Mail an hr@example.com'];
        yield 'Fragen? mailen' => ['Sie haben Fragen? Rufen Sie an oder mailen Sie an hr@example.com'];
        yield 'Fragen zum Datenschutz senden' => ['Bei Fragen zum Datenschutz senden Sie eine Mail an kontakt@example.com'];
        yield 'Fragen zur Barrierefreiheit richten' => ['Ihre Fragen zur Barrierefreiheit richten Sie an sbv@example.com'];
        yield 'Formular, dann Rückfragen in derselben Zeile' => ['Senden Sie uns Ihre Bewerbung über das Formular auf unserer Website. Bei Rückfragen steht Ihnen Frau Muster unter muster@example.com zur Verfügung.'];
        yield 'Online-Formular, dann Fragen in derselben Zeile' => ['Bitte senden Sie Ihre Bewerbung über unser Online-Formular. Bei Fragen: jobs@example.com'];
        // Eigene Gegenbeispiele
        yield 'Fragen zur Bewerbung richten' => ['Fragen zu Ihrer Bewerbung richten Sie bitte an hr@example.com'];
        yield 'Fragen zur Bewerbung? schreiben' => ['Noch Fragen zur Bewerbung? Schreib uns an hr@example.com'];
        yield 'Kontakt für Rückfragen' => ['Kontakt für Rückfragen: Frau Muster, muster@example.com'];
        yield 'Auskunft erteilt' => ['Auskunft erteilt Ihnen gerne Herr Muster unter muster@example.com.'];
        yield 'Datenschutz im Bewerbungsverfahren' => ['Informationen zum Datenschutz im Bewerbungsverfahren erhalten Sie unter kontakt@example.com'];
        yield 'Datenschutz-Anfrage schicken' => ['Bei Fragen zum Datenschutz im Bewerbungsverfahren schicken Sie Ihre Anfrage an kontakt@example.com'];
        yield 'Unterstützung wegen Schwerbehinderung' => ['Wenn Sie im Bewerbungsverfahren wegen einer Schwerbehinderung Unterstützung brauchen, senden Sie eine Mail an sbv@example.com'];
        yield 'Barrierefreiheit, Bewerbung im Satz davor' => ['Bitte bewerben Sie sich über unser Portal. Fragen zur Barrierefreiheit beantwortet sbv@example.com'];
        yield 'Portal, dann Fragen mit Telefon und Mail' => ['Bitte bewerben Sie sich über unser Portal. Bei Fragen zur Stelle: Frau Muster (Tel. 0000 000000, muster@example.com)'];
        yield 'Fragen nach Satzende mit Ausrufezeichen' => ['Bewirb dich über den Button! Fragen beantwortet team@example.com'];
        yield 'Fragen in der Zeile davor' => ["Du hast Fragen?\nE-Mail: team@example.com"];
        yield 'Fragen nach der Adresse im selben Satz' => ['Schreiben Sie an hr@example.com, wenn Sie Fragen haben.'];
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
        yield 'info@ ausdrücklich zum Bewerben' => ['Bewerbungen bitte an info@example.com'];
        yield 'Schwerbehinderte werden bevorzugt, Bewerbung per Mail' => ["Schwerbehinderte Menschen werden bei gleicher Eignung bevorzugt.\nBitte sende deine Bewerbung an jobs@example.com"];
        yield 'Bewerbungen und Anfragen' => ['Bewerbungen und Anfragen bitte an jobs@example.com'];
        yield 'Fragen und Bewerbungen' => ['Für Fragen und Bewerbungen: jobs@example.com'];
        yield 'Bewerbung und Fragen' => ['Deine Bewerbung und Fragen an jobs@example.com'];
        yield 'Bewerbung oder Rückfragen' => ['Für deine Bewerbung oder Rückfragen erreichst du uns unter jobs@example.com'];
        yield 'Bewerbung per E-Mail an, neben Schwerbehinderung' => ['Schwerbehinderte werden bevorzugt, Ihre Bewerbung per E-Mail an jobs@example.com'];
        yield 'nicht per Post, sondern per Mail' => ['Bitte sende deine Bewerbung nicht per Post, sondern per Mail an jobs@example.com'];
        yield 'Fragen? Dann Bewerbung schicken' => ['Noch Fragen? Dann schick uns einfach deine Bewerbung an jobs@example.com'];
        yield 'Fragen im Satz davor, Bewerbung im Satz der Adresse' => ['Bei Fragen ruf uns gerne an. Deine Bewerbung schickst du an jobs@example.com'];
        yield 'Abkürzung im Satz' => ['Sende deine Unterlagen bitte an Frau Dr. Muster, muster@example.com'];
        yield 'z. B. im Satz' => ['Senden Sie Ihre Unterlagen (z. B. Lebenslauf, Zeugnisse) an jobs@example.com'];
        yield 'online oder per Mail' => ['Bewerben Sie sich online oder per Mail an jobs@example.com'];
        yield 'Bewerbungen bitte unter' => ['Ihre Bewerbung bitte per E-Mail unter jobs@example.com'];
        yield 'Fragen oder Bewerbung in einem Atemzug' => ['Bei Fragen oder für deine Bewerbung schreib an jobs@example.com'];
    }

    #[DataProvider('zumBewerben')]
    public function testZumBewerben(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertCount(1, $ergebnis->funde);
        self::assertSame(Adresseinordnung::ZumBewerben, $ergebnis->funde[0]->einordnung);
        self::assertNotNull($ergebnis->bewerbungsadresse());
    }

    /**
     * Ohne klaren Bezug auf Bewerbung oder Unterlagen im Satz der Adresse ist sie unklar: Kontakt, bloßes „per E-Mail“,
     * ein Lokalteil wie karriere@, ein anderer Weg zum Bewerben im selben Satz (Prüfung von PR #309, Mangel 3).
     *
     * @return iterable<string, array{string}>
     */
    public static function unklar(): iterable
    {
        yield 'Kontakt per E-Mail' => ['Kontaktieren Sie uns gerne per E-Mail unter info@example.com'];
        yield 'Interesse? Melden per E-Mail' => ['Interesse? Melden Sie sich per E-Mail bei muster@example.com'];
        yield 'Lokalteil karriere@ im Satz' => ['Du erreichst uns unter karriere@example.com'];
        yield 'Lokalteil bewerbung@ ohne Bezug' => ['Unser Team erreichst du unter bewerbung@example.com'];
        yield 'Bewerbungsprozess ist keine Bewerbung' => ['Mehr zum Bewerbungsprozess erfährst du bei hr@example.com'];
        yield 'Bewerbung im Satz davor' => ['Wir freuen uns auf Ihre Bewerbung! Ihre Ansprechpartnerin ist Frau Muster, muster@example.com'];
        yield 'Bewerbung in der Zeile davor mit Satzende' => ["Wir freuen uns auf Ihre Bewerbung!\nE-Mail: jobs@example.com"];
        yield 'Bewerbung bearbeitet' => ['Ihre Bewerbung bearbeitet Frau Muster, muster@example.com'];
        yield 'Button im selben Satz' => ['Bewerben Sie sich über den Button unten, Ansprechpartnerin ist Frau Muster, muster@example.com'];
        yield 'Schreib uns' => ['Unser Team freut sich auf dich. Schreib uns: team@example.com'];
        yield 'Info mit Ausrufezeichen davor' => ['Jetzt bewerben! Infos: info@example.com'];
    }

    #[DataProvider('unklar')]
    public function testUnklar(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertCount(1, $ergebnis->funde);
        self::assertSame(Adresseinordnung::Unklar, $ergebnis->funde[0]->einordnung);
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    /**
     * Verneint, schränkt ein oder bedingt der Satz der Adresse die Bewerbung dorthin, ist sie nicht zum Bewerben, im
     * Zweifel unklar (Prüfung von PR #309, Stand acbb264, Mangel 1). Bei „nicht an X, sondern an Y“ ist X unklar, Y
     * ohne eigenen Bezug auf Bewerbung ebenso.
     *
     * @return iterable<string, array{string}>
     */
    public static function verneint(): iterable
    {
        yield 'nicht an X, sondern an Y' => ['Bitte schicken Sie Ihre Bewerbung nicht an hr@example.com, sondern an jobs@example.com.'];
        yield 'Vermittler unerwünscht' => ['Bewerbungen von Personalvermittlern an jobs@example.com sind unerwünscht.'];
        yield 'nicht möglich' => ['Die Bewerbung an jobs@example.com ist nicht möglich.'];
        yield 'keine Bewerbungen an' => ['Bitte keine Bewerbungen an jobs@example.com senden.'];
        yield 'nicht mehr angenommen' => ['Bewerbungen an jobs@example.com werden nicht mehr angenommen.'];
        yield 'nicht mehr an' => ['Ihre Bewerbung bitte nicht mehr an alt@example.com senden.'];
        yield 'nicht berücksichtigt' => ['Bewerbungen an jobs@example.com werden leider nicht berücksichtigt.'];
        yield 'nicht erwünscht' => ['Unterlagen an jobs@example.com sind nicht erwünscht.'];
        yield 'niemals' => ['Senden Sie Ihre Bewerbung niemals an jobs@example.com.'];
        yield 'auf keinen Fall' => ['Unterlagen bitte auf keinen Fall an jobs@example.com schicken.'];
        yield 'anstatt an X an Y' => ['Senden Sie Ihre Bewerbung anstatt an alt@example.com bitte an neu@example.com.'];
        yield 'statt an' => ['Bewerbungen statt an jobs@example.com bitte über das Portal.'];
        yield 'Vermittler senden Unterlagen' => ['Personalvermittler senden ihre Unterlagen bitte an vermittler@example.com.'];
        yield 'Bewerbungen über Agenturen' => ['Bewerbungen über Agenturen bitte an agentur@example.com.'];
        yield 'nur interne Bewerbungen' => ['Interne Bewerbungen bitte an intern@example.com.'];
        yield 'Initiativbewerbungen' => ['Für Initiativbewerbungen senden Sie Ihre Unterlagen an jobs@example.com.'];
        yield 'Bedingung: falls nicht' => ['Falls das Hochladen nicht klappt, senden Sie Ihre Bewerbung an jobs@example.com.'];
        yield 'sehen Sie ab' => ['Bitte sehen Sie von Bewerbungen per E-Mail an jobs@example.com ab.'];
        yield 'ausgeschlossen' => ['Bewerbungen an jobs@example.com sind ausgeschlossen.'];
        yield 'Vermittler ausgeschlossen nach der Adresse' => ['Sende deine Bewerbung an jobs@example.com – Personalvermittler ausgeschlossen.'];
        yield 'ehemalige Adresse' => ['Ehemals: Bewerbungen an alt@example.com'];
        yield 'nur nach Absprache' => ['Bewerbungen an jobs@example.com nur nach Absprache.'];
        yield 'Portal, nicht an' => ['Bewerbungen bitte über unser Portal, nicht an jobs@example.com.'];
        yield 'nicht mehr X, sondern Portal' => ['Für Bewerbungen nutzen Sie bitte nicht mehr jobs@example.com, sondern unser Portal.'];
        yield 'englisch: do not send' => ['Please do not send your application to jobs@example.com.'];
        yield 'englisch: not accepted' => ['Applications to jobs@example.com are not accepted.'];
        yield 'englisch: agencies' => ['Applications from agencies to jobs@example.com will be ignored.'];
    }

    #[DataProvider('verneint')]
    public function testVerneintIstNichtZumBewerben(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertNotSame([], $ergebnis->funde);
        foreach ($ergebnis->funde as $fund) {
            self::assertNotSame(Adresseinordnung::ZumBewerben, $fund->einordnung, $fund->adresse);
        }
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    public function testBeiBewerbungenAnXNichtAnYIstNurXZumBewerben(): void
    {
        $ergebnis = $this->suche->imText('Bewerbungen an jobs@example.com, nicht an hr@example.com.');

        self::assertSame('jobs@example.com', $ergebnis->bewerbungsadresse()?->adresse);
        foreach ($ergebnis->funde as $fund) {
            self::assertSame('hr@example.com' === $fund->adresse ? Adresseinordnung::Unklar : Adresseinordnung::ZumBewerben, $fund->einordnung);
        }
    }

    /**
     * Was nur nach Verneinung klingt, ändert nichts: „Zögern Sie nicht“, „kein Anschreiben nötig“, „nicht per Post,
     * sondern per Mail“, eine Verneinung in einem anderen Satz.
     *
     * @return iterable<string, array{string}>
     */
    public static function harmloseVerneinung(): iterable
    {
        yield 'zögern Sie nicht' => ['Zögern Sie nicht und senden Sie Ihre Bewerbung an jobs@example.com'];
        yield 'zögere nicht' => ['Zögere nicht, uns deine Bewerbung an jobs@example.com zu schicken!'];
        yield 'kein Anschreiben nötig' => ['Kein Anschreiben nötig, schick deinen Lebenslauf an jobs@example.com'];
        yield 'Anschreiben nicht nötig' => ['Ein Anschreiben ist nicht nötig, sende uns einfach deinen Lebenslauf an jobs@example.com'];
        yield 'vergiss nicht' => ['Vergiss nicht, deinen Lebenslauf an jobs@example.com zu schicken.'];
        yield 'nicht über das Portal, sondern per Mail' => ['Bewirb dich nicht über das Portal, sondern direkt per Mail an jobs@example.com'];
        yield 'nicht an Frau Muster, sondern an' => ['Bewerbungen bitte nicht an Frau Muster, sondern an jobs@example.com'];
        yield 'Verneinung nur in einem Link' => ['Ihre Bewerbung senden Sie an jobs@example.com, Anfahrt unter https://example.com/nie-wieder-stau'];
        yield 'Agentur als Arbeitgeber im Domainnamen' => ['Senden Sie Ihre Bewerbung an jobs@muster-agentur.example.com'];
        yield 'Agentur als Arbeitgeber' => ['Bewirb dich bei unserer Agentur per Mail an jobs@example.com'];
        yield 'kein Problem' => ['Kein Problem, schick deinen Lebenslauf an jobs@example.com'];
        yield 'keine Anrufe' => ['Bitte keine Anrufe, Bewerbung an jobs@example.com.'];
        yield 'keine Papierbewerbungen nach der Adresse' => ['Ihre Bewerbung senden Sie bitte an jobs@example.com, keine Papierbewerbungen.'];
        yield 'statt per Post' => ['Statt einer Bewerbung per Post schicken Sie uns Ihre Unterlagen an jobs@example.com.'];
        yield 'anstelle eines Anrufs' => ['Bewerben Sie sich anstelle eines Anrufs gern per Mail an jobs@example.com.'];
        yield 'nicht mehr per Post, sondern nur noch per Mail' => ['Wir nehmen Bewerbungen nicht mehr per Post, sondern nur noch per Mail an jobs@example.com entgegen.'];
        yield 'Verneinung im Satz davor' => ['Vermittler sind nicht erwünscht. Ihre Bewerbung senden Sie bitte an jobs@example.com'];
    }

    #[DataProvider('harmloseVerneinung')]
    public function testHarmloseVerneinungBleibtZumBewerben(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertCount(1, $ergebnis->funde);
        self::assertSame(Adresseinordnung::ZumBewerben, $ergebnis->funde[0]->einordnung);
        self::assertSame($ergebnis->funde[0]->adresse, $ergebnis->bewerbungsadresse()?->adresse);
    }

    /**
     * Zwei Adressen in einem Satz: Jede hat ihren eigenen Teil des Satzes.
     *
     * @return iterable<string, array{string}>
     */
    public static function zweiAdressenInEinemSatz(): iterable
    {
        yield 'Bewerbung zuerst' => ['Bewerbungen an jobs@example.com, Fragen an hr@example.com'];
        yield 'Fragen zuerst' => ['Fragen an hr@example.com, Bewerbungen bitte an jobs@example.com'];
        yield 'Fragen zuerst, mehrere Sätze in einer Zeile' => ['Wir freuen uns auf dich. Fragen beantwortet hr@example.com, deine Unterlagen sendest du an jobs@example.com. Bis bald!'];
    }

    #[DataProvider('zweiAdressenInEinemSatz')]
    public function testZweiAdressenInEinemSatz(string $text): void
    {
        $ergebnis = $this->suche->imText($text);

        self::assertSame('jobs@example.com', $ergebnis->bewerbungsadresse()?->adresse);
        foreach ($ergebnis->funde as $fund) {
            self::assertSame('hr@example.com' === $fund->adresse ? Adresseinordnung::AndererZweck : Adresseinordnung::ZumBewerben, $fund->einordnung);
        }
    }

    public function testFragenNachDerAdresseImSelbenSatzMachenSieZumAnderenZweck(): void
    {
        // Im Zweifel nicht zum Bewerben: Der Satz nennt Bewerbung und Fragen, aber nicht in einem Atemzug.
        $ergebnis = $this->suche->imText('Bitte senden Sie Ihre Bewerbung an jobs@example.com, bei Fragen steht Ihnen Frau Muster dort gerne zur Verfügung.');

        self::assertSame(Adresseinordnung::AndererZweck, $ergebnis->funde[0]->einordnung);
        self::assertNull($ergebnis->bewerbungsadresse());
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
     * „nur online“ zählt nur im Zusammenhang mit dem Bewerben, „nicht nur“ und „nicht ausschließlich“ nie.
     *
     * @return iterable<string, array{string}>
     */
    public static function onlineOhneBewerben(): iterable
    {
        yield 'Team arbeitet nur online' => ["Unser Team arbeitet nur online zusammen.\nBitte senden Sie Ihre Bewerbung an jobs@example.com"];
        yield 'Gespräche nur online' => ["Bewerbungsgespräche finden ausschließlich online statt.\nBitte senden Sie Ihre Bewerbung an jobs@example.com"];
        yield 'nicht nur online' => ['Bewerbungen nehmen wir nicht nur online entgegen. Bitte senden Sie Ihre Bewerbung an jobs@example.com'];
        yield 'nicht nur über das Portal' => ['Sie können sich nicht nur über unser Portal bewerben. Bitte senden Sie Ihre Bewerbung an jobs@example.com'];
        yield 'nicht ausschließlich über das Portal' => ['Bewerbungen nicht ausschließlich über unser Bewerberportal. Bitte senden Sie Ihre Bewerbung an jobs@example.com'];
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

    /**
     * Datenschutz oder Teilen vor der Adresse in ihrem Absatz oder Block (#326, F2): einleitende Zeile, Überschrift
     * über einem Namensblock, auch über eine Leerzeile hinweg, wenn die Zeile davor eine Überschrift oder Einleitung
     * mit Doppelpunkt ist.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function nieZumBewerbenImBlock(): iterable
    {
        yield 'Einleitung, Name, Adresse (Prüfung 7)' => ["Bei Fragen zum Datenschutz wenden Sie sich an:\nMax Muster\nmax.muster@firma.example", 'max.muster@firma.example'];
        yield 'Überschrift ohne Zeichen über Namensblock' => ["Datenschutzbeauftragter\nMax Muster\nMusterstr. 1, 00000 Musterstadt\nmax.muster@firma.example", 'max.muster@firma.example'];
        yield 'Markdown-Überschrift und Leerzeile' => ["Wir suchen dich!\n\n## Datenschutz\n\nMax Muster\nmax.muster@firma.example", 'max.muster@firma.example'];
        yield 'fette Überschrift, Einleitung, E-Mail:' => ["**Datenschutz**\n\nUnser Beauftragter:\nMax Muster\nE-Mail: max.muster@firma.example", 'max.muster@firma.example'];
        yield 'Überschrift, Einleitung mit Doppelpunkt, je Leerzeile' => ["### Datenschutzbeauftragter\n\nBei Fragen wenden Sie sich an:\n\nMax Muster\nmax.muster (at) firma (punkt) example", 'max.muster@firma.example'];
        yield 'nach einem Absatz zum Bewerben' => ["Ihre Bewerbung senden Sie bitte an:\nErika Muster\nerika.muster@firma.example\n\nDatenschutz\nMax Muster\nmax.muster@firma.example", 'max.muster@firma.example'];
        yield 'Teilen als Überschrift' => ["## Stelle teilen\n\nkollegin@firma.example", 'kollegin@firma.example'];
        yield 'Teilen als Einleitung' => ["Diese Anzeige weiterempfehlen:\nMax Muster\nmax.muster@firma.example", 'max.muster@firma.example'];
    }

    #[DataProvider('nieZumBewerbenImBlock')]
    public function testNieZumBewerbenErkenntDatenschutzUndTeilenVorDerAdresseImBlock(string $text, string $adresse): void
    {
        self::assertContains($adresse, $this->suche->nieZumBewerben($text));
    }

    /**
     * Gegenproben: Eine Adresse zum Bewerben in einem anderen Absatz oder hinter einer eigenen Einleitung zum Bewerben
     * bleibt möglich.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function zumBewerbenTrotzDatenschutzDavor(): iterable
    {
        yield 'späterer Absatz mit eigener Überschrift' => ["## Datenschutz\nWir verarbeiten Ihre Daten nach der DSGVO.\n\n## Kontakt\nErika Muster\nerika.muster@firma.example", 'erika.muster@firma.example'];
        yield 'späterer Absatz nach einem Satz' => ["Hinweise zum Datenschutz finden Sie in unserer Datenschutzerklärung.\n\nErika Muster\nPersonalabteilung\nerika.muster@firma.example", 'erika.muster@firma.example'];
        yield 'Einleitung zum Bewerben näher an der Adresse' => ["Informationen zum Datenschutz erhalten Sie mit der Eingangsbestätigung.\nIhre Bewerbung senden Sie bitte an:\nErika Muster\nerika.muster@firma.example", 'erika.muster@firma.example'];
        yield 'andere Adresse dazwischen' => ["Datenschutz: datenschutz@firma.example\nErika Muster\nerika.muster@firma.example", 'erika.muster@firma.example'];
        yield 'Rückfragen und Bewerbungen' => ["Rückfragen und Bewerbungen an:\nMuster GmbH\nErika Muster, Personalabteilung\nMusterstr. 1, 00000 Musterstadt\nerika.muster@firma.example\n\nHinweise zum Datenschutz: datenschutz@firma.example", 'erika.muster@firma.example'];
        yield 'teilen als gewöhnliches Wort' => ["Wir teilen unsere Begeisterung für PHP.\nErika Muster\nerika.muster@firma.example", 'erika.muster@firma.example'];
    }

    #[DataProvider('zumBewerbenTrotzDatenschutzDavor')]
    public function testNieZumBewerbenVerwirftKeineAdresseAusEinemAnderenAbsatz(string $text, string $adresse): void
    {
        self::assertNotContains($adresse, $this->suche->nieZumBewerben($text));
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

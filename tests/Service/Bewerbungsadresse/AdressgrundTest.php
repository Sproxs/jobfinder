<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Adressgrund;
use App\Service\Bewerbungsadresse\AllgemeineAdresse;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\TrefferAdresse;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitensuche;
use PHPUnit\Framework\TestCase;

/**
 * Warum ein Treffer keine Bewerbungsadresse hat (#365, Regel 1), in einem Satz für „Wartet auf dich“, und welche
 * allgemeinen Adressen (info@, kontakt@ …) der Jobsuchende übernehmen kann (Regel 2, K2). Ohne Datenbank.
 */
final class AdressgrundTest extends TestCase
{
    private const string SEITE = 'https://www.muster-gmbh.example/kontakt';

    private const string ORIGINAL = 'https://karriere.muster-gmbh.example/stelle/4711';

    public function testFormular(): void
    {
        $webseite = self::webseite([self::fund('info@muster-gmbh.example', 'Muster GmbH · info@muster-gmbh.example')], bewerbungslink: 'https://www.muster-gmbh.example/karriere/bewerben');
        $adresse = self::treffer(webseite: $webseite);

        self::assertSame(Adressgrund::Formular, $adresse->grundOhneAdresse(true), 'das Formular geht der allgemeinen Adresse vor');
        self::assertSame('https://www.muster-gmbh.example/karriere/bewerben', $adresse->erkannt->bewerbungslink);
        self::assertStringContainsString('Formular', Adressgrund::Formular->satz());
    }

    public function testPortalVerlangtZaehltAlsFormular(): void
    {
        $adresse = self::treffer(new Adressergebnis([], true));

        self::assertSame(Adressgrund::Formular, $adresse->grundOhneAdresse(true));
        self::assertSame([], $adresse->allgemeineAdressen(), 'keine, wenn Mail ausgeschlossen ist');
    }

    public function testAllgemeineAdresse(): void
    {
        $adresse = self::treffer(webseite: self::webseite([self::fund('info@muster-gmbh.example', 'Muster GmbH, Musterweg 1 · info@muster-gmbh.example')]));

        self::assertSame(Adressgrund::AllgemeineAdresse, $adresse->grundOhneAdresse(true));
        self::assertEquals([new AllgemeineAdresse('info@muster-gmbh.example', self::SEITE, Fundort::Webseite)], $adresse->allgemeineAdressen());
        self::assertNull($adresse->wirksam(), 'automatisch geht nichts an sie (E7)');
    }

    public function testAllgemeineAdresseAusDerOriginalanzeige(): void
    {
        $original = new Originalanzeige(self::ORIGINAL, new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, new Adressergebnis([
            new Adressfund('kontakt@muster-gmbh.example', Adresseinordnung::Unklar, 'Kontakt: kontakt@muster-gmbh.example', false, Fundort::Originalanzeige),
        ], false));
        $adresse = self::treffer(originalanzeige: $original, webseite: Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-30 10:00:00')));

        self::assertSame(Adressgrund::AllgemeineAdresse, $adresse->grundOhneAdresse(true));
        self::assertEquals([new AllgemeineAdresse('kontakt@muster-gmbh.example', self::ORIGINAL, Fundort::Originalanzeige, 'in der Originalanzeige der Firma')], $adresse->allgemeineAdressen());
        self::assertSame('in der Originalanzeige der Firma', $adresse->allgemeineAdressen()[0]->wo());
    }

    /** #365, K7 (Mängelliste 2 zu PR #374): Auf einem Jobportal nennt auch die allgemeine Adresse das Portal. */
    public function testAllgemeineAdresseAufEinemJobportal(): void
    {
        $original = new Originalanzeige('https://www.get-in-it.de/jobsuche/p1', new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, new Adressergebnis([
            new Adressfund('kontakt@muster-gmbh.example', Adresseinordnung::Unklar, 'Kontakt: kontakt@muster-gmbh.example', false, Fundort::Originalanzeige),
        ], false));
        $adresse = self::treffer(originalanzeige: $original, webseite: Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-30 10:00:00')));

        self::assertSame('in der Anzeige auf get-in-it.de', $adresse->allgemeineAdressen()[0]->wo());
        self::assertSame('auf der Webseite der Firma', (new AllgemeineAdresse('info@muster-gmbh.example', self::SEITE, Fundort::Webseite))->wo());
    }

    /**
     * Nicht angeboten: Datenschutz, Teilen der Stelle, persönliche oder Bewerbungsadressen (die wählt die KI), Adressen
     * aus dem Anzeigentext, solange die KI noch liest, und bei einer Bewerbungsadresse oder ausgeschlossener Mail.
     */
    public function testNichtAngeboten(): void
    {
        $webseite = self::webseite([
            self::fund('datenschutz@muster-gmbh.example', 'Datenschutz: datenschutz@muster-gmbh.example'),
            self::fund('info@muster-gmbh.example', 'Fragen zum Datenschutz an info@muster-gmbh.example', Adresseinordnung::AndererZweck),
            self::fund('hello@muster-gmbh.example', 'Stelle per Mail teilen: hello@muster-gmbh.example', Adresseinordnung::AndererZweck),
            self::fund('erika.musterfrau@muster-gmbh.example', 'Ansprechpartnerin: erika.musterfrau@muster-gmbh.example'),
        ]);
        self::assertSame([], self::treffer(webseite: $webseite)->allgemeineAdressen());
        self::assertSame(Adressgrund::NichtsGefunden, self::treffer(webseite: $webseite)->grundOhneAdresse(true));

        $mitInfo = self::webseite([self::fund('info@muster-gmbh.example', 'info@muster-gmbh.example')]);
        self::assertSame([], self::treffer(webseite: $mitInfo, textlesungStehtAus: true)->allgemeineAdressen(), 'solange die KI den Text liest');
        self::assertSame([], self::treffer(new Adressergebnis([new Adressfund('jobs@muster-gmbh.example', Adresseinordnung::ZumBewerben, 'Bewerbung an jobs@muster-gmbh.example', false)], false), webseite: $mitInfo)->allgemeineAdressen());
        self::assertNull(self::treffer(new Adressergebnis([new Adressfund('jobs@muster-gmbh.example', Adresseinordnung::ZumBewerben, 'Bewerbung an jobs@muster-gmbh.example', false)], false), webseite: $mitInfo)->grundOhneAdresse(true));
        self::assertSame([], self::treffer(new Adressergebnis([], true), webseite: $mitInfo)->allgemeineAdressen(), 'Mail ausgeschlossen');
    }

    public function testSucheLaeuftNoch(): void
    {
        $seit = new \DateTimeImmutable('2026-12-30 10:00:00');

        self::assertSame(Adressgrund::SucheLaeuft, self::treffer(textlesungStehtAus: true)->grundOhneAdresse(true), 'die KI liest den Anzeigentext');
        self::assertSame(Adressgrund::SucheLaeuft, self::treffer(webseite: Webseitensuche::sucheOffen(1, $seit))->grundOhneAdresse(true), 'Websuche offen');
        self::assertSame(Adressgrund::SucheLaeuft, self::treffer(webseite: Webseitensuche::abrufOffen(1, $seit, [self::SEITE], false))->grundOhneAdresse(true), 'Abruf offen');
        $original = (new Originalanzeige(self::ORIGINAL, $seit, Abrufergebnis::Gelesen, new Adressergebnis([], false)))->mitAuswahl(Adressauswahl::offen(1, $seit));
        self::assertSame(Adressgrund::SucheLaeuft, self::treffer(originalanzeige: $original)->grundOhneAdresse(true), 'Auswahl in der Originalanzeige offen');
        self::assertSame(Adressgrund::SucheLaeuft, self::treffer()->grundOhneAdresse(true), 'die Webseite wurde noch nicht gesucht');
        self::assertSame(Adressgrund::NichtsGefunden, self::treffer()->grundOhneAdresse(false), 'Stelle nicht mehr ausgeschrieben: es wird nicht mehr gesucht');
    }

    public function testSeiteNichtErreichbar(): void
    {
        $am = new \DateTimeImmutable('2026-12-30 10:00:00');
        $original = new Originalanzeige(self::ORIGINAL, $am, Abrufergebnis::Fehlgeschlagen, new Adressergebnis([], false));
        $webseite = Webseitensuche::abrufOffen(1, $am, [self::SEITE], false)->abgerufen($am, [new Webseite(self::SEITE, Abrufergebnis::Fehlgeschlagen)], new Adressergebnis([], false), []);

        self::assertSame(Adressgrund::NichtErreichbar, self::treffer(originalanzeige: $original, webseite: $webseite)->grundOhneAdresse(true));
        self::assertSame(Adressgrund::NichtErreichbar, self::treffer(webseite: $webseite)->grundOhneAdresse(true), 'keine Originalanzeige, Webseite nicht erreichbar');
        self::assertSame(Adressgrund::NichtErreichbar, self::treffer(originalanzeige: $original, webseite: Webseitensuche::keineSeite(false, $am))->grundOhneAdresse(true));
    }

    public function testNichtsGefunden(): void
    {
        $am = new \DateTimeImmutable('2026-12-30 10:00:00');
        $original = new Originalanzeige(self::ORIGINAL, $am, Abrufergebnis::Gelesen, new Adressergebnis([], false));

        self::assertSame(Adressgrund::NichtsGefunden, self::treffer(originalanzeige: $original, webseite: Webseitensuche::keineSeite(false, $am))->grundOhneAdresse(true));
        self::assertSame(Adressgrund::NichtsGefunden, self::treffer(webseite: self::webseite([]))->grundOhneAdresse(true));
    }

    public function testEntferntUndEigeneAngabe(): void
    {
        $info = self::webseite([self::fund('info@muster-gmbh.example', 'info@muster-gmbh.example')]);
        $entfernt = new TrefferAdresse(new Adressergebnis([], false), null, true, webseite: $info);
        self::assertSame(Adressgrund::AllgemeineAdresse, $entfernt->grundOhneAdresse(true), 'mit der allgemeinen Adresse kommt man weiter');
        self::assertSame(Adressgrund::Entfernt, (new TrefferAdresse(new Adressergebnis([], false), null, true))->grundOhneAdresse(true));

        $eigene = new TrefferAdresse(new Adressergebnis([], false), 'bewerbung@muster-gmbh.example', true, webseite: $info);
        self::assertNull($eigene->grundOhneAdresse(true));
        self::assertSame([], $eigene->allgemeineAdressen());
    }

    public function testJederGrundHatEinenSatz(): void
    {
        $saetze = array_map(static fn (Adressgrund $grund): string => $grund->satz(), Adressgrund::cases());

        self::assertSame(\count($saetze), \count(array_unique($saetze)));
        foreach ($saetze as $satz) {
            self::assertMatchesRegularExpression('/^\p{Lu}.*\.$/u', $satz);
        }
    }

    private static function fund(string $adresse, string $fundstelle, Adresseinordnung $einordnung = Adresseinordnung::Unklar): Adressfund
    {
        return new Adressfund($adresse, $einordnung, $fundstelle, false, Fundort::Webseite);
    }

    /**
     * @param list<Adressfund> $funde
     */
    private static function webseite(array $funde, ?string $bewerbungslink = null): Webseitensuche
    {
        $am = new \DateTimeImmutable('2026-12-30 10:00:00');

        return Webseitensuche::abrufOffen(1, $am, [self::SEITE], false)
            ->abgerufen($am, [new Webseite(self::SEITE, Abrufergebnis::Gelesen, true)], new Adressergebnis($funde, false), array_fill_keys(array_map(static fn (Adressfund $fund): string => $fund->adresse, $funde), self::SEITE), $bewerbungslink)
            ->mitAuswahl(Adressauswahl::gewaehlt(null, 'Keine Adresse zum Bewerben.'));
    }

    private static function treffer(?Adressergebnis $text = null, ?Originalanzeige $originalanzeige = null, ?Webseitensuche $webseite = null, bool $textlesungStehtAus = false): TrefferAdresse
    {
        $text ??= new Adressergebnis([], false);
        $erkannt = Bewerbungsadressen::geltend($text, null, $textlesungStehtAus, $originalanzeige, $webseite);

        return new TrefferAdresse($erkannt, null, false, false, $originalanzeige, null, $textlesungStehtAus, $webseite);
    }
}

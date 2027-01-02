<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitensuche;
use PHPUnit\Framework\TestCase;

/**
 * Anzeigentext und Originalanzeige der Firma zusammen (#300, Konzept § 4.12): Die Originalanzeige zählt nur, wenn der
 * Text keine Bewerbungsadresse nennt; es gelten dieselben Regeln wie im Text (#299).
 */
final class AdressergebnisTest extends TestCase
{
    public function testAdresseNurAufDerFirmenseite(): void
    {
        $text = self::suche('Wir freuen uns auf dich. Fragen an team@firma.example');
        $firma = self::suche('Bitte senden Sie Ihre Bewerbung an jobs@firma.example.')->ausOriginalanzeige(null);

        $zusammen = $text->mitOriginalanzeige($firma);

        self::assertSame(Adressstand::Bewerbungsadresse, $zusammen->stand());
        self::assertSame('jobs@firma.example', $zusammen->bewerbungsadresse()?->adresse);
        self::assertSame(Fundort::Originalanzeige, $zusammen->bewerbungsadresse()->fundort);
        self::assertSame(['team@firma.example', 'jobs@firma.example'], array_map(static fn ($f): string => $f->adresse, $zusammen->funde));
        self::assertSame(Fundort::Anzeigentext, $zusammen->funde[0]->fundort);
    }

    public function testAdresseImTextGehtVor(): void
    {
        $text = self::suche('Bitte senden Sie Ihre Bewerbung an bewerbung@firma.example.');
        $firma = self::suche('Bitte senden Sie Ihre Bewerbung an jobs@firma.example.')->ausOriginalanzeige(null);

        $zusammen = $text->mitOriginalanzeige($firma);

        self::assertSame($text, $zusammen);
        self::assertSame(Fundort::Anzeigentext, $zusammen->bewerbungsadresse()?->fundort);
    }

    public function testGleicheAdresseZaehltEinmalMitBesterEinordnung(): void
    {
        $text = self::suche('Melde dich gern: jobs@firma.example');
        $firma = self::suche('Bitte senden Sie Ihre Bewerbung an jobs@firma.example.')->ausOriginalanzeige(null);

        $zusammen = $text->mitOriginalanzeige($firma);

        self::assertCount(1, $zusammen->funde);
        self::assertSame(Adresseinordnung::ZumBewerben, $zusammen->funde[0]->einordnung);
        self::assertSame(Fundort::Originalanzeige, $zusammen->funde[0]->fundort);
    }

    public function testPortalAufDerFirmenseiteVerhindertDieAdresse(): void
    {
        $firma = self::suche("Bewerbungen ausschließlich über unser Bewerberportal.\nBewerbung an jobs@firma.example")->ausOriginalanzeige('https://karriere.firma.example/jobs/1');

        $zusammen = self::suche('Wir freuen uns auf dich.')->mitOriginalanzeige($firma);

        self::assertSame(Adressstand::PortalVerlangt, $zusammen->stand());
        self::assertNull($zusammen->bewerbungsadresse());
        self::assertSame('https://karriere.firma.example/jobs/1', $zusammen->bewerbungslink);
    }

    public function testPortalImTextGiltAuchMitAdresseAufDerFirmenseite(): void
    {
        $text = self::suche('Bewerbungen ausschließlich über unser Bewerberportal.');
        $firma = self::suche('Bitte senden Sie Ihre Bewerbung an jobs@firma.example.')->ausOriginalanzeige(null);

        self::assertSame(Adressstand::PortalVerlangt, $text->mitOriginalanzeige($firma)->stand());
    }

    public function testMehrereAdressenZumBewerbenBleibenMehrdeutig(): void
    {
        $text = self::suche('Bitte senden Sie Ihre Bewerbung an a@firma.example. Oder senden Sie Ihre Bewerbung an b@firma.example.');
        self::assertSame(Adressstand::Mehrdeutig, $text->stand());
        $firma = self::suche('Bitte senden Sie Ihre Bewerbung an c@firma.example.')->ausOriginalanzeige(null);

        self::assertSame(Adressstand::Mehrdeutig, $text->mitOriginalanzeige($firma)->stand());
    }

    /**
     * #365, Regel 3: Der Bewerbungslink von der Webseite der Firma gilt, wenn Text und Originalanzeige keinen haben,
     * auch ohne Adresse von der Webseite und bei verlangtem Portal; einer aus der Originalanzeige geht vor.
     */
    public function testBewerbungslinkVonDerWebseite(): void
    {
        $am = new \DateTimeImmutable('2026-12-30 10:00:00');
        $webseite = Webseitensuche::abrufOffen(1, $am, ['https://www.firma.example/'], false)
            ->abgerufen($am, [new Webseite('https://www.firma.example/', Abrufergebnis::Gelesen, true)], new Adressergebnis([], false), [], 'https://www.firma.example/bewerben')
            ->mitAuswahl(Adressauswahl::regeln());

        self::assertSame('https://www.firma.example/bewerben', self::suche('Wir freuen uns auf dich.')->mitWebseite($webseite)->bewerbungslink);
        self::assertSame('https://www.firma.example/bewerben', self::suche('Bewerbungen ausschließlich über unser Bewerberportal.')->mitWebseite($webseite)->bewerbungslink);
        $original = self::suche('Wir freuen uns auf dich.')->ausOriginalanzeige('https://karriere.firma.example/stelle/4711');
        self::assertSame('https://karriere.firma.example/stelle/4711', self::suche('Wir freuen uns auf dich.')->mitOriginalanzeige($original)->mitWebseite($webseite)->bewerbungslink);
        self::assertNull(Webseitensuche::sucheOffen(1, $am)->bewerbungslink, 'nur von abgerufenen Seiten');
    }

    /** #365, Regel 4 (K7): Adressen der Domain eines Jobportals zählen nie, auch nicht von Subdomains. */
    public function testOhneDomain(): void
    {
        $seite = self::suche("Bitte senden Sie Ihre Bewerbung an jobs@muster.example.\nKontakt zum Portal: beispiel-service@get-in-it.de, beispiel@news.get-in-it.de")->ausOriginalanzeige(null);

        self::assertSame(['jobs@muster.example'], array_map(static fn ($f): string => $f->adresse, $seite->ohneDomain('get-in-it.de')->funde));
    }

    /**
     * #365, K7 (Mängelliste 2 zu PR #374): Adressen des Portals stehen auch nicht in Zeile, Überschrift und Umgebung der
     * übrigen Adressen, auch nicht verschleiert geschrieben; gespeichert wird und an die KI geht nur das Ergebnis.
     */
    public function testOhneDomainMachtAdressenDesPortalsInDerUmgebungUnkenntlich(): void
    {
        $fund = new Adressfund(
            'jobs@muster.example',
            Adresseinordnung::ZumBewerben,
            'Bewerbung an jobs@muster.example oder an Beispiel-Service@Get-In-It.de',
            false,
            Fundort::Originalanzeige,
            ueberschrift: 'Kontakt (beispiel@get-in-it.de)',
            davor: 'Fragen an beispiel (at) news.get-in-it (dot) de oder beispiel [at] get-in-it [punkt] de.',
            danach: 'Portal: beispiel-service @ get-in-it.de. Firma: info@muster.example, nicht beispiel@get-in-it.de.example',
        );

        $ohne = (new Adressergebnis([$fund], false))->ohneDomain('get-in-it.de')->funde[0];

        self::assertSame('Bewerbung an jobs@muster.example oder an '.Adressergebnis::ENTFERNT, $ohne->fundstelle);
        self::assertSame('Kontakt ('.Adressergebnis::ENTFERNT.')', $ohne->ueberschrift);
        self::assertSame('Fragen an '.Adressergebnis::ENTFERNT.' oder '.Adressergebnis::ENTFERNT.'.', $ohne->davor);
        self::assertSame('Portal: '.Adressergebnis::ENTFERNT.'. Firma: info@muster.example, nicht beispiel@get-in-it.de.example', $ohne->danach);
        self::assertSame(['jobs@muster.example', Adresseinordnung::ZumBewerben, Fundort::Originalanzeige], [$ohne->adresse, $ohne->einordnung, $ohne->fundort]);
    }

    private static function suche(string $text): Adressergebnis
    {
        return (new Bewerbungsadresssuche())->imText($text);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Fundort;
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

    private static function suche(string $text): \App\Service\Bewerbungsadresse\Adressergebnis
    {
        return (new Bewerbungsadresssuche())->imText($text);
    }
}

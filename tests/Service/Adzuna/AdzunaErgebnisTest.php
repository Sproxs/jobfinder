<?php

declare(strict_types=1);

namespace App\Tests\Service\Adzuna;

use App\Service\Adzuna\AdzunaAntwort;
use App\Service\Adzuna\AdzunaErgebnis;
use App\Service\Adzuna\UngueltigeAdzunaAntwort;
use PHPUnit\Framework\TestCase;

/**
 * Die Antworten in tests/Fixtures/adzuna/ sind nach der Doku von Adzuna nachgebaut, nicht echt (Entscheidung des PO
 * vom 19.12.2026, #235): Ein Folge-Ticket ersetzt sie durch echte, anonymisierte Antworten, sobald ein Key da ist.
 */
final class AdzunaErgebnisTest extends TestCase
{
    public function testLiestTrefferzahlUndAnzeigenOhneHervorhebungen(): void
    {
        $ergebnis = AdzunaErgebnis::ausAntwort(new AdzunaAntwort(200, self::fixture('suche-php-muenchen.json')));

        self::assertSame(137, $ergebnis->trefferzahl);
        self::assertCount(3, $ergebnis->anzeigen);
        self::assertSame('5012345678', $ergebnis->anzeigen[0]->id);
        self::assertSame('Muster Software GmbH', $ergebnis->anzeigen[0]->firma);
        self::assertSame('PHP Entwickler (m/w/d)', $ergebnis->anzeigen[0]->titel);
        self::assertFalse($ergebnis->anzeigen[0]->gehaltGeschaetzt);
        self::assertTrue($ergebnis->anzeigen[1]->gehaltGeschaetzt);
        self::assertSame('Webentwickler PHP & JavaScript', $ergebnis->anzeigen[2]->titel);
        self::assertFalse($ergebnis->anzeigen[2]->gehaltGeschaetzt);
    }

    public function testFehlerstatusIstUngueltig(): void
    {
        $this->expectException(UngueltigeAdzunaAntwort::class);
        $this->expectExceptionMessage('HTTP 401');

        AdzunaErgebnis::ausAntwort(new AdzunaAntwort(401, self::fixture('fehler-auth.json')));
    }

    public function testKeinJsonIstUngueltig(): void
    {
        $this->expectException(UngueltigeAdzunaAntwort::class);

        AdzunaErgebnis::ausAntwort(new AdzunaAntwort(200, '<html>'));
    }

    public function testAnzeigeOhneIdIstUngueltig(): void
    {
        $this->expectException(UngueltigeAdzunaAntwort::class);

        AdzunaErgebnis::ausAntwort(new AdzunaAntwort(200, '{"count":1,"results":[{"title":"PHP"}]}'));
    }

    public function testAnzeigeOhneFirmaHatLeereFirma(): void
    {
        $ergebnis = AdzunaErgebnis::ausAntwort(new AdzunaAntwort(200, '{"count":1,"results":[{"id":7,"title":"PHP"}]}'));

        self::assertSame('7', $ergebnis->anzeigen[0]->id);
        self::assertSame('', $ergebnis->anzeigen[0]->firma);
    }

    private static function fixture(string $datei): string
    {
        $inhalt = file_get_contents(__DIR__.'/../../Fixtures/adzuna/'.$datei);
        self::assertIsString($inhalt);

        return $inhalt;
    }
}

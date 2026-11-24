<?php

declare(strict_types=1);

namespace App\Tests\Service\Lebenslauf;

use App\Service\Lebenslauf\Textbereinigung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextbereinigungTest extends TestCase
{
    #[DataProvider('faelle')]
    public function testBereinigt(string $roh, string $erwartet): void
    {
        self::assertSame($erwartet, (new Textbereinigung())->bereinigen($roh));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function faelle(): iterable
    {
        yield 'unverändert' => ["Lebenslauf\nErika Musterfrau", "Lebenslauf\nErika Musterfrau"];
        yield 'Windows- und Mac-Zeilenenden' => ["eins\r\nzwei\rdrei", "eins\nzwei\ndrei"];
        yield 'Tabs und mehrfache Leerzeichen' => ["2021\t-  heute:\t\tPHP", '2021 - heute: PHP'];
        yield 'geschützte Leerzeichen' => ["Beispiel\u{00A0}GmbH", 'Beispiel GmbH'];
        yield 'Leerraum am Zeilenrand' => ["  Symfony  \n\tDocker \t", "Symfony\nDocker"];
        yield 'höchstens eine Leerzeile' => ["Ausbildung\n\n\n \n\nBerufserfahrung", "Ausbildung\n\nBerufserfahrung"];
        yield 'Seitenumbruch und Steuerzeichen' => ["Seite 1\fSeite 2\x00\x07", "Seite 1\n\nSeite 2"];
        yield 'Leerraum am Anfang und Ende' => ["\n\n  Lebenslauf\n\n", 'Lebenslauf'];
        yield 'Umlaute bleiben' => ['Fachinformatikerin für Anwendungsentwicklung, München', 'Fachinformatikerin für Anwendungsentwicklung, München'];
        yield 'ungültiges UTF-8 wird ersetzt' => ["Ma\xFFrkt", 'Ma?rkt'];
        yield 'nur Leerraum' => [" \n\t\f\r\n ", ''];
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Suchprofil;

use App\Service\Suchprofil\Listeneingabe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListeneingabeTest extends TestCase
{
    /**
     * @param list<string> $erwartet
     */
    #[DataProvider('eingaben')]
    public function testZerlegtEineZeileProEintrag(string $eingabe, array $erwartet): void
    {
        self::assertSame($erwartet, Listeneingabe::zerlegen($eingabe));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function eingaben(): iterable
    {
        yield 'leer' => ['', []];
        yield 'nur Leerraum' => ["  \n\t\n ", []];
        yield 'ein Eintrag' => ['Symfony', ['Symfony']];
        yield 'mehrere Zeilen' => ["Symfony\nShopware\nTYPO3", ['Symfony', 'Shopware', 'TYPO3']];
        yield 'Windows-Zeilenenden' => ["Symfony\r\nShopware\rTYPO3", ['Symfony', 'Shopware', 'TYPO3']];
        yield 'Rand wird abgeschnitten' => ["  Symfony  \n\tShopware ", ['Symfony', 'Shopware']];
        yield 'Leerzeilen fallen weg' => ["Symfony\n\n   \nShopware\n", ['Symfony', 'Shopware']];
        yield 'Leerraum im Eintrag wird zusammengefasst' => ["PHP   Entwickler\nMuster\tGmbH", ['PHP Entwickler', 'Muster GmbH']];
        yield 'Kommas bleiben Teil des Eintrags' => ['Muster, Söhne & Co. KG', ['Muster, Söhne & Co. KG']];
        yield 'Dubletten ohne Rücksicht auf Groß/klein, der erste bleibt' => ["Symfony\nsymfony\nSYMFONY\nÄrzte\närzte", ['Symfony', 'Ärzte']];
    }

    public function testFuegtEintraegeZeilenweiseZusammen(): void
    {
        self::assertSame("Symfony\nShopware", Listeneingabe::zusammenfuegen(['Symfony', 'Shopware']));
        self::assertSame('', Listeneingabe::zusammenfuegen([]));
    }
}

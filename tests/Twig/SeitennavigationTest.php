<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Twig\Seitennavigation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Auswahl der Seitenzahlen für die Seitennavigation von Trefferliste und Sichtungen (#96):
 * erste und letzte Seite, die aktuelle mit je zwei Nachbarn, Lücken als null („…“).
 */
final class SeitennavigationTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, list<int|null>}>
     */
    public static function seiten(): iterable
    {
        yield 'nur eine Seite' => [1, 1, [1]];
        yield 'Seite 1 von 12' => [1, 12, [1, 2, 3, null, 12]];
        yield 'Seite 6 von 12' => [6, 12, [1, null, 4, 5, 6, 7, 8, null, 12]];
        yield 'Seite 12 von 12' => [12, 12, [1, null, 10, 11, 12]];
        yield 'Seite 4 von 12: Nachbarn schließen an die erste an' => [4, 12, [1, 2, 3, 4, 5, 6, null, 12]];
        yield 'Seite 9 von 12: Nachbarn schließen an die letzte an' => [9, 12, [1, null, 7, 8, 9, 10, 11, 12]];
        yield 'Seite 5 von 12: eine einzelne fehlende Seite wird gezeigt statt „…“' => [5, 12, [1, 2, 3, 4, 5, 6, 7, null, 12]];
        yield 'Seite 8 von 12: auch am Ende' => [8, 12, [1, null, 6, 7, 8, 9, 10, 11, 12]];
        yield 'Seite 3 von 5: alle Seiten' => [3, 5, [1, 2, 3, 4, 5]];
        yield 'Seite 2 von 2' => [2, 2, [1, 2]];
    }

    /**
     * @param list<int|null> $erwartet
     */
    #[DataProvider('seiten')]
    public function testSeitenzahlen(int $seite, int $seiten, array $erwartet): void
    {
        self::assertSame($erwartet, new Seitennavigation()->seitenzahlen($seite, $seiten));
    }

    public function testSeiteAusserhalbWirdBegrenzt(): void
    {
        self::assertSame([1, 2, 3], new Seitennavigation()->seitenzahlen(99, 3));
        self::assertSame([1, 2, 3], new Seitennavigation()->seitenzahlen(0, 3));
    }
}

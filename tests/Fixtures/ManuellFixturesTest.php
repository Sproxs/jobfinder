<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Service\Testdaten\Anonymisierung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die gespeicherten Seiten für „Stelle per URL“ in tests/Fixtures/manuell/: anonymisiert, also ohne echte
 * Mailadressen, Telefonnummern oder Namen.
 */
final class ManuellFixturesTest extends TestCase
{
    private const string VERZEICHNIS = __DIR__.'/manuell';

    /**
     * @return iterable<string, array{string}>
     */
    public static function dateien(): iterable
    {
        foreach (glob(self::VERZEICHNIS.'/*.html') ?: [] as $datei) {
            yield basename($datei) => [$datei];
        }
    }

    public function testEsGibtSeitenMitUndOhneLesbarenText(): void
    {
        self::assertSame(['jobboerse-latin1.html', 'karriereseite.html', 'nur-javascript.html'], array_keys(iterator_to_array(self::dateien())));
    }

    #[DataProvider('dateien')]
    public function testIstAnonymisiert(string $datei): void
    {
        $inhalt = (string) file_get_contents($datei);
        if (!mb_check_encoding($inhalt, 'UTF-8')) {
            $inhalt = mb_convert_encoding($inhalt, 'UTF-8', 'ISO-8859-1');
        }

        self::assertSame($inhalt, (new Anonymisierung())->text($inhalt), 'Die Anonymisierung würde noch etwas ersetzen.');
    }
}

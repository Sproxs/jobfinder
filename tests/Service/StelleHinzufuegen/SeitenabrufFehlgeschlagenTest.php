<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Welche Fehler beim Abruf einer Seite vorübergehend sind (#366, K6): Zeitlimit, nicht erreichbar, HTTP 429 und 5xx;
 * alle übrigen nicht.
 */
final class SeitenabrufFehlgeschlagenTest extends TestCase
{
    /**
     * @return iterable<string, array{SeitenabrufFehlgeschlagen, bool}>
     */
    public static function fehler(): iterable
    {
        yield 'Zeitlimit' => [SeitenabrufFehlgeschlagen::zeitUeberschritten(10), true];
        yield 'nicht erreichbar' => [SeitenabrufFehlgeschlagen::nichtErreichbar(), true];
        yield 'HTTP 429' => [SeitenabrufFehlgeschlagen::httpStatus(429), true];
        yield 'HTTP 500' => [SeitenabrufFehlgeschlagen::httpStatus(500), true];
        yield 'HTTP 503' => [SeitenabrufFehlgeschlagen::httpStatus(503), true];
        yield 'HTTP 403' => [SeitenabrufFehlgeschlagen::httpStatus(403), false];
        yield 'HTTP 404' => [SeitenabrufFehlgeschlagen::httpStatus(404), false];
        yield 'HTTP 410' => [SeitenabrufFehlgeschlagen::httpStatus(410), false];
        yield 'Ziel abgelehnt (etwa robots.txt)' => [SeitenabrufFehlgeschlagen::zielAbgelehnt(), false];
        yield 'nicht erlaubt' => [SeitenabrufFehlgeschlagen::nichtErlaubt(), false];
        yield 'keine Webseite' => [SeitenabrufFehlgeschlagen::keineWebseite('application/pdf'), false];
        yield 'zu groß' => [SeitenabrufFehlgeschlagen::zuGross(2 * 1024 * 1024), false];
        yield 'zu viele Weiterleitungen' => [SeitenabrufFehlgeschlagen::zuVieleWeiterleitungen(), false];
    }

    #[DataProvider('fehler')]
    public function testVoruebergehendSindNurZeitlimitNichtErreichbar429Und5xx(SeitenabrufFehlgeschlagen $fehler, bool $voruebergehend): void
    {
        self::assertSame($voruebergehend, $fehler->voruebergehend);
    }
}

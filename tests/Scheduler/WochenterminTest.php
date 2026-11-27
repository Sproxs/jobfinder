<?php

declare(strict_types=1);

namespace App\Tests\Scheduler;

use App\Scheduler\Wochentermin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WochenterminTest extends TestCase
{
    private static function zeit(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
    }

    private static function naechster(string $termin, string $nach): string
    {
        $naechster = (new Wochentermin($termin, new \DateTimeZone('Europe/Berlin')))->getNextRunDate(self::zeit($nach));

        return $naechster->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s T');
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function abstaende(): iterable
    {
        yield 'gleich' => ['sunday 03:00', 'sunday 03:00', 0];
        yield 'Groß/Kleinschreibung egal' => ['Sunday 03:00', 'sunday 03:00', 0];
        yield 'eine Stunde' => ['sunday 03:00', 'sunday 04:00', 60];
        yield 'andersherum' => ['sunday 04:00', 'sunday 03:00', 60];
        yield 'über Mitternacht' => ['saturday 23:30', 'sunday 00:15', 45];
        yield 'über das Wochenende' => ['sunday 23:00', 'monday 01:00', 120];
        yield 'halbe Woche' => ['monday 00:00', 'thursday 12:00', 3 * 24 * 60 + 12 * 60];
        yield 'ein Tag' => ['saturday 03:00', 'sunday 03:00', 24 * 60];
    }

    #[DataProvider('abstaende')]
    public function testAbstandInMinutenInnerhalbDerWoche(string $a, string $b, int $minuten): void
    {
        self::assertSame($minuten, (new Wochentermin($a))->abstandInMinuten(new Wochentermin($b)));
    }

    public function testNaechsterSonntagNachts(): void
    {
        // 25.11.2026 ist ein Mittwoch
        self::assertSame('2026-11-29 03:00:00 CET', self::naechster('sunday 03:00', '2026-11-25 10:00:00'));
    }

    public function testDanachJedeWoche(): void
    {
        self::assertSame('2026-12-06 03:00:00 CET', self::naechster('sunday 03:00', '2026-11-29 03:00:00'));
    }

    public function testAmSelbenTagVorDerUhrzeitNochHeute(): void
    {
        self::assertSame('2026-11-29 03:00:00 CET', self::naechster('sunday 03:00', '2026-11-29 02:59:59'));
    }

    public function testAmSelbenTagNachDerUhrzeitErstNaechsteWoche(): void
    {
        self::assertSame('2026-12-06 03:00:00 CET', self::naechster('sunday 03:00', '2026-11-29 03:00:01'));
    }

    public function testUhrzeitBleibtUeberDieZeitumstellung(): void
    {
        self::assertSame('2027-03-28 03:00:00 CEST', self::naechster('sunday 03:00', '2027-03-21 03:00:00'));
        self::assertSame('2027-04-04 03:00:00 CEST', self::naechster('sunday 03:00', '2027-03-28 03:00:00'));
        self::assertSame('2027-10-31 03:00:00 CET', self::naechster('sunday 03:00', '2027-10-24 03:00:00'));
    }

    public function testRechnetInDerEigenenZeitzone(): void
    {
        $nach = new \DateTimeImmutable('2026-11-29 01:30:00', new \DateTimeZone('UTC')); // 02:30 in Berlin

        $naechster = (new Wochentermin('sunday 03:00', new \DateTimeZone('Europe/Berlin')))->getNextRunDate($nach);

        self::assertEquals(self::zeit('2026-11-29 03:00:00'), $naechster);
    }

    public function testAndererTagUndUhrzeit(): void
    {
        self::assertSame('2026-11-25 22:30:00 CET', self::naechster('Wednesday 22:30', '2026-11-25 10:00:00'));
    }

    public function testBeschreibung(): void
    {
        self::assertSame('wöchentlich, sunday 03:00', (string) new Wochentermin('sunday 03:00'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ungueltigeTermine(): iterable
    {
        yield 'leer' => [''];
        yield 'ohne Uhrzeit' => ['sunday'];
        yield 'deutsch' => ['Sonntag 03:00'];
        yield 'Uhrzeit zu groß' => ['sunday 24:00'];
        yield 'relativ' => ['+1 week'];
        yield 'mit Sekunden' => ['sunday 03:00:00'];
    }

    #[DataProvider('ungueltigeTermine')]
    public function testUngueltigerTerminWirdAbgelehnt(string $termin): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Wochentermin($termin);
    }
}

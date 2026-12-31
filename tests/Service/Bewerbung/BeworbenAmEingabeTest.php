<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbung;

use App\Service\Bewerbung\BeworbenAmEingabe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Eigenes Datum „Beworben am“ aus dem Formular der Detailansicht (#330, F7, Konzept § 4.11): ein Tag als `JJJJ-MM-TT`,
 * höchstens heute nach Europe/Berlin; leer heißt „automatisch“.
 */
final class BeworbenAmEingabeTest extends TestCase
{
    public function testEinTagWirdZuMitternachtInBerlin(): void
    {
        $tag = BeworbenAmEingabe::lesen('2026-11-20', new \DateTimeImmutable('2026-12-15 12:00:00', new \DateTimeZone('Europe/Berlin')));

        self::assertSame('2026-11-20 00:00:00 Europe/Berlin', $tag?->format('Y-m-d H:i:s e'));
    }

    public function testDieUntergrenzeSelbstIstErlaubt(): void
    {
        $tag = BeworbenAmEingabe::lesen('2000-01-01', new \DateTimeImmutable('2026-12-15 12:00:00', new \DateTimeZone('Europe/Berlin')));

        self::assertSame('2000-01-01', $tag?->format('Y-m-d'));
    }

    public function testLeerHeisstAutomatisch(): void
    {
        $jetzt = new \DateTimeImmutable('2026-12-15 12:00:00', new \DateTimeZone('Europe/Berlin'));

        self::assertNull(BeworbenAmEingabe::lesen('', $jetzt));
        self::assertNull(BeworbenAmEingabe::lesen("  \t", $jetzt));
    }

    public function testHeuteGiltNachEuropeBerlin(): void
    {
        // 23:30 UTC am 15.12. ist in Berlin schon der 16.12.
        $jetzt = new \DateTimeImmutable('2026-12-15 23:30:00', new \DateTimeZone('UTC'));

        self::assertSame('2026-12-16', BeworbenAmEingabe::lesen('2026-12-16', $jetzt)?->format('Y-m-d'));
        self::assertSame('2026-12-15', BeworbenAmEingabe::lesen(' 2026-12-15 ', $jetzt)?->format('Y-m-d'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Das Datum liegt in der Zukunft');
        BeworbenAmEingabe::lesen('2026-12-17', $jetzt);
    }

    public function testMorgenNachBerlinIstZukunftAuchWennEsInUtcNochHeuteIst(): void
    {
        // 00:30 in Berlin am 16.12. ist in UTC noch der 15.12.: der 16.12. gilt als heute, der 17.12. nicht
        $jetzt = new \DateTimeImmutable('2026-12-16 00:30:00', new \DateTimeZone('Europe/Berlin'));

        self::assertSame('2026-12-16', BeworbenAmEingabe::lesen('2026-12-16', $jetzt)?->format('Y-m-d'));
        $this->expectException(\InvalidArgumentException::class);
        BeworbenAmEingabe::lesen('2026-12-17', $jetzt);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ungueltig(): iterable
    {
        yield 'Text' => ['gestern'];
        yield 'deutsches Format' => ['20.11.2026'];
        yield 'nicht existierender Tag' => ['2026-02-30'];
        yield 'Monat 13' => ['2026-13-01'];
        yield 'mit Uhrzeit' => ['2026-11-20 10:00'];
        yield 'ohne führende Null' => ['2026-1-5'];
        yield 'Jahr 0 (lehnt PostgreSQL ab)' => ['0000-01-01'];
        yield 'vor der Untergrenze' => ['1999-12-31'];
    }

    #[DataProvider('ungueltig')]
    public function testUngueltigesDatumWirdAbgelehnt(string $eingabe): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kein gültiges Datum');

        BeworbenAmEingabe::lesen($eingabe, new \DateTimeImmutable('2026-12-15 12:00:00', new \DateTimeZone('Europe/Berlin')));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbung;

use App\Entity\Bewerbungsstand;
use App\Service\Bewerbung\Funkstille;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Funkstille (#214, Konzept § 4.11, Option A vom PO am 15.12.2026): Ein Termin ab heute unterdrückt den Hinweis.
 * Sonst läuft die Frist ab dem späteren von Wechsel auf „Beworben“ und letztem vergangenen Termin; Funkstille,
 * wenn dieser Bezugstag mindestens X Kalendertage (Europe/Berlin) her ist.
 */
final class FunkstilleTest extends TestCase
{
    private const string BEWORBEN_AM = '2026-03-01 10:00:00';

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function grenzeOhneTermin(): iterable
    {
        // Beworben am 1.3., X = 14: ab dem 15.3. (00:00) Funkstille
        yield 'X − 1 Tage, spät am Abend' => ['2026-03-14 23:59:59', false];
        yield 'genau X Tage, kurz nach Mitternacht' => ['2026-03-15 00:00:00', true];
        yield 'genau X Tage, früher als die Uhrzeit des Wechsels' => ['2026-03-15 09:00:00', true];
        yield 'X + 1 Tage' => ['2026-03-16 12:00:00', true];
        yield 'am Tag des Wechsels' => ['2026-03-01 18:00:00', false];
    }

    #[DataProvider('grenzeOhneTermin')]
    public function testOhneTerminZaehltDerWechselAufBeworben(string $jetzt, bool $erwartet): void
    {
        self::assertSame($erwartet, $this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, [], $jetzt, 14));
    }

    /**
     * @return iterable<string, array{Bewerbungsstand}>
     */
    public static function andereStaende(): iterable
    {
        foreach (Bewerbungsstand::cases() as $stand) {
            if (Bewerbungsstand::Beworben !== $stand) {
                yield $stand->value => [$stand];
            }
        }
    }

    #[DataProvider('andereStaende')]
    public function testNurImStandBeworben(Bewerbungsstand $stand): void
    {
        self::assertFalse($this->besteht($stand, self::BEWORBEN_AM, [], '2026-06-01 12:00:00', 14));
    }

    /**
     * @return iterable<string, array{list<string>, string, bool}>
     */
    public static function mitTerminen(): iterable
    {
        // Nachfassen am 16.3.: Frist läuft ab dem 16.3. neu, Hinweis ab dem 30.3.
        yield 'Nachfassen heute' => [['2026-03-16'], '2026-03-16 12:00:00', false];
        yield 'Nachfassen vor X − 1 Tagen' => [['2026-03-16'], '2026-03-29 23:59:59', false];
        yield 'Nachfassen vor X Tagen' => [['2026-03-16'], '2026-03-30 00:00:00', true];
        // Ein künftiger Termin unterdrückt den Hinweis, egal wie lange der Wechsel her ist
        yield 'Gespräch in drei Wochen' => [['2026-04-06'], '2026-03-20 12:00:00', false];
        yield 'Gespräch morgen' => [['2026-03-21'], '2026-03-20 12:00:00', false];
        // Nach dem Gespräch läuft die Frist ab dem Gesprächstag
        yield 'Gespräch vor X − 1 Tagen' => [['2026-04-06'], '2026-04-19 12:00:00', false];
        yield 'Gespräch vor X Tagen' => [['2026-04-06'], '2026-04-20 00:00:00', true];
        // Ein Termin vor dem Wechsel auf „Beworben“ verschiebt die Frist nicht
        yield 'Frist vor dem Wechsel' => [['2026-02-20'], '2026-03-15 00:00:00', true];
        // Es zählt der letzte vergangene Termin, ein künftiger geht immer vor
        yield 'mehrere vergangene, letzter zählt' => [['2026-03-05', '2026-03-10'], '2026-03-23 12:00:00', false];
        yield 'mehrere vergangene, letzter vor X Tagen' => [['2026-03-10', '2026-03-05'], '2026-03-24 00:00:00', true];
        yield 'vergangener und künftiger' => [['2026-03-05', '2026-05-01'], '2026-04-20 12:00:00', false];
    }

    /**
     * @param list<string> $termine
     */
    #[DataProvider('mitTerminen')]
    public function testTermine(array $termine, string $jetzt, bool $erwartet): void
    {
        self::assertSame($erwartet, $this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, $termine, $jetzt, 14));
    }

    public function testXTageAusDenEinstellungen(): void
    {
        self::assertFalse($this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, [], '2026-03-01 23:00:00', 1));
        self::assertTrue($this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, [], '2026-03-02 00:00:00', 1));
        self::assertFalse($this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, [], '2026-03-31 12:00:00', 31));
        self::assertTrue($this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, [], '2026-04-01 00:00:00', 31));
    }

    public function testKalendertageInEuropeBerlin(): void
    {
        // Wechsel am 1.3. um 23:30 UTC ist in Berlin schon der 2.3.; „jetzt“ 15.3. 23:30 UTC ist in Berlin der 16.3.
        $funkstille = new Funkstille();
        $beworben = new \DateTimeImmutable('2026-03-01 23:30:00', new \DateTimeZone('UTC'));

        self::assertFalse($funkstille->besteht(Bewerbungsstand::Beworben, $beworben, [], new \DateTimeImmutable('2026-03-15 22:30:00', new \DateTimeZone('UTC')), 14));
        self::assertTrue($funkstille->besteht(Bewerbungsstand::Beworben, $beworben, [], new \DateTimeImmutable('2026-03-15 23:30:00', new \DateTimeZone('UTC')), 14));
    }

    public function testSehrGrosseZahlVonTagen(): void
    {
        self::assertFalse($this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, [], '2099-01-01 00:00:00', 2147483647));
    }

    public function testXMussMindestensEinsSein(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->besteht(Bewerbungsstand::Beworben, self::BEWORBEN_AM, [], '2026-03-15 00:00:00', 0);
    }

    /**
     * @param list<string> $termine Daten der Termine (Y-m-d)
     */
    private function besteht(Bewerbungsstand $stand, string $standGeaendertAm, array $termine, string $jetzt, int $tage): bool
    {
        $berlin = new \DateTimeZone('Europe/Berlin');

        return (new Funkstille())->besteht(
            $stand,
            new \DateTimeImmutable($standGeaendertAm, $berlin),
            // Wie Doctrine eine DATE-Spalte liest: 00:00 in der Zeitzone von PHP
            array_map(static fn (string $datum): \DateTimeImmutable => new \DateTimeImmutable($datum), $termine),
            new \DateTimeImmutable($jetzt, $berlin),
            $tage,
        );
    }
}

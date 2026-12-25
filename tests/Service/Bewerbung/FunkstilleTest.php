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
     * Der Beginn ist der Tag, an dem die Funkstille eingesetzt hat: Bezugstag + X, 00:00 in Europe/Berlin.
     */
    public function testBeginnIstBezugstagPlusXTage(): void
    {
        self::assertNull($this->beginn(self::BEWORBEN_AM, [], '2026-03-14 23:59:59'));
        self::assertSame('2026-03-15 00:00:00 Europe/Berlin', $this->tag($this->beginn(self::BEWORBEN_AM, [], '2026-03-15 00:00:00')));
        self::assertSame('2026-03-15 00:00:00 Europe/Berlin', $this->tag($this->beginn(self::BEWORBEN_AM, [], '2026-04-20 12:00:00')), 'derselbe Beginn, solange sie andauert');
        self::assertSame('2026-03-30 00:00:00 Europe/Berlin', $this->tag($this->beginn(self::BEWORBEN_AM, ['2026-03-16'], '2026-03-30 08:00:00')), 'nach „Nachfassen“');
        self::assertNull($this->beginn(self::BEWORBEN_AM, ['2026-04-06'], '2026-03-20 12:00:00'), 'künftiger Termin');
        self::assertNull((new Funkstille())->beginn(Bewerbungsstand::Gespraech, self::berlin(self::BEWORBEN_AM), [], self::berlin('2026-06-01 12:00:00'), 14));
    }

    /**
     * #264: Die Tagesmail meldet eine Funkstille einmal, wenn sie beginnt. Endet sie (Nachfassen, Termin oder
     * Standwechsel) und beginnt später neu, liegt ihr neuer Beginn nach der letzten Meldung: Sie wird wieder gemeldet.
     *
     * @return iterable<string, array{string, list<string>, string, ?string, bool}>
     */
    public static function meldungen(): iterable
    {
        // Beworben am 1.3., X = 14: Funkstille ab dem 15.3.
        yield 'noch keine Funkstille' => [self::BEWORBEN_AM, [], '2026-03-14 07:00:00', null, false];
        yield 'nie gemeldet' => [self::BEWORBEN_AM, [], '2026-03-15 07:00:00', null, true];
        yield 'beim Einschalten schon lange bestehend, nie gemeldet' => [self::BEWORBEN_AM, [], '2026-06-01 07:00:00', null, true];
        yield 'am Tag des Beginns gemeldet, am nächsten Tag' => [self::BEWORBEN_AM, [], '2026-03-16 07:00:00', '2026-03-15 07:00:00', false];
        yield 'später gemeldet, dauert noch an' => [self::BEWORBEN_AM, [], '2026-05-01 07:00:00', '2026-04-01 07:00:00', false];
        yield 'am selben Tag noch einmal' => [self::BEWORBEN_AM, [], '2026-03-15 18:00:00', '2026-03-15 07:00:00', false];
        // Nachfassen am 16.3.: neue Funkstille ab dem 30.3.
        yield 'nach Nachfassen, vor der neuen Funkstille' => [self::BEWORBEN_AM, ['2026-03-16'], '2026-03-29 07:00:00', '2026-03-15 07:00:00', false];
        yield 'nach Nachfassen, neue Funkstille' => [self::BEWORBEN_AM, ['2026-03-16'], '2026-03-30 07:00:00', '2026-03-15 07:00:00', true];
        yield 'neue Funkstille nach Nachfassen schon gemeldet' => [self::BEWORBEN_AM, ['2026-03-16'], '2026-03-31 07:00:00', '2026-03-30 07:00:00', false];
        // Ein Gespräch am 6.4. beendet sie bis dahin, danach läuft die Frist ab dem Gesprächstag
        yield 'nach Gespräch, neue Funkstille' => [self::BEWORBEN_AM, ['2026-04-06'], '2026-04-20 07:00:00', '2026-03-15 07:00:00', true];
        // Standwechsel: am 18.3. wieder auf „Beworben“ (etwa nach „Gespräch“), Funkstille ab dem 1.4.
        yield 'nach Standwechsel, neue Funkstille' => ['2026-03-18 09:00:00', [], '2026-04-01 07:00:00', '2026-03-15 07:00:00', true];
        yield 'nach Standwechsel, noch keine' => ['2026-03-18 09:00:00', [], '2026-03-31 07:00:00', '2026-03-15 07:00:00', false];
        // Ein nachgetragener Termin vor der Meldung, nach dem die Funkstille weiter besteht, beendet sie nicht
        yield 'nachgetragener Termin, Funkstille dauert an' => [self::BEWORBEN_AM, ['2026-03-05'], '2026-03-20 07:00:00', '2026-03-19 07:00:00', false];
        // Gemeldet am 15.3.; am 20.3. kommt ein Termin vom 3.3. dazu. Der Beginn rückt rechnerisch auf den 17.3., hinter die
        // Meldung, aber für den Jobsuchenden hat die Funkstille nie geendet: kein zweiter Hinweis (Mängelliste zu f177cd1)
        yield 'nachgetragener Termin vor der Meldung, Beginn rückt hinter die Meldung' => [self::BEWORBEN_AM, ['2026-03-03'], '2026-03-20 07:00:00', '2026-03-15 07:00:00', false];
        // Ein nachgetragener Termin vom Tag der Meldung oder später lag nach ihr (sonst hätte er die Meldung verhindert):
        // Die Funkstille hat nach der Meldung geendet, die neue kommt wieder
        yield 'nachgetragener Termin am Tag der Meldung, neue Funkstille' => [self::BEWORBEN_AM, ['2026-03-15'], '2026-03-29 07:00:00', '2026-03-15 07:00:00', true];
        yield 'nachgetragener Termin nach der Meldung, neue Funkstille' => [self::BEWORBEN_AM, ['2026-03-18'], '2026-04-01 07:00:00', '2026-03-15 07:00:00', true];
    }

    /**
     * @param list<string> $termine
     */
    #[DataProvider('meldungen')]
    public function testZuMelden(string $beworbenAm, array $termine, string $jetzt, ?string $gemeldetAm, bool $erwartet): void
    {
        $beginn = $this->beginn($beworbenAm, $termine, $jetzt);

        self::assertSame($erwartet, Funkstille::zuMelden($beginn, null === $gemeldetAm ? null : self::berlin($gemeldetAm), 14));
    }

    public function testKeineFunkstilleIstNieZuMelden(): void
    {
        self::assertFalse(Funkstille::zuMelden(null, null, 14));
        self::assertFalse(Funkstille::zuMelden(null, self::berlin('2026-03-15 07:00:00'), 14));
    }

    public function testDieMeldungZaehltNachIhremKalendertagInEuropeBerlin(): void
    {
        // Nachfassen am 15.3., neue Funkstille ab dem 29.3.
        $beginn = $this->beginn(self::BEWORBEN_AM, ['2026-03-15'], '2026-03-29 07:00:00');

        // 15.3. 22:30 UTC ist in Berlin noch der 15.3.: Die Meldung lag nicht nach dem Nachfassen, die neue Funkstille kommt
        self::assertTrue(Funkstille::zuMelden($beginn, new \DateTimeImmutable('2026-03-15 22:30:00', new \DateTimeZone('UTC')), 14));
        // 15.3. 23:30 UTC ist in Berlin schon der 16.3.: Die Meldung galt schon dieser Funkstille
        self::assertFalse(Funkstille::zuMelden($beginn, new \DateTimeImmutable('2026-03-15 23:30:00', new \DateTimeZone('UTC')), 14));
    }

    /**
     * Gemeldet am 15.3. mit X = 14. Erhöht der Jobsuchende danach X auf 20, endet die Funkstille rechnerisch bis zum
     * 21.3., ohne Nachfassen, Termin oder Standwechsel. Sie beginnt nicht neu: kein zweiter Hinweis. Senken ebenso nicht.
     */
    public function testAndereTageNachDerMeldungLoesenKeinenNeuenHinweisAus(): void
    {
        $gemeldetAm = self::berlin('2026-03-15 07:00:00');
        $mitTagen = fn (int $tage): ?\DateTimeImmutable => (new Funkstille())->beginn(Bewerbungsstand::Beworben, self::berlin(self::BEWORBEN_AM), [], self::berlin('2026-03-21 07:00:00'), $tage);

        self::assertFalse(Funkstille::zuMelden($mitTagen(20), $gemeldetAm, 20));
        self::assertFalse(Funkstille::zuMelden($mitTagen(10), $gemeldetAm, 10));
    }

    /**
     * @param list<string> $termine Daten der Termine (Y-m-d)
     */
    private function beginn(string $beworbenAm, array $termine, string $jetzt): ?\DateTimeImmutable
    {
        return (new Funkstille())->beginn(
            Bewerbungsstand::Beworben,
            self::berlin($beworbenAm),
            array_map(static fn (string $datum): \DateTimeImmutable => new \DateTimeImmutable($datum), $termine),
            self::berlin($jetzt),
            14,
        );
    }

    private function tag(?\DateTimeImmutable $tag): string
    {
        self::assertNotNull($tag);

        return $tag->format('Y-m-d H:i:s e');
    }

    private static function berlin(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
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

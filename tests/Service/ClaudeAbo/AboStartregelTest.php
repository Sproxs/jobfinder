<?php

declare(strict_types=1);

namespace App\Tests\Service\ClaudeAbo;

use App\Service\ClaudeAbo\AboStartregel;
use PHPUnit\Framework\TestCase;

/**
 * Wann der Jobfinder die geplante Aufgabe im Claude-Abo frühestens wieder startet (Konzept § 4.12, #322): höchstens
 * einmal alle 5 Minuten; hat sie nach dem letzten Start nichts abgeholt, erst eine Stunde danach; nach 429 gilt
 * `Retry-After`.
 */
final class AboStartregelTest extends TestCase
{
    public function testOhneBisherigenStartSofort(): void
    {
        self::assertNull(AboStartregel::fruehestens(null, null, null));
        self::assertTrue(AboStartregel::faellig(self::zeit('10:00:00'), null, null, null));
    }

    public function testNachEinemStartMitAbholungHoechstensAlleFuenfMinuten(): void
    {
        $start = self::zeit('10:00:00');
        $abgeholt = self::zeit('10:01:30');

        self::assertEquals(self::zeit('10:05:00'), AboStartregel::fruehestens($start, $abgeholt, null));
        self::assertFalse(AboStartregel::faellig(self::zeit('10:04:59'), $start, $abgeholt, null));
        self::assertTrue(AboStartregel::faellig(self::zeit('10:05:00'), $start, $abgeholt, null));
    }

    public function testHatDieAufgabeSeitDemStartNichtsAbgeholtErstNachEinerStunde(): void
    {
        $start = self::zeit('10:00:00');

        // Noch nie da, oder zuletzt vor dem Start da (etwa beim stündlichen Lauf davor)
        foreach ([null, self::zeit('09:05:00')] as $zuletztDa) {
            self::assertEquals(self::zeit('11:00:00'), AboStartregel::fruehestens($start, $zuletztDa, null));
            self::assertFalse(AboStartregel::faellig(self::zeit('10:59:59'), $start, $zuletztDa, null));
            self::assertTrue(AboStartregel::faellig(self::zeit('11:00:00'), $start, $zuletztDa, null));
        }
    }

    public function testAbholungInDerselbenSekundeWieDerStartZaehlt(): void
    {
        $start = self::zeit('10:00:00');

        self::assertEquals(self::zeit('10:05:00'), AboStartregel::fruehestens($start, $start, null));
    }

    public function testPauseNach429GehtVor(): void
    {
        $start = self::zeit('10:00:00');

        // Früher als die Stunde ohne Abholung
        self::assertEquals(self::zeit('10:20:00'), AboStartregel::fruehestens($start, null, self::zeit('10:20:00')));
        // Später als die 5 Minuten nach einer Abholung
        self::assertEquals(self::zeit('10:40:00'), AboStartregel::fruehestens($start, self::zeit('10:02:00'), self::zeit('10:40:00')));
        self::assertFalse(AboStartregel::faellig(self::zeit('10:39:59'), $start, self::zeit('10:02:00'), self::zeit('10:40:00')));
        self::assertTrue(AboStartregel::faellig(self::zeit('10:40:00'), $start, self::zeit('10:02:00'), self::zeit('10:40:00')));
    }

    private static function zeit(string $uhrzeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-31 '.$uhrzeit);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use PHPUnit\Framework\TestCase;

/**
 * Tageslimit, Zustimmung und Ende einer KI-Freigabe (ADR 0008).
 */
final class KiFreigabeTest extends TestCase
{
    public function testDasWirksameTageslimitIstDasDesAdminsOderDerKleinereWertDesJobsuchenden(): void
    {
        $freigabe = self::freigabe(50);
        self::assertSame(50, $freigabe->wirksamesTageslimit());

        $freigabe->tageslimitSenken(10);
        self::assertSame(10, $freigabe->wirksamesTageslimit());

        $freigabe->tageslimitSenken(null);
        self::assertSame(50, $freigabe->wirksamesTageslimit());
    }

    public function testDerJobsuchendeKannNichtUeberDasTageslimitDesAdminsGehen(): void
    {
        $freigabe = self::freigabe(50);

        $this->expectException(\InvalidArgumentException::class);
        $freigabe->tageslimitSenken(51);
    }

    public function testSenktDerAdminUnterDenWertDesJobsuchendenGiltSeiner(): void
    {
        $freigabe = self::freigabe(50);
        $freigabe->tageslimitSenken(20);

        $freigabe->tageslimitAendern(100);
        self::assertSame(20, $freigabe->wirksamesTageslimit(), 'ein kleinerer Wert des Jobsuchenden bleibt');

        $freigabe->tageslimitAendern(5);
        self::assertSame(5, $freigabe->wirksamesTageslimit());
        self::assertNull($freigabe->getTageslimitJobsuchender());
    }

    public function testEinNegativesTageslimitGibtEsNicht(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::freigabe(-1);
    }

    public function testErstDieZustimmungMachtDieFreigabeWirksamUndEinNeuesErteilenBeginntVonVorn(): void
    {
        $freigabe = self::freigabe(50);
        self::assertFalse($freigabe->istZugestimmt());

        $freigabe->zustimmen(new \DateTimeImmutable('2026-12-10 10:00:00'));
        $freigabe->zustimmen(new \DateTimeImmutable('2026-12-11 10:00:00'));
        self::assertTrue($freigabe->istZugestimmt());
        self::assertSame('2026-12-10 10:00', $freigabe->getZugestimmtAm()?->format('Y-m-d H:i'), 'der erste Zeitpunkt bleibt');

        $freigabe->beenden(new \DateTimeImmutable('2026-12-12 10:00:00'));
        self::assertTrue($freigabe->istBeendet());
        self::assertFalse($freigabe->istZugestimmt(), 'eine beendete Freigabe wirkt nicht');

        $anderer = new Jobsuchender('andere@example.org', new \DateTimeImmutable());
        $freigabe->neuErteilen($anderer, 7, new \DateTimeImmutable('2026-12-13 10:00:00'));
        self::assertFalse($freigabe->istBeendet());
        self::assertFalse($freigabe->istZugestimmt(), 'neu zustimmen');
        self::assertSame($anderer, $freigabe->getAdmin());
        self::assertSame(7, $freigabe->wirksamesTageslimit());
    }

    public function testEinerBeendetenFreigabeKannNiemandZustimmen(): void
    {
        $freigabe = self::freigabe(50);
        $freigabe->beenden(new \DateTimeImmutable('2026-12-12 10:00:00'));

        $this->expectException(\LogicException::class);
        $freigabe->zustimmen(new \DateTimeImmutable('2026-12-12 11:00:00'));
    }

    private static function freigabe(int $tageslimit): KiFreigabe
    {
        return new KiFreigabe(
            new Jobsuchender('anna@example.org', new \DateTimeImmutable()),
            new Jobsuchender('admin@example.org', new \DateTimeImmutable()),
            $tageslimit,
            new \DateTimeImmutable('2026-12-10 09:00:00'),
        );
    }
}

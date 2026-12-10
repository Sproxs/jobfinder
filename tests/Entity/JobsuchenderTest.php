<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Jobsuchender;
use PHPUnit\Framework\TestCase;

/**
 * API-Key und Tageslimit am Jobsuchenden (ADR 0006).
 */
final class JobsuchenderTest extends TestCase
{
    private const string VERSCHLUESSELT = 'bm9uY2Vub25jZW5vbmNlbm9uY2Vub25jZUdlaGVpbXRleHQ=';

    private static function jobsuchender(): Jobsuchender
    {
        return new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
    }

    public function testEinNeuHinterlegterKeyHebtUngueltigSeitAuf(): void
    {
        $jobsuchender = self::jobsuchender();
        $jobsuchender->apiKeyHinterlegen(self::VERSCHLUESSELT, new \DateTimeImmutable('2026-12-10 10:00'));
        $jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-10 12:00'));
        self::assertEquals(new \DateTimeImmutable('2026-12-10 12:00'), $jobsuchender->getApiKeyUngueltigSeit());

        $jobsuchender->apiKeyHinterlegen('neu', new \DateTimeImmutable('2026-12-10 13:00'));

        self::assertNull($jobsuchender->getApiKeyUngueltigSeit());
        self::assertSame('neu', $jobsuchender->getApiKeyVerschluesselt());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 13:00'), $jobsuchender->getApiKeyHinterlegtAm());
    }

    public function testOhneKeyGibtEsNichtsUngueltigZuMarkieren(): void
    {
        $jobsuchender = self::jobsuchender();

        $jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-10 12:00'));

        self::assertNull($jobsuchender->getApiKeyUngueltigSeit());
    }

    public function testDerErsteZeitpunktDerUngueltigkeitBleibt(): void
    {
        $jobsuchender = self::jobsuchender();
        $jobsuchender->apiKeyHinterlegen(self::VERSCHLUESSELT, new \DateTimeImmutable('2026-12-10 10:00'));

        $jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-10 12:00'));
        $jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-10 15:00'));

        self::assertEquals(new \DateTimeImmutable('2026-12-10 12:00'), $jobsuchender->getApiKeyUngueltigSeit());
    }

    public function testLoeschenEntferntKeyUndZeitpunkte(): void
    {
        $jobsuchender = self::jobsuchender();
        $jobsuchender->apiKeyHinterlegen(self::VERSCHLUESSELT, new \DateTimeImmutable('2026-12-10 10:00'));
        $jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-10 12:00'));

        $jobsuchender->apiKeyLoeschen();

        self::assertNull($jobsuchender->getApiKeyVerschluesselt());
        self::assertNull($jobsuchender->getApiKeyHinterlegtAm());
        self::assertNull($jobsuchender->getApiKeyUngueltigSeit());
    }

    public function testImSessionSpeicherStehtKeinApiKey(): void
    {
        $jobsuchender = self::jobsuchender();
        $jobsuchender->apiKeyHinterlegen(self::VERSCHLUESSELT, new \DateTimeImmutable('2026-12-10 10:00'));

        self::assertStringNotContainsString(self::VERSCHLUESSELT, serialize($jobsuchender));
        self::assertSame(self::VERSCHLUESSELT, $jobsuchender->getApiKeyVerschluesselt(), 'das Objekt selbst bleibt unverändert');
    }

    public function testTageslimit(): void
    {
        $jobsuchender = self::jobsuchender();
        self::assertNull($jobsuchender->getTageslimit(), 'Standard LLM_TAGESLIMIT');

        $jobsuchender->setTageslimit(0);
        self::assertSame(0, $jobsuchender->getTageslimit());

        $jobsuchender->setTageslimit(null);
        self::assertNull($jobsuchender->getTageslimit());

        $this->expectException(\InvalidArgumentException::class);
        $jobsuchender->setTageslimit(-1);
    }
}

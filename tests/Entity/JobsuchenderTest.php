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

    /** Gehaltswunsch und Startdatum (#302) stehen wie der API-Key nicht im Session-Speicher, auch nicht verschlüsselt. */
    public function testImSessionSpeicherStehenKeinGehaltswunschUndKeinStartdatum(): void
    {
        $jobsuchender = self::jobsuchender();
        $jobsuchender->bewerbungsangabenAendern('gehaltswunsch-verschluesselt', 'startdatum-verschluesselt');

        $serialisiert = serialize($jobsuchender);

        self::assertStringNotContainsString('gehaltswunsch-verschluesselt', $serialisiert);
        self::assertStringNotContainsString('startdatum-verschluesselt', $serialisiert);
        self::assertSame('gehaltswunsch-verschluesselt', $jobsuchender->getGehaltswunsch(), 'das Objekt selbst bleibt unverändert');
        self::assertSame('startdatum-verschluesselt', $jobsuchender->getStartdatum());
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

    /** Funkstille-Tage (#214, Konzept § 4.11): ganze Zahl ab 1, Standard 14. */
    public function testFunkstilleTage(): void
    {
        $jobsuchender = self::jobsuchender();
        self::assertSame(14, $jobsuchender->getFunkstilleTage());

        $jobsuchender->setFunkstilleTage(1);
        self::assertSame(1, $jobsuchender->getFunkstilleTage());

        $this->expectException(\InvalidArgumentException::class);
        $jobsuchender->setFunkstilleTage(0);
    }

    /** Löschfrist (ADR 0007, E5): 7 Tage ab dem Antrag. */
    public function testLoeschfristBeginntMitDemAntragUndEndetNach7Tagen(): void
    {
        $jobsuchender = self::jobsuchender();
        self::assertFalse($jobsuchender->istInLoeschfrist());
        self::assertNull($jobsuchender->getLoeschtermin());

        $jobsuchender->loeschungBeantragen(new \DateTimeImmutable('2026-12-12 10:00'));

        self::assertTrue($jobsuchender->istInLoeschfrist());
        self::assertEquals(new \DateTimeImmutable('2026-12-19 10:00'), $jobsuchender->getLoeschtermin());

        // Ein zweiter Antrag verlängert die Frist nicht.
        $jobsuchender->loeschungBeantragen(new \DateTimeImmutable('2026-12-15 10:00'));
        self::assertEquals(new \DateTimeImmutable('2026-12-12 10:00'), $jobsuchender->getLoeschungBeantragtAm());

        $jobsuchender->loeschungAbbrechen();

        self::assertFalse($jobsuchender->istInLoeschfrist());
        self::assertNull($jobsuchender->getLoeschtermin());
    }

    public function testZuletztAktivIstTagesgenauInEuropeBerlin(): void
    {
        self::assertNull(self::jobsuchender()->getZuletztAktiv());
        $jobsuchender = self::jobsuchender();

        // 23:30 UTC am 14.12. ist in Berlin schon der 15.12.
        self::assertTrue($jobsuchender->alsAktivVermerken(new \DateTimeImmutable('2026-12-14 23:30:00', new \DateTimeZone('UTC'))));

        self::assertSame('2026-12-15', $jobsuchender->getZuletztAktiv()?->format('Y-m-d'));
    }

    public function testZuletztAktivAendertSichNurEinmalProTag(): void
    {
        $jobsuchender = self::jobsuchender();
        $berlin = new \DateTimeZone('Europe/Berlin');

        self::assertTrue($jobsuchender->alsAktivVermerken(new \DateTimeImmutable('2026-12-14 08:00', $berlin)));
        self::assertFalse($jobsuchender->alsAktivVermerken(new \DateTimeImmutable('2026-12-14 23:59', $berlin)));
        self::assertTrue($jobsuchender->alsAktivVermerken(new \DateTimeImmutable('2026-12-15 00:00', $berlin)));

        self::assertSame('2026-12-15', $jobsuchender->getZuletztAktiv()?->format('Y-m-d'));
    }

    /** Zulassung (#198): Ein bestätigtes, nicht zugelassenes Konto wartet und ruht wie in der Löschfrist. */
    public function testEinBestaetigtesKontoOhneZulassungWartetUndRuht(): void
    {
        $jobsuchender = self::jobsuchender();
        self::assertFalse($jobsuchender->istWartend(), 'Ein unbestätigtes Konto wartet noch nicht.');
        self::assertFalse($jobsuchender->ruht());

        $jobsuchender->bestaetigen(new \DateTimeImmutable('2026-12-14 10:00'));

        self::assertTrue($jobsuchender->istWartend());
        self::assertFalse($jobsuchender->istZugelassen());
        self::assertTrue($jobsuchender->ruht());
        self::assertEquals(new \DateTimeImmutable('2027-01-13 10:00'), $jobsuchender->getZulassungsfrist());

        $jobsuchender->zulassen(new \DateTimeImmutable('2026-12-15 09:00'));
        // Eine zweite Zulassung ändert den Zeitpunkt nicht.
        $jobsuchender->zulassen(new \DateTimeImmutable('2026-12-16 09:00'));

        self::assertTrue($jobsuchender->istZugelassen());
        self::assertFalse($jobsuchender->istWartend());
        self::assertFalse($jobsuchender->ruht());
        self::assertNull($jobsuchender->getZulassungsfrist());
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00'), $jobsuchender->getZugelassenAm());
    }

    public function testEinZugelassenesKontoRuhtInDerLoeschfrist(): void
    {
        $jobsuchender = self::jobsuchender();
        $jobsuchender->bestaetigen(new \DateTimeImmutable('2026-12-14 10:00'));
        $jobsuchender->zulassen(new \DateTimeImmutable('2026-12-14 10:00'));

        $jobsuchender->loeschungBeantragen(new \DateTimeImmutable('2026-12-15 10:00'));

        self::assertTrue($jobsuchender->ruht());
        self::assertFalse($jobsuchender->istWartend());
    }

    /**
     * Jeder Admin gilt als zugelassen (#198), auch ohne „zugelassen am“, etwa nach einer Ernennung über die Datenbank.
     */
    public function testEinAdminGiltAuchOhneZulassungAlsZugelassen(): void
    {
        $admin = self::jobsuchender();
        $admin->setIstAdmin(true);
        $admin->bestaetigen(new \DateTimeImmutable('2026-12-14 10:00'));

        self::assertNull($admin->getZugelassenAm());
        self::assertTrue($admin->istZugelassen());
        self::assertFalse($admin->istWartend());
        self::assertFalse($admin->ruht());
        self::assertNull($admin->getZulassungsfrist());
    }

    public function testDieErinnerungAnDieAdminsWirdJeKontoEinmalVermerkt(): void
    {
        $jobsuchender = self::jobsuchender();
        self::assertNull($jobsuchender->getZulassungErinnertAm());

        $jobsuchender->zulassungErinnert(new \DateTimeImmutable('2027-01-06 03:00'));
        $jobsuchender->zulassungErinnert(new \DateTimeImmutable('2027-01-07 03:00'));

        self::assertEquals(new \DateTimeImmutable('2027-01-06 03:00'), $jobsuchender->getZulassungErinnertAm());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Service\Tagesmail\Tagesmailende;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ende der Tagesmail bei ungenutzten Konten (Konzept § 4.8, #266): Sind seit dem späteren von „zuletzt aktiv“ und dem
 * Einschalten 60 Kalendertage (Europe/Berlin) vergangen, ist die nächste Tagesmail die letzte.
 */
final class TagesmailendeTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, string, string, bool}>
     */
    public static function faelle(): iterable
    {
        // zuletzt aktiv (Kalendertag), eingeschaltet am, jetzt, ist die Mail die letzte?
        yield 'Tag 59 nach „zuletzt aktiv“' => ['2026-10-27', '2026-10-01 10:00:00', '2026-12-25 07:00:00', false];
        yield 'Tag 60 nach „zuletzt aktiv“' => ['2026-10-26', '2026-10-01 10:00:00', '2026-12-25 07:00:00', true];
        yield 'Tag 61 nach „zuletzt aktiv“' => ['2026-10-25', '2026-10-01 10:00:00', '2026-12-25 07:00:00', true];
        yield 'Tag 59 nach dem Einschalten, zuletzt aktiv davor' => ['2026-09-01', '2026-10-27 23:30:00', '2026-12-25 07:00:00', false];
        yield 'Tag 60 nach dem Einschalten, zuletzt aktiv davor' => ['2026-09-01', '2026-10-26 23:30:00', '2026-12-25 07:00:00', true];
        yield 'Tag 61 nach dem Einschalten, zuletzt aktiv davor' => ['2026-09-01', '2026-10-25 08:00:00', '2026-12-25 07:00:00', true];
        yield 'zuletzt aktiv unbekannt, Tag 59 nach dem Einschalten' => [null, '2026-10-27 08:00:00', '2026-12-25 07:00:00', false];
        yield 'zuletzt aktiv unbekannt, Tag 60 nach dem Einschalten' => [null, '2026-10-26 08:00:00', '2026-12-25 07:00:00', true];
        yield 'heute aktiv' => ['2026-12-25', '2026-01-01 08:00:00', '2026-12-25 07:00:00', false];
        // Kalendertage in Europe/Berlin, auch über das Ende der Sommerzeit (25.10.2026) hinweg
        yield 'Einschalten kurz vor Mitternacht in Berlin, UTC noch am Vortag' => [null, '2026-10-26T23:30:00+00:00', '2026-12-25 07:00:00', false];
        yield 'Durchlauf kurz nach Mitternacht in Berlin, UTC noch am Vortag' => [null, '2026-10-27 08:00:00', '2026-12-25T23:30:00+00:00', true];
    }

    #[DataProvider('faelle')]
    public function testNachSechzigKalendertagenIstDieMailDieLetzte(?string $zuletztAktiv, string $eingeschaltetAm, string $jetzt, bool $letzte): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');

        self::assertSame($letzte, Tagesmailende::istErreicht(
            null === $zuletztAktiv ? null : new \DateTimeImmutable($zuletztAktiv, $berlin),
            new \DateTimeImmutable($eingeschaltetAm, $berlin),
            new \DateTimeImmutable($jetzt, $berlin),
        ));
    }

    public function testZuletztAktivZaehltAlsKalendertagWieDoctrineEinDateLiest(): void
    {
        // Doctrine liest ein DATE als 00:00 in der Zeitzone von PHP; die CI läuft in UTC.
        $zuletztAktiv = new \DateTimeImmutable('2026-10-27 00:00:00', new \DateTimeZone('UTC'));

        self::assertFalse(Tagesmailende::istErreicht($zuletztAktiv, new \DateTimeImmutable('2026-01-01 08:00:00'), new \DateTimeImmutable('2026-12-25 07:00:00', new \DateTimeZone('Europe/Berlin'))));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Anschreiben;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use PHPUnit\Framework\TestCase;

final class AnschreibenTest extends TestCase
{
    public function testOhneKiSchrittIstDerTextNichtVonDerKi(): void
    {
        $anschreiben = self::anschreiben();
        $anschreiben->textAendern('verschlüsselt', new \DateTimeImmutable('2026-12-29 14:00:00'));

        self::assertFalse($anschreiben->istUnveraendertSeitKiSchritt());
    }

    public function testNachDemKiSchrittIstDerTextUnveraendert(): void
    {
        $anschreiben = self::anschreiben();
        $anschreiben->entwurfUebernehmen('verschlüsselt', 'modell', 1, new \DateTimeImmutable('2026-12-29 14:00:00.123456'));

        self::assertTrue($anschreiben->istUnveraendertSeitKiSchritt());
    }

    public function testSpeichernVonHandAuchUnveraendertZaehltAlsGeaendert(): void
    {
        $anschreiben = self::anschreiben();
        $anschreiben->entwurfUebernehmen('verschlüsselt', 'modell', 1, new \DateTimeImmutable('2026-12-29 14:00:00'));
        $anschreiben->textAendern('verschlüsselt', new \DateTimeImmutable('2026-12-29 14:05:00'));

        self::assertFalse($anschreiben->istUnveraendertSeitKiSchritt());
    }

    public function testRueckgaengigZaehltAlsGeaendert(): void
    {
        $anschreiben = self::anschreiben();
        $anschreiben->entwurfUebernehmen('alt', 'modell', 1, new \DateTimeImmutable('2026-12-29 14:00:00'));
        $anschreiben->ueberarbeitungUebernehmen('neu', 'modell', 1, new \DateTimeImmutable('2026-12-29 14:01:00'));
        $anschreiben->rueckgaengig(new \DateTimeImmutable('2026-12-29 14:02:00'));

        self::assertFalse($anschreiben->istUnveraendertSeitKiSchritt());
    }

    private static function anschreiben(): Anschreiben
    {
        $am = new \DateTimeImmutable('2026-12-29 13:00:00');

        return new Anschreiben(new Sichtung(new Jobsuchender('a@example.org', $am), new Stelle('Beispiel GmbH', 'PHP-Entwickler', $am), $am), $am);
    }
}

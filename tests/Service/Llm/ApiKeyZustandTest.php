<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Service\Llm\ApiKeyZustand;
use PHPUnit\Framework\TestCase;

/**
 * Kurzer Hinweis in Trefferliste und Detailansicht statt „noch nicht bewertet“, wenn für den Jobsuchenden nicht
 * bewertet wird (ADR 0006, K5; Konzept § 4.7).
 */
final class ApiKeyZustandTest extends TestCase
{
    public function testBereitHatKeinenHinweisAnStelleDerBewertung(): void
    {
        self::assertNull(ApiKeyZustand::Bereit->bewertungAus());
    }

    public function testOhneKey(): void
    {
        self::assertSame('Bewertung aus: kein API-Key hinterlegt', ApiKeyZustand::Fehlt->bewertungAus());
    }

    public function testUngueltigerUndNichtEntschluesselbarerKeyHeissenGleich(): void
    {
        self::assertSame('Bewertung aus: API-Key ungültig', ApiKeyZustand::Ungueltig->bewertungAus());
        self::assertSame('Bewertung aus: API-Key ungültig', ApiKeyZustand::NeuEingeben->bewertungAus());
    }
}

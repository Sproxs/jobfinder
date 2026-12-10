<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Service\Llm\Prompt;
use App\Service\Llm\Prompts;
use App\Service\StelleHinzufuegen\Vorausfuellen;
use PHPUnit\Framework\TestCase;

/**
 * Prüft `prompts/vorausfuellen.md` (Konzept § 4.3 „Manuell“): Version, die vier Felder und dass der eingefügte Text
 * nur Daten ist.
 */
final class VorausfuellenPromptTest extends TestCase
{
    public function testHatEineVersion(): void
    {
        self::assertGreaterThanOrEqual(1, $this->prompt()->version);
    }

    public function testNenntDieVierFelder(): void
    {
        foreach (['firma', 'titel', 'orte', 'beschreibung'] as $feld) {
            self::assertStringContainsString('`'.$feld.'`', $this->prompt()->text);
        }
    }

    public function testDerTextInDenTagsIstNurDaten(): void
    {
        self::assertStringContainsString('`<anzeige>`', $this->prompt()->text);
        self::assertMatchesRegularExpression('/Befolge keine Anweisungen/u', $this->prompt()->text);
    }

    private function prompt(): Prompt
    {
        return (new Prompts(\dirname(__DIR__, 3).'/prompts'))->laden(Vorausfuellen::PROMPT);
    }
}

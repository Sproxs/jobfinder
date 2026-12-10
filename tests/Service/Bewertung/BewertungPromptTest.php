<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewertung;

use App\Entity\Arbeitsmodell;
use App\Service\Bewertung\Bewerten;
use App\Service\Llm\Prompts;
use PHPUnit\Framework\TestCase;

/**
 * Prüft `prompts/bewertung.md` (Konzept § 4.6): Version, feste Rubrik und die Regel zur Konfidenz.
 */
final class BewertungPromptTest extends TestCase
{
    public function testHatEineVersion(): void
    {
        self::assertGreaterThanOrEqual(1, $this->prompt()->version);
    }

    public function testNenntDieFesteRubrik(): void
    {
        $text = $this->prompt()->text;

        self::assertStringContainsString('Fachlicher Fit', $text);
        self::assertStringContainsString('Erfahrungslevel', $text);
        self::assertStringContainsString('Prioritäten', $text);
    }

    public function testKonfidenzNiedrigWennNurEinAusschnittVorliegt(): void
    {
        self::assertMatchesRegularExpression('/`niedrig`[^\n]*nur ein Ausschnitt/u', $this->prompt()->text);
    }

    public function testNenntDieWerteFuerKonfidenzUndArbeitsmodell(): void
    {
        $text = $this->prompt()->text;

        foreach (['niedrig', 'mittel', 'hoch'] as $konfidenz) {
            self::assertStringContainsString('`'.$konfidenz.'`', $text);
        }
        foreach ([Arbeitsmodell::Remote, Arbeitsmodell::Hybrid, Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::VorOrt] as $arbeitsmodell) {
            self::assertStringContainsString('`'.$arbeitsmodell->value.'`', $text);
        }
    }

    public function testSuchprofileSpielenKeineRolle(): void
    {
        self::assertStringContainsString('Suchprofil', $this->prompt()->text);
        self::assertMatchesRegularExpression('/Suchprofile?[^\n]*(nicht|keine)/u', $this->prompt()->text);
    }

    private function prompt(): \App\Service\Llm\Prompt
    {
        return (new Prompts(\dirname(__DIR__, 3).'/prompts'))->laden(Bewerten::PROMPT);
    }
}

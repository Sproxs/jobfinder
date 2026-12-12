<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewertung;

use App\Entity\Arbeitsmodell;
use App\Entity\Datengrundlage;
use App\Service\Bewertung\Bewerten;
use App\Service\Llm\Prompts;
use PHPUnit\Framework\TestCase;

/**
 * Prüft `prompts/bewertung.md` (Konzept § 4.6): Version, feste Rubrik und die Regel zur Datengrundlage.
 */
final class BewertungPromptTest extends TestCase
{
    public function testHatVersionZwei(): void
    {
        self::assertSame(2, $this->prompt()->version);
    }

    public function testNenntDieFesteRubrik(): void
    {
        $text = $this->prompt()->text;

        self::assertStringContainsString('Fachlicher Fit', $text);
        self::assertStringContainsString('Erfahrungslevel', $text);
        self::assertStringContainsString('Prioritäten', $text);
    }

    public function testHatDenAbschnittDatengrundlage(): void
    {
        $text = $this->prompt()->text;

        self::assertMatchesRegularExpression('/^## Datengrundlage$/mu', $text);
        self::assertStringNotContainsStringIgnoringCase('konfidenz', $text);
        foreach (['niedrig', 'hoch'] as $alt) {
            self::assertStringNotContainsString('`'.$alt.'`', $text);
        }
    }

    public function testDatengrundlageDuennWennNurEinAusschnittVorliegtOderDieBeschreibungFehlt(): void
    {
        self::assertMatchesRegularExpression('/`duenn`[^\n]*nur ein Ausschnitt[^\n]*Beschreibung fehlt/u', $this->prompt()->text);
    }

    public function testNenntDieWerteFuerDatengrundlageUndArbeitsmodell(): void
    {
        $text = $this->prompt()->text;

        foreach (Datengrundlage::cases() as $datengrundlage) {
            self::assertStringContainsString('`'.$datengrundlage->value.'`', $text);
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

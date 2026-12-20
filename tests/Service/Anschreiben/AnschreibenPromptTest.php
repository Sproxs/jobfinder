<?php

declare(strict_types=1);

namespace App\Tests\Service\Anschreiben;

use App\Service\Llm\Prompt;
use App\Service\Llm\Prompts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft `prompts/anschreiben.md` und `prompts/anschreiben-ueberarbeiten.md` (Konzept § 4.11):
 * Version und der Abschnitt „Klang“, der typische Muster von KI-Texten ausschließt.
 */
final class AnschreibenPromptTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function prompts(): iterable
    {
        yield 'Entwurf' => ['anschreiben', 3];
        yield 'Überarbeiten' => ['anschreiben-ueberarbeiten', 2];
    }

    #[DataProvider('prompts')]
    public function testHatDieErwarteteVersion(string $name, int $version): void
    {
        self::assertSame($version, $this->prompt($name)->version);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namen(): iterable
    {
        foreach (self::prompts() as $fall => [$name]) {
            yield $fall => [$name];
        }
    }

    #[DataProvider('namen')]
    public function testHatDenAbschnittKlangMitDenKiMustern(string $name): void
    {
        $text = $this->prompt($name)->text;

        self::assertMatchesRegularExpression('/^## Klang$/mu', $text);
        self::assertStringContainsString('Aufhänger', $text);
        self::assertStringContainsString('Satzlänge', $text);
        self::assertStringContainsString('Überleitungswörter', $text);
    }

    private function prompt(string $name): Prompt
    {
        return (new Prompts(\dirname(__DIR__, 3).'/prompts'))->laden($name);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Anschreiben;

use App\Service\Llm\Prompt;
use App\Service\Llm\Prompts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft `prompts/anschreiben.md`, `prompts/anschreiben-ueberarbeiten.md` (Konzept § 4.11) und den Mailtext der
 * automatischen Bewerbung `prompts/bewerbung-mail.md` (§ 4.12, #302):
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
        yield 'Mailtext der automatischen Bewerbung' => ['bewerbung-mail', 1];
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

    /**
     * Je Prompt und KI-Muster aus dem Ticket ein Fall: Der Punkt muss als eigene Zeile der Liste
     * im Abschnitt „Klang“ stehen, so dass der Test ohne ihn rot wird.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function kiMuster(): iterable
    {
        $muster = [
            'Aufhänger am Anfang' => '/^- Kein Aufhänger am Anfang\b/mu',
            'deutende Schlusssätze' => '/^- Absätze enden nicht mit einem Satz, der das Gesagte auf die Stelle zurückbindet oder deutet\b/mu',
            'gleichförmige Satzlängen' => '/^- Satzlänge deutlich mischen:[^\n]*nicht jeder Satz gleich gebaut/mu',
            'Überleitungsfloskeln' => '/^- Keine Überleitungswörter am Satzanfang\b/mu',
            'Bewerbungsfloskeln' => '/^- Keine Werbe- und Bewerbungsfloskeln:/mu',
            'Dreierreihen' => '/^- Keine Dreierreihen\b/mu',
            '„nicht nur … sondern auch“' => '/^- [^\n]*keine Gegenüberstellungen wie „nicht nur …, sondern auch …“/mu',
            'lange Technologie-Listen' => '/^- [^\n]*Keine Technologie-Listen mit mehr als drei Einträgen in einem Satz\./mu',
        ];

        foreach (self::namen() as $fall => [$name]) {
            foreach ($muster as $beschreibung => $regex) {
                yield $fall.': '.$beschreibung => [$name, $regex];
            }
        }
    }

    #[DataProvider('namen')]
    public function testHatDenAbschnittKlang(string $name): void
    {
        self::assertMatchesRegularExpression('/^## Klang$/mu', $this->prompt($name)->text);
    }

    #[DataProvider('kiMuster')]
    public function testKlangSchliesstDasKiMusterAus(string $name, string $regex): void
    {
        self::assertMatchesRegularExpression($regex, $this->klang($name));
    }

    #[DataProvider('namen')]
    public function testKlangGehtDemMusteranschreibenAusserBeiTonUndWendungenVor(string $name): void
    {
        $text = $this->prompt($name)->text;

        self::assertMatchesRegularExpression('/^Vorrang:[^\n]*Musteranschreiben[^\n]*Ton, Förmlichkeit und typische Wendungen[^\n]*auch bei der Satzlänge, gehen die Regeln dieses Abschnitts dem Musteranschreiben vor\./mu', $text);
        self::assertStringNotContainsString('Satzlänge, Förmlichkeit', $text, 'kein Widerspruch: die Satzlänge kommt nicht aus dem Musteranschreiben');
    }

    #[DataProvider('namen')]
    public function testKlangGiltSinngemaessAuchInAndererSprache(string $name): void
    {
        self::assertMatchesRegularExpression('/^Sprache:[^\n]*anderen Sprache, gelten die Regeln sinngemäß/mu', $this->prompt($name)->text);
    }

    public function testUeberarbeitenPrueftDenGanzenTextNurAufAnweisungUndDieAnweisungGehtVor(): void
    {
        $text = $this->prompt('anschreiben-ueberarbeiten')->text;

        self::assertStringContainsString('Den übrigen Text lässt du stehen, außer die Anweisung betrifft den ganzen Text oder verlangt, ihn zu prüfen', $text);
        self::assertStringContainsString('dann prüfst du den ganzen Text Satz für Satz', $text);
        self::assertMatchesRegularExpression('/^Vorrang: Zuerst gilt die Anweisung; sie geht dem Musteranschreiben und den Regeln dieses Abschnitts vor\./mu', $text);
    }

    public function testEntwurfWidersprichtDemAbschnittInhaltNicht(): void
    {
        $text = $this->prompt('anschreiben')->text;

        self::assertStringContainsString('Jeden der zwei bis vier Punkte aus „Inhalt“', $text);
        self::assertStringNotContainsString('„schnell einarbeiten“', $text);
    }

    /**
     * Der Abschnitt „Klang“ bis zur nächsten Überschrift.
     */
    private function klang(string $name): string
    {
        $text = $this->prompt($name)->text;
        if (1 !== preg_match('/^## Klang$(.*?)(?=^## |\z)/msu', $text, $treffer)) {
            self::fail('Abschnitt „Klang“ fehlt');
        }

        return $treffer[1];
    }

    private function prompt(string $name): Prompt
    {
        return (new Prompts(\dirname(__DIR__, 3).'/prompts'))->laden($name);
    }
}

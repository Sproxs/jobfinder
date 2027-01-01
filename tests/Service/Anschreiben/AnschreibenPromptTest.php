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
 * Version und der Abschnitt „Klang“, der typische Muster von KI-Texten ausschließt und seit #340 verlangt, dass sich der
 * Text flüssig liest.
 */
final class AnschreibenPromptTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function prompts(): iterable
    {
        // Versionen seit #340: flüssige Sätze statt abgehackter
        yield 'Entwurf' => ['anschreiben', 4];
        yield 'Überarbeiten' => ['anschreiben-ueberarbeiten', 3];
        yield 'Mailtext der automatischen Bewerbung' => ['bewerbung-mail', 4];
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
            'gestelzte Überleitungen' => '/^- [^\n]*Gestelzte Überleitungen bleiben draußen: „Hinzu kommt“, „Darüber hinaus“, „Zudem“, „Genau das“\./mu',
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

    /**
     * Je Prompt und Regel für flüssige Sätze aus #340 ein Fall, im Wortlaut des Tickets.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function fluessigeRegeln(): iterable
    {
        $regeln = [
            'Sätze hängen zusammen' => '- Sätze hängen zusammen: Was inhaltlich zusammengehört, steht in einem Satz oder knüpft erkennbar an den vorigen an, über einen Nebensatz, einen Rückbezug („dort“, „in dieser Zeit“) oder ein schlichtes Bindewort. Nicht: „Mein letztes Projekt war ein Buchungsportal für Sportkurse. Ich habe es mit Symfony entwickelt.“ Sondern: „Zuletzt habe ich mit Symfony ein Buchungsportal für Sportkurse entwickelt.“',
            'Satzlänge aus dem Inhalt' => '- Satzlänge ergibt sich aus dem Inhalt. Nicht mehrere kurze Hauptsätze hintereinander, nicht mehrere Sätze hintereinander mit „Ich“ am Anfang, aber auch keine Schachtelsätze.',
            'natürliche Wortstellung' => '- Natürliche Wortstellung: Stell einen Satz nicht um, nur damit er anders beginnt als der vorige („In Symfony kenne ich die Anpassung von …“).',
            'Absätze mit Thema' => '- Jeder Absatz hat ein Thema und mindestens zwei Sätze, ausgenommen Anrede und Gruß. Ein einzelner Fakt bekommt keinen eigenen Absatz.',
            'schlichte Übergänge' => '- Schlichte Übergänge wie „dabei“, „außerdem“, „dort“, „deshalb“ oder „zwar … aber“ sind erwünscht, wo sie einen echten Zusammenhang ausdrücken, aber nicht in jedem Satz und nicht zweimal derselbe im Text. Gestelzte Überleitungen bleiben draußen: „Hinzu kommt“, „Darüber hinaus“, „Zudem“, „Genau das“.',
        ];

        foreach (self::namen() as $fall => [$name]) {
            foreach ($regeln as $beschreibung => $zeile) {
                yield $fall.': '.$beschreibung => [$name, $zeile];
            }
        }
    }

    #[DataProvider('fluessigeRegeln')]
    public function testKlangVerlangtFluessigeSaetze(string $name, string $zeile): void
    {
        self::assertMatchesRegularExpression('/^'.preg_quote($zeile, '/').'$/mu', $this->klang($name));
    }

    #[DataProvider('namen')]
    public function testKlangBeginntMitDerEinleitungZumFluessigenText(string $name): void
    {
        $einleitung = 'Der Text soll sich flüssig lesen und klingen, als hätte der Jobsuchende ihn selbst geschrieben. '
            .'Widersprechen sich beim Schreiben ein flüssiger Satz und eine Regel zu Satzlänge oder Übergängen, geht der flüssige Satz vor. '
            .'Lies den fertigen Text vor der Antwort einmal im Ganzen, wie ihn die Firma liest: Wo ein Satz für sich allein steht, verbinde ihn mit dem davor oder danach. '
            .'Prüf ihn danach auf die Muster unten und schreib um, was darauf passt, ohne die Verbindung zwischen den Sätzen zu verlieren.';

        self::assertStringStartsWith($einleitung, ltrim($this->klang($name)));
    }

    #[DataProvider('namen')]
    public function testDieAltenRegelnFuerAbgehackteSaetzeSindWeg(string $name): void
    {
        $text = $this->prompt($name)->text;

        self::assertStringNotContainsString('Satzlänge deutlich mischen', $text);
        self::assertStringNotContainsString('Ein Gedanke darf einfach auf den nächsten folgen', $text);
        self::assertStringNotContainsString('Keine Überleitungswörter am Satzanfang', $text);
        self::assertStringNotContainsString('nicht wie ein typischer KI-Text. Prüf', $text);
        foreach (['„Dabei“', '„Damit“', '„So“'] as $verboten) {
            self::assertStringNotContainsString($verboten, $text, 'nicht mehr verboten: '.$verboten);
        }
    }

    #[DataProvider('namen')]
    public function testMusteranschreibenBestimmtAuchSatzbauUndUebergaenge(string $name): void
    {
        $text = $this->prompt($name)->text;

        self::assertMatchesRegularExpression('/^Vorrang:[^\n]*Gibt es ein Musteranschreiben, bestimmt es Ton, Förmlichkeit, typische Wendungen, Satzbau und Übergänge; eine Wendung aus der Liste unten darfst du nur nutzen, wenn das Musteranschreiben sie selbst nutzt\. In allem anderen gehen die Regeln dieses Abschnitts dem Musteranschreiben vor\.$/mu', $text);
        self::assertStringNotContainsString('auch bei der Satzlänge', $text, 'die Satzlänge kommt nicht mehr aus diesem Abschnitt allein');
        self::assertStringContainsString('dessen Ton, Förmlichkeit, typische Wendungen, Satzbau und Übergänge, wie unter „Klang“ beschrieben', $text, 'Abschnitt „Form“ passt zum Vorrang');
    }

    public function testBeimEntwurfUndDerMailStehtDasMusteranschreibenVorn(): void
    {
        foreach (['anschreiben', 'bewerbung-mail'] as $name) {
            self::assertMatchesRegularExpression('/^Vorrang: Gibt es ein Musteranschreiben, /mu', $this->prompt($name)->text, $name);
        }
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
        self::assertMatchesRegularExpression('/^Vorrang: Zuerst gilt die Anweisung; sie geht dem Musteranschreiben und den Regeln dieses Abschnitts vor\. Verlangt sie ausdrücklich etwas, das das Musteranschreiben oder dieser Abschnitt ausschließt, folgst du der Anweisung\. Danach gilt: Gibt es ein Musteranschreiben, /mu', $text);
    }

    /**
     * #340: „flüssiger“ und Ähnliches betrifft immer den ganzen Text, auch wenn sonst nur die geänderten Stellen geprüft
     * werden.
     */
    public function testUeberarbeitenWertetFluessigerAlsAnweisungFuerDenGanzenText(): void
    {
        $text = $this->prompt('anschreiben-ueberarbeiten')->text;

        self::assertStringContainsString('Verlangt die Anweisung, den Text flüssiger zu machen (etwa „flüssiger“, „klingt abgehackt“, „verbinde die Sätze“), betrifft sie immer den ganzen Text.', $this->klang('anschreiben-ueberarbeiten'));
        self::assertStringContainsString('Was du änderst oder neu schreibst, prüfst du vor der Antwort auf diese Muster', $text);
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

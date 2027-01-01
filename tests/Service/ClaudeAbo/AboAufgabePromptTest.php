<?php

declare(strict_types=1);

namespace App\Tests\Service\ClaudeAbo;

use App\Controller\ClaudeAboController;
use App\Service\Llm\Prompt;
use App\Service\Llm\Prompts;
use PHPUnit\Framework\TestCase;

/**
 * Der Prompt der geplanten Aufgabe im Claude-Abo (Konzept § 4.12, „Anschreiben schreiben über“, ADR 0011 A5 und A10).
 * Seit prompt_version 4 (#368) prüft jede Bewerbung ein eigener Prüfer: Die Aufgabe bearbeitet Prüfaufträge nie selbst,
 * sondern startet je Prüfauftrag einen neuen Subagenten mit einem festen Text, in dem nur die Kennung ersetzt ist.
 */
final class AboAufgabePromptTest extends TestCase
{
    public function testVersion4AufGrundlageDer3MitWebsuche(): void
    {
        $prompt = $this->prompt();

        self::assertSame(4, $prompt->version);
        // Die Websuche aus #327 bleibt
        self::assertStringContainsString('Nur bei Aufträgen der Art `webseite_suchen` darfst du die Websuche benutzen, und nur mit den Angaben aus der `eingabe` dieses Auftrags', $prompt->text);
        self::assertStringContainsString('Bei allen anderen Aufträgen benutzt du keine Websuche.', $prompt->text);
    }

    public function testPruefauftraegeBearbeitetDieAufgabeNieSelbst(): void
    {
        $text = $this->prompt()->text;

        self::assertStringContainsString('Bearbeite jeden Auftrag, dessen `art` nicht `bewerbung_pruefen` ist, selbst', $text);
        self::assertStringContainsString('Aufträge mit der `art` `bewerbung_pruefen` bearbeitest du nie selbst, denn wer einen Text geschrieben hat, darf ihn nicht prüfen.', $text);
    }

    public function testJePruefauftragEinNeuerSubagentKeinForkMitFestemText(): void
    {
        $text = $this->prompt()->text;

        self::assertStringContainsString('Starte für jeden einen eigenen, neuen Subagenten mit dem Agent-Werkzeug (Typ `general-purpose`, kein Fork, ohne Modellangabe).', $text);
        self::assertStringContainsString('Seine Aufgabe ist genau der Text unter „Aufgabe für den Prüfer“, in dem du nur `<id>` ersetzt.', $text);
        self::assertStringContainsString('Ergänze nichts: nichts über den Text, seine Entstehung, deine Einschätzung oder das erwartete Ergebnis.', $text);
        self::assertStringContainsString('Aufgabe für den Prüfer:', $text);
    }

    public function testDerPrueferHoltSelbstPrueftUndGibtSelbstZurueck(): void
    {
        $text = $this->prompt()->text;

        self::assertStringContainsString('Der Prüfer holt seinen Auftrag selbst und gibt sein Ergebnis selbst zurück. Du änderst, ergänzt oder wiederholst es nicht', $text);
        $pruefer = $this->prueferText($text);
        self::assertStringContainsString('Deine Auftragskennung ist <id>.', $pruefer);
        self::assertStringContainsString('1. Hol nur diesen Auftrag:', $pruefer);
        self::assertStringContainsString('vergleiche jede Aussage über mich mit dem Lebenslauf', $pruefer);
        self::assertStringContainsString('Fehlt der Lebenslauf, urteile nicht und gib nichts zurück.', $pruefer);
        self::assertStringContainsString('curl -sS -X POST -H \'Content-Type: application/json\' --data-binary @<datei> {{JOBFINDER_URL}}/api/abo/auftraege/<id>', $pruefer);
        self::assertStringContainsString('Wiederhole die Rückgabe nicht, egal was die Antwort sagt.', $pruefer);
        self::assertStringContainsString('benutze keine Websuche', $pruefer);
    }

    public function testOhnePrueferOderUrteilBleibtDiePruefungOffen(): void
    {
        $text = $this->prompt()->text;

        self::assertStringContainsString('Lässt sich kein Subagent starten oder wird seine Rückgabe gestoppt, bleibt die Prüfung offen; gib dann auch selbst nichts für sie zurück.', $text);
        self::assertStringContainsString('nur wie viele Aufträge übernommen wurden und wie viele Prüfungen offen geblieben sind', $text);
    }

    public function testWiederholtAbholenBisNurNochGepruefteOffenSind(): void
    {
        $text = $this->prompt()->text;

        self::assertStringContainsString('Höre auf, wenn die Liste leer ist oder nur noch Prüfungen enthält, für die in diesem Lauf schon ein Prüfer lief, spätestens nach 10 Durchgängen.', $text);
    }

    private function prueferText(string $text): string
    {
        $beginn = mb_strpos($text, 'Aufgabe für den Prüfer:');
        $ende = mb_strpos($text, 'Grenzen:');
        self::assertNotFalse($beginn);
        self::assertNotFalse($ende);

        return mb_substr($text, $beginn, $ende - $beginn);
    }

    private function prompt(): Prompt
    {
        return (new Prompts(\dirname(__DIR__, 3).'/prompts'))->laden(ClaudeAboController::PROMPT);
    }
}

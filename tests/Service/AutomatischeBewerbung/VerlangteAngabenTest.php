<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Service\AutomatischeBewerbung\VerlangteAngaben;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ob eine Anzeige nach Gehaltswunsch oder Startdatum fragt (Konzept § 4.12, #302): feste Regeln ohne LLM.
 */
final class VerlangteAngabenTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool, bool}> Text, fragt nach Gehalt, fragt nach Startdatum
     */
    public static function texte(): iterable
    {
        yield 'typischer Satz mit beidem' => ['Bitte senden Sie uns Ihre Bewerbung unter Angabe Ihrer Gehaltsvorstellung und Ihres frühestmöglichen Eintrittstermins.', true, true];
        yield 'Du-Form mit inkl.' => ['Schick uns deine Unterlagen inkl. Gehaltswunsch und Starttermin.', true, true];
        yield 'Gehaltserwartung allein' => ['Wir freuen uns auf Ihre Bewerbung mit Ihrer Gehaltserwartung.', true, false];
        yield 'Wunschgehalt' => ['Nenn uns dein Wunschgehalt.', true, false];
        yield 'gewünschtes Jahresgehalt' => ['Bitte nennen Sie Ihr gewünschtes Bruttojahresgehalt.', true, false];
        yield 'Vergütungsvorstellung' => ['Ihre Vergütungsvorstellung interessiert uns.', true, false];
        yield 'englisch' => ['Please include your salary expectations and your earliest possible start date.', true, true];
        yield 'notice period' => ['Let us know your notice period.', false, true];
        yield 'Kündigungsfrist mit Bitte' => ['Bitte teilen Sie uns Ihre Kündigungsfrist mit.', false, true];
        yield 'Eintrittsdatum mit sowie' => ['Lebenslauf, Zeugnisse sowie mögliches Eintrittsdatum an jobs@example.org.', false, true];
        yield 'frühester Beginn' => ['Wann ist Ihr frühester Beginn?', false, true];
        yield 'attraktives Gehalt zählt nicht' => ['Wir bieten ein attraktives Gehalt und 30 Tage Urlaub.', false, false];
        yield 'Gehalt als Angabe der Firma zählt nicht' => ['Gehalt: 55.000 bis 65.000 € im Jahr.', false, false];
        yield 'eigener Starttermin der Firma zählt nicht' => ['Starttermin: 01.03.2027', false, false];
        yield 'Verfügbarkeit von Systemen zählt nicht' => ['Du sorgst für hohe Verfügbarkeit unserer Systeme.', false, false];
        yield 'high availability zählt nicht' => ['Experience with high availability setups.', false, false];
        yield 'Bitte und Begriff in verschiedenen Absätzen zählen nicht' => ["Eintrittstermin: ab sofort\nBitte nennen Sie uns Ihre Motivation.", false, false];
        yield 'leer' => ['', false, false];
    }

    #[DataProvider('texte')]
    public function testErkenntNachfrage(string $text, bool $gehalt, bool $start): void
    {
        $angaben = VerlangteAngaben::ausText($text);

        self::assertSame($gehalt, $angaben->gehaltswunsch, 'Gehaltswunsch');
        self::assertSame($start, $angaben->startdatum, 'Startdatum');
    }

    public function testOhneTextFragtNichts(): void
    {
        $angaben = VerlangteAngaben::ausText(null);

        self::assertFalse($angaben->gehaltswunsch);
        self::assertFalse($angaben->startdatum);
    }
}

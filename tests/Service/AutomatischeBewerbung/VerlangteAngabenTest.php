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

        // Weitere Nachfragen, die erkannt werden
        yield 'Kündigungsfrist im Du' => ['Verrate uns deine Kündigungsfrist.', false, true];
        yield 'Verfügbarkeit des Bewerbers' => ['Bitte nennen Sie uns Ihre Verfügbarkeit.', false, true];
        yield 'frühestmögliche Verfügbarkeit' => ['Wir freuen uns auf Ihre Unterlagen und Ihre frühestmögliche Verfügbarkeit.', false, true];
        yield 'unter Angabe ohne Possessiv' => ['Bewerbungen bitte unter Angabe des frühestmöglichen Eintrittstermins und der Gehaltsvorstellung.', true, true];
        yield 'Aufzählung nach Doppelpunkt' => ['Bitte senden Sie uns: Lebenslauf, Zeugnisse, Gehaltsvorstellung und Eintrittstermin.', true, true];
        yield 'your availability' => ['Tell us about your availability and salary expectations.', true, true];

        // Firmeneigene Termine zum Eintritt oder Start (Mängelliste PR #312)
        yield 'zum frühestmöglichen Eintritt suchen wir' => ['Wir suchen zum frühestmöglichen Eintritt einen PHP-Entwickler (m/w/d).', false, false];
        yield 'zum nächstmöglichen Eintritt' => ['Zum nächstmöglichen Eintritt suchen wir Verstärkung für unser Team.', false, false];
        yield 'ab dem frühestmöglichen Zeitpunkt' => ['Wir suchen Sie ab dem frühestmöglichen Start als Entwickler.', false, false];
        yield 'Bitte bewerben zum frühestmöglichen Eintritt' => ['Bitte bewerben Sie sich mit Ihren Unterlagen zum frühestmöglichen Eintritt.', false, false];
        yield 'Startdatum flexibel' => ['Wir bieten eine Vergütung inkl. Urlaubsgeld, Startdatum flexibel.', false, false];
        yield 'Startdatum nach Vereinbarung' => ['Startdatum: nach Vereinbarung', false, false];
        yield 'Eintrittstermin ab sofort im Satz' => ['Eintrittstermin ist ab sofort oder nach Vereinbarung, inkl. Einarbeitung.', false, false];
        yield 'Dein Starttermin als Angabe der Firma' => ['Dein Starttermin: 01.04.2027', false, false];
        yield 'Ihr Eintrittstermin ab' => ['Ihr Eintrittstermin ab 1. März 2027, unbefristet.', false, false];
        yield 'Starttermin frei wählbar' => ['Deine Vorteile: Starttermin frei wählbar, inklusive Jobticket.', false, false];
        yield 'Kündigungsfrist berücksichtigen' => ['Gerne berücksichtigen wir Ihre Kündigungsfrist.', false, false];
        yield 'Kündigungsfrist abwarten' => ['Wir warten auch gerne deine Kündigungsfrist ab.', false, false];
        yield 'nach Kündigungsfrist richten' => ['Wir richten uns nach Ihrer Kündigungsfrist sowie Ihren Wünschen.', false, false];
        yield 'notice period respektiert' => ['We respect your notice period.', false, false];
        yield 'earliest start date der Firma' => ['Earliest start date: March 2027', false, false];
        yield 'Eintrittstermin richtet sich nach Verfügbarkeit' => ['Der Eintrittstermin richtet sich nach Ihrer Verfügbarkeit.', false, false];
        yield 'Startdatum stimmen wir ab' => ['Ihr Startdatum stimmen wir gemeinsam mit Ihnen ab.', false, false];
        yield 'Eintrittstermin vereinbaren wir' => ['Deinen Eintrittstermin vereinbaren wir individuell.', false, false];
        yield 'Starttermin nach Absprache' => ['Bewerbung jederzeit möglich, Starttermin nach Absprache.', false, false];
        yield 'notice period abwarten' => ['We are happy to wait for your notice period.', false, false];
        yield 'Gehalt nach Ihrer Gehaltsvorstellung' => ['Unser Angebot: Gehalt nach Ihrer Gehaltsvorstellung.', false, false];
        yield 'Start zum nächstmöglichen Zeitpunkt' => ['Start: zum nächstmöglichen Zeitpunkt, Vollzeit sowie Teilzeit möglich.', false, false];

        // Verfügbarkeit im technischen Sinn
        yield 'Stabilität und Verfügbarkeit mit sowie' => ['Du sorgst für Stabilität und Verfügbarkeit unserer Systeme sowie für deren Weiterentwicklung.', false, false];
        yield 'Verfügbarkeit mit inkl.' => ['Betrieb der Plattform inkl. Monitoring und Verfügbarkeit der Dienste.', false, false];
        yield 'Verfügbarkeit mit Angabe' => ['Angabe von Kennzahlen zur Verfügbarkeit und Performance.', false, false];
        yield 'Ihre Verfügbarkeit für Rufbereitschaft' => ['Wir erwarten Ihre Verfügbarkeit für gelegentliche Rufbereitschaft.', false, false];
        yield 'your availability für Bereitschaft' => ['Please confirm your availability for on-call duty.', false, false];
        yield 'availability der Systeme' => ['You ensure availability of our services, including monitoring.', false, false];

        // „Gehalt“ in Benefits und Floskeln der Firma
        yield 'Gehalt in Benefits mit sowie' => ['Wir bieten ein attraktives Gehalt sowie 30 Tage Urlaub, inkl. Weihnachtsgeld.', false, false];
        yield 'Gehalt nach Vereinbarung mit Angabe' => ['Gehalt nach Vereinbarung, Angabe im Gespräch.', false, false];
        yield 'Gehaltsvorstellungen erfüllen' => ['Wir bieten ein Gehalt, das deinen Gehaltsvorstellungen entspricht.', false, false];
        yield 'Gehaltswünsche erfüllen wir' => ['Ihre Gehaltswünsche erfüllen wir gern.', false, false];
        yield 'transparente Gehaltsangabe' => ['Transparente Gehaltsangabe: 60.000 bis 70.000 €.', false, false];
        yield 'Gehaltserwartung übertreffen' => ['Wir zahlen über Ihrer Gehaltserwartung.', false, false];
        yield 'salary expectations meet' => ['We meet your salary expectations with a competitive package.', false, false];
        yield 'Gehaltsband' => ['Gehaltsband: 55.000 € bis 65.000 €, inklusive Bonus.', false, false];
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

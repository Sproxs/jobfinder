<?php

declare(strict_types=1);

namespace App\Tests\Service\Arbeitnow;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use App\Service\Arbeitnow\ArbeitnowAuswahl;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use PHPUnit\Framework\TestCase;

/**
 * Welche Arbeitnow-Anzeigen übernommen werden (Konzept § 4.3 „Welche Anzeigen“): die, die ein Keyword eines aktiven
 * Suchprofils treffen, nach der Keyword-Regel aus § 4.5.
 */
final class ArbeitnowAuswahlTest extends TestCase
{
    public function testKeywordImTitelPasst(): void
    {
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen([self::suchprofil(['Symfony'])]);

        self::assertTrue($auswahl->passt(self::anzeige('Senior Symfony Developer')));
        self::assertFalse($auswahl->passt(self::anzeige('Java Developer')));
    }

    public function testKeywordInDerBeschreibungPasstAuchMittenImWortUndOhneGrossKlein(): void
    {
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen([self::suchprofil(['php'])]);

        self::assertTrue($auswahl->passt(self::anzeige('Backend Developer', 'Erfahrung mit PHPUnit')));
    }

    public function testMehrwortKeywordNurAlsPhrase(): void
    {
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen([self::suchprofil(['Product Owner'])]);

        self::assertTrue($auswahl->passt(self::anzeige('Product  Owner (m/w/d)')));
        self::assertFalse($auswahl->passt(self::anzeige('Owner of Product Design')));
    }

    public function testEinKeywordIrgendeinesSuchprofilsGenuegt(): void
    {
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen([self::suchprofil(['Rust']), self::suchprofil(['Go', 'Kotlin'])]);

        self::assertTrue($auswahl->passt(self::anzeige('Kotlin Engineer')));
    }

    /**
     * Ausschluss-Keywords und die übrigen Kriterien wirken erst beim Sichten (Konzept § 4.3).
     */
    public function testAusschlussKeywordsWirkenNichtBeimUebernehmen(): void
    {
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen([self::suchprofil(['PHP'], ausschluss: ['Senior'])]);

        self::assertTrue($auswahl->passt(self::anzeige('Senior PHP Developer')));
    }

    public function testInaktiveSuchprofileZaehlenNicht(): void
    {
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen([self::suchprofil(['PHP'], aktiv: false)]);

        self::assertFalse($auswahl->passt(self::anzeige('PHP Developer')));
    }

    public function testOhneSuchprofilePasstNichts(): void
    {
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen([]);

        self::assertFalse($auswahl->passt(self::anzeige('PHP Developer')));
        self::assertTrue($auswahl->istLeer());
    }

    /**
     * @param list<string> $keywords
     * @param list<string> $ausschluss
     */
    private static function suchprofil(array $keywords, array $ausschluss = [], bool $aktiv = true): Suchprofil
    {
        $am = new \DateTimeImmutable('2026-12-19 10:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->keywords = $keywords;
        $angaben->ausschlussKeywords = $ausschluss;
        $angaben->umkreisKm = 30;
        $angaben->aktiv = $aktiv;
        $suchprofil = new Suchprofil(new Jobsuchender('anna@example.org', $am), $am);
        $suchprofil->aendern($angaben, $am);

        return $suchprofil;
    }

    private static function anzeige(string $titel, ?string $beschreibung = null): NormalisierteAnzeige
    {
        return new NormalisierteAnzeige('arbeitnow', 'slug', 'Beispiel GmbH', $titel, beschreibung: $beschreibung);
    }
}

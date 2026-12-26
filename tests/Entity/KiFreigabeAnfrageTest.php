<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeAnfrage;
use PHPUnit\Framework\TestCase;

/**
 * Anfrage einer KI-Freigabe durch den Jobsuchenden (#197, ADR 0008): offen, abgelehnt und frühestens 30 Tage nach
 * der Ablehnung erneut.
 */
final class KiFreigabeAnfrageTest extends TestCase
{
    public function testEineNeueAnfrageIstOffen(): void
    {
        $anfrage = self::anfrage('2026-12-01 10:00:00');

        self::assertTrue($anfrage->istOffen());
        self::assertFalse($anfrage->istAbgelehnt());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00:00'), $anfrage->getAngefragtAm());
        self::assertNull($anfrage->getAbgelehntAm());
        self::assertNull($anfrage->erneutMoeglichAb());
    }

    public function testNachDerAblehnungGehtEsFruehestens30TageSpaeterWieder(): void
    {
        $anfrage = self::anfrage('2026-12-01 10:00:00');
        $anfrage->ablehnen(new \DateTimeImmutable('2026-12-02 09:30:00'));

        self::assertFalse($anfrage->istOffen());
        self::assertTrue($anfrage->istAbgelehnt());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 09:30:00'), $anfrage->getAbgelehntAm());
        self::assertEquals(new \DateTimeImmutable('2027-01-01 09:30:00'), $anfrage->erneutMoeglichAb());
        self::assertFalse($anfrage->kannErneutAnfragen(new \DateTimeImmutable('2027-01-01 09:29:59')));
        self::assertTrue($anfrage->kannErneutAnfragen(new \DateTimeImmutable('2027-01-01 09:30:00')));
    }

    public function testEineErneuteAnfrageIstWiederOffen(): void
    {
        $anfrage = self::anfrage('2026-12-01 10:00:00');
        $anfrage->ablehnen(new \DateTimeImmutable('2026-12-02 09:30:00'));

        $anfrage->erneutAnfragen(new \DateTimeImmutable('2027-01-05 08:00:00'));

        self::assertTrue($anfrage->istOffen());
        self::assertEquals(new \DateTimeImmutable('2027-01-05 08:00:00'), $anfrage->getAngefragtAm());
        self::assertNull($anfrage->getAbgelehntAm());
    }

    public function testVorAblaufDerSperreGibtEsKeineErneuteAnfrage(): void
    {
        $anfrage = self::anfrage('2026-12-01 10:00:00');
        $anfrage->ablehnen(new \DateTimeImmutable('2026-12-02 09:30:00'));

        $this->expectException(\LogicException::class);
        $anfrage->erneutAnfragen(new \DateTimeImmutable('2026-12-31 23:00:00'));
    }

    public function testEineOffeneAnfrageLaesstSichNichtErneutStellenUndEineAbgelehnteNichtNochmalAblehnen(): void
    {
        $offen = self::anfrage('2026-12-01 10:00:00');
        self::assertFalse($offen->kannErneutAnfragen(new \DateTimeImmutable('2027-06-01')));

        $offen->ablehnen(new \DateTimeImmutable('2026-12-02 09:30:00'));
        $this->expectException(\LogicException::class);
        $offen->ablehnen(new \DateTimeImmutable('2026-12-03 09:30:00'));
    }

    public function testEineNeueAnfrageNenntAnschreibenEineAusDerVersionDavorNicht(): void
    {
        $anfrage = self::anfrage('2026-12-01 10:00:00');
        self::assertTrue($anfrage->nenntAnschreiben());

        // Wie eine Zeile der Version davor (#288): Ihr Hinweis nannte Anschreiben nicht
        (new \ReflectionProperty(KiFreigabeAnfrage::class, 'anschreibenImHinweis'))->setValue($anfrage, false);
        self::assertFalse($anfrage->nenntAnschreiben());
        $anfrage->ablehnen(new \DateTimeImmutable('2026-12-02 10:00:00'));
        $anfrage->erneutAnfragen(new \DateTimeImmutable('2027-01-05 10:00:00'));
        self::assertTrue($anfrage->nenntAnschreiben(), 'die erneute Anfrage zeigt den Hinweis von heute');
    }

    private static function anfrage(string $am): KiFreigabeAnfrage
    {
        return new KiFreigabeAnfrage(new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-11-01')), new \DateTimeImmutable($am));
    }
}

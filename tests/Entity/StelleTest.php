<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;
use App\Service\Zuordnung\Normalisierung;
use PHPUnit\Framework\TestCase;

final class StelleTest extends TestCase
{
    private const string GESEHEN = '2026-11-25 08:00:00';

    public function testNeueStelleHatNormalisierteWerteUndFingerprint(): void
    {
        $stelle = new Stelle('Muster GmbH & Co. KG', 'Softwareentwickler*in (m/w/d)', new \DateTimeImmutable(self::GESEHEN));

        self::assertSame('Muster GmbH & Co. KG', $stelle->getFirma());
        self::assertSame('Softwareentwickler*in (m/w/d)', $stelle->getTitel());
        self::assertSame('muster', $stelle->getFirmaNormalisiert());
        self::assertSame('softwareentwickler', $stelle->getTitelNormalisiert());
        self::assertSame((new Normalisierung())->fingerprint('Muster', 'Softwareentwickler'), $stelle->getFingerprint());
    }

    public function testNeueStelleIstAusgeschriebenUndOhneAngaben(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));

        self::assertNull($stelle->getId());
        self::assertEquals(new \DateTimeImmutable(self::GESEHEN), $stelle->getErstmalsGesehen());
        self::assertEquals(new \DateTimeImmutable(self::GESEHEN), $stelle->getZuletztGesehen());
        self::assertNull($stelle->getNichtMehrAusgeschriebenSeit());
        self::assertSame(Arbeitsmodell::Unbekannt, $stelle->getArbeitsmodell());
        self::assertNull($stelle->getGehaltMin());
        self::assertNull($stelle->getGehaltMax());
        self::assertFalse($stelle->istGehaltHochgerechnet());
        self::assertNull($stelle->istVermittlerstelle());
        self::assertNull($stelle->getBranche());
        self::assertNull($stelle->getBeschreibung());
        self::assertSame([], $stelle->getOrte());
        self::assertSame([], $stelle->getAnzeigen());
    }

    public function testFirmaUndTitelAendernBerechnetFingerprintNeu(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler (m/w/d)', new \DateTimeImmutable(self::GESEHEN));
        $vorher = $stelle->getFingerprint();

        $stelle->firmaUndTitelSetzen('Beispiel AG', 'Entwickler:in');

        self::assertSame('beispiel', $stelle->getFirmaNormalisiert());
        self::assertSame('entwickler', $stelle->getTitelNormalisiert());
        self::assertNotSame($vorher, $stelle->getFingerprint());
        self::assertSame((new Normalisierung())->fingerprint('Beispiel', 'Entwickler'), $stelle->getFingerprint());
    }

    public function testDerOrtFliesstNichtInDenFingerprintEin(): void
    {
        $muenchen = new Stelle('Muster GmbH', 'Entwickler (m/w/d)', new \DateTimeImmutable(self::GESEHEN));
        $muenchen->ortHinzufuegen('München', '80331', 48.137, 11.575);

        $berlin = new Stelle('Muster GmbH', 'Entwickler (m/w/d)', new \DateTimeImmutable(self::GESEHEN));
        $berlin->ortHinzufuegen('Berlin', '10115', 52.532, 13.384);
        $berlin->ortHinzufuegen('Hamburg', null, null, null);

        $ohneOrt = new Stelle('Muster GmbH', 'Entwickler (m/w/d)', new \DateTimeImmutable(self::GESEHEN));

        self::assertSame($muenchen->getFingerprint(), $berlin->getFingerprint());
        self::assertSame($muenchen->getFingerprint(), $ohneOrt->getFingerprint());
    }

    public function testOrteGehoerenZurStelle(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));

        $ort = $stelle->ortHinzufuegen('München', '80331', 48.137, 11.575);
        $ohneKoordinaten = $stelle->ortHinzufuegen('irgendwo in Bayern', null, null, null);

        self::assertSame([$ort, $ohneKoordinaten], $stelle->getOrte());
        self::assertSame($stelle, $ort->getStelle());
        self::assertTrue($ort->hatKoordinaten());
        self::assertFalse($ohneKoordinaten->hatKoordinaten());
    }

    public function testAnzeigeGehoertZurStelle(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));

        $anzeige = new Anzeige($stelle, 'ba', '10001-1004048536-S', new \DateTimeImmutable(self::GESEHEN));

        self::assertSame($stelle, $anzeige->getStelle());
        self::assertSame([$anzeige], $stelle->getAnzeigen());
        self::assertEquals(new \DateTimeImmutable(self::GESEHEN), $anzeige->getZuletztGesehen());
        self::assertFalse($anzeige->istGetrennt());
    }

    public function testFestgehaltUndSpanne(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));

        $stelle->setGehalt(48000, 60000);
        self::assertSame([48000, 60000, false], [$stelle->getGehaltMin(), $stelle->getGehaltMax(), $stelle->istGehaltHochgerechnet()]);

        $stelle->setGehalt(37440, 37440, hochgerechnet: true);
        self::assertSame([37440, 37440, true], [$stelle->getGehaltMin(), $stelle->getGehaltMax(), $stelle->istGehaltHochgerechnet()]);

        $stelle->setGehalt(null, null, hochgerechnet: true);
        self::assertSame([null, null, false], [$stelle->getGehaltMin(), $stelle->getGehaltMax(), $stelle->istGehaltHochgerechnet()]);
    }

    public function testGehaltMinimumUeberMaximumWirdAbgelehnt(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));

        $this->expectException(\InvalidArgumentException::class);
        $stelle->setGehalt(60000, 48000);
    }
}

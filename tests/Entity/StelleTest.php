<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Service\Zuordnung\Normalisierung;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testEineManuelleAnzeigeBrauchtDenJobsuchendenDerSieHinzugefuegtHat(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));

        $this->expectException(\InvalidArgumentException::class);
        new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'm-1', new \DateTimeImmutable(self::GESEHEN));
    }

    public function testNurEineManuelleAnzeigeHatEinenJobsuchendenDerSieHinzugefuegtHat(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));

        $this->expectException(\InvalidArgumentException::class);
        new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN), new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN)));
    }

    public function testManuelleAnzeigenUndIhreOrteGeltenNichtFuerAlle(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $ba = new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN));
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'm-1', new \DateTimeImmutable(self::GESEHEN), $anna);
        $manuell->eigeneAngabenSetzen('Muster', 'Entwickler (m/w/d)', 'Text von Anna');
        $penzberg = $stelle->ortHinzufuegen('Penzberg', '82377', 47.75, 11.37);
        $muenchen = $stelle->ortHinzufuegen('München', null, 48.13, 11.57, $manuell);

        self::assertSame([$ba], $stelle->getAnzeigen());
        self::assertSame([$penzberg], $stelle->getOrte());
        self::assertTrue($stelle->hatAktiveAnzeige());
        self::assertTrue($manuell->darfSehen($anna));
        self::assertFalse($manuell->darfSehen($ben));
        self::assertTrue($ba->darfSehen($ben));

        $fuerAnna = $stelle->fuer($anna);
        self::assertSame([$ba, $manuell], $fuerAnna->getAnzeigen());
        self::assertSame([$penzberg, $muenchen], $fuerAnna->getOrte());
        self::assertSame(['Muster GmbH', 'Entwickler', 'Text von Anna'], [$fuerAnna->getFirma(), $fuerAnna->getTitel(), $fuerAnna->getBeschreibung()]);

        foreach ([$stelle->fuer($ben), $stelle->fuerAlle()] as $ansicht) {
            self::assertSame([$ba], $ansicht->getAnzeigen());
            self::assertSame([$penzberg], $ansicht->getOrte());
            self::assertSame(['Muster GmbH', 'Entwickler', null], [$ansicht->getFirma(), $ansicht->getTitel(), $ansicht->getBeschreibung()]);
        }
    }

    public function testEineManuelleAnzeigeHaeltDieStelleNurFuerIhrenJobsuchendenAusgeschrieben(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $ba = new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN));
        new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'm-1', new \DateTimeImmutable(self::GESEHEN), $anna);

        $ba->alsVerschwundenMarkieren(new \DateTimeImmutable(self::GESEHEN));
        self::assertFalse($stelle->hatAktiveAnzeige(), 'die manuelle Anzeige zählt nicht');
        $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::GESEHEN));

        self::assertTrue($stelle->fuer($anna)->istAusgeschrieben());
        self::assertFalse($stelle->fuer($ben)->istAusgeschrieben());
        self::assertFalse($stelle->fuerAlle()->istAusgeschrieben());
    }

    public function testVorDerErstenAnzeigeEinerAnderenQuelleGeltenFuerDenJobsuchendenDieAngabenSeinerManuellenAnzeige(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'm-1', new \DateTimeImmutable(self::GESEHEN), $anna);
        $manuell->eigeneAngabenSetzen('Muster', 'Entwickler', null);
        $zweite = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'm-2', new \DateTimeImmutable(self::GESEHEN), $anna);
        $zweite->eigeneAngabenSetzen('Muster AG', 'Entwickler (m/w/d)', 'Text der zweiten');
        // Die BA liefert die Stelle später: Firma und Titel für alle kommen von ihr
        $stelle->firmaUndTitelSetzen('Muster GmbH', 'Entwickler (m/w/d)');
        new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN));
        $stelle->setBeschreibung('Text der BA');

        $fuerAnna = $stelle->fuer($anna);

        self::assertSame(['Muster', 'Entwickler'], [$fuerAnna->getFirma(), $fuerAnna->getTitel()], 'ihre erste Anzeige');
        self::assertSame('Text der zweiten', $fuerAnna->getBeschreibung(), 'die erste Anzeige mit Beschreibung');
        self::assertSame('Text der BA', $stelle->fuerAlle()->getBeschreibung());
    }

    public function testDieBekannteBeschreibungBleibtFuerDenJobsuchendenAuchWennDieStelleSpaeterEineBekommt(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN));
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'm-1', new \DateTimeImmutable('2026-11-26 08:00:00'), $anna);
        $manuell->eigeneAngabenSetzen('Muster', 'Entwickler', 'Text von Anna');
        self::assertSame('Text von Anna', $stelle->fuer($anna)->getBeschreibung());

        // Eine weitere BA-Anzeige bringt der Stelle später eine Beschreibung.
        new Anzeige($stelle, 'ba', '10001-2', new \DateTimeImmutable('2026-11-27 08:00:00'));
        $stelle->setBeschreibung('Text der BA', new \DateTimeImmutable('2026-11-27 08:00:00'));

        self::assertSame('Text von Anna', $stelle->fuer($anna)->getBeschreibung(), 'ihre bekannte bleibt');
        self::assertSame('Text der BA', $stelle->fuer($ben)->getBeschreibung());
        self::assertSame('Text der BA', $stelle->fuerAlle()->getBeschreibung());
    }

    public function testHatteDieStelleIhreBeschreibungSchonGiltSieAuchFuerDenJobsuchendenMitSpaetererManuellerAnzeige(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN));
        $stelle->setBeschreibung('Text der BA', new \DateTimeImmutable(self::GESEHEN));
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'm-1', new \DateTimeImmutable('2026-11-26 08:00:00'), $anna);
        $manuell->eigeneAngabenSetzen('Muster', 'Entwickler', 'Text von Anna');

        self::assertSame('Text der BA', $stelle->fuer($anna)->getBeschreibung());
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

    public function testDasArbeitsmodellEinerAnzeigeAusEinerMailGiltNurFuerIhrenEmpfaenger(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $mail = new Anzeige($stelle, Anzeige::QUELLE_LINKEDIN, '1:4000000001', new \DateTimeImmutable(self::GESEHEN), $anna);
        $mail->arbeitsmodellSetzen(Arbeitsmodell::Remote);

        self::assertSame(Arbeitsmodell::Remote, $mail->getArbeitsmodell());
        self::assertSame(Arbeitsmodell::Remote, $stelle->fuer($anna)->getArbeitsmodell());
        self::assertSame(Arbeitsmodell::Unbekannt, $stelle->fuer($ben)->getArbeitsmodell());
        self::assertSame(Arbeitsmodell::Unbekannt, $stelle->fuerAlle()->getArbeitsmodell());
        self::assertSame(Arbeitsmodell::Unbekannt, $stelle->getArbeitsmodell(), 'an der Stelle ändert sich nichts');
    }

    public function testNurEinePrivateAnzeigeTraegtEinArbeitsmodell(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $ba = new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN));

        self::assertNull($ba->getArbeitsmodell());
        $this->expectException(\LogicException::class);
        $ba->arbeitsmodellSetzen(Arbeitsmodell::Remote);
    }

    /**
     * @return iterable<string, array{Arbeitsmodell, Arbeitsmodell, Arbeitsmodell}>
     */
    public static function vorrangDerMail(): iterable
    {
        // Arbeitsmodell der Stelle (aus öffentlichen Anzeigen), aus der Mail, für den Empfänger
        yield 'unbekannt, Mail remote' => [Arbeitsmodell::Unbekannt, Arbeitsmodell::Remote, Arbeitsmodell::Remote];
        yield 'unbekannt, Mail Homeoffice möglich' => [Arbeitsmodell::Unbekannt, Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::HomeofficeMoeglich];
        yield 'Homeoffice möglich, Mail remote' => [Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::Remote, Arbeitsmodell::Remote];
        yield 'Homeoffice möglich, Mail hybrid' => [Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::Hybrid, Arbeitsmodell::Hybrid];
        yield 'Homeoffice möglich, Mail vor Ort' => [Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::VorOrt, Arbeitsmodell::VorOrt];
        yield 'remote, Mail hybrid' => [Arbeitsmodell::Remote, Arbeitsmodell::Hybrid, Arbeitsmodell::Remote];
        yield 'hybrid, Mail remote' => [Arbeitsmodell::Hybrid, Arbeitsmodell::Remote, Arbeitsmodell::Hybrid];
        yield 'vor Ort, Mail remote' => [Arbeitsmodell::VorOrt, Arbeitsmodell::Remote, Arbeitsmodell::VorOrt];
        yield 'remote, Mail Homeoffice möglich' => [Arbeitsmodell::Remote, Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::Remote];
    }

    #[DataProvider('vorrangDerMail')]
    public function testDieGenauereAngabeAusDerMailErsetztNurUnbekanntUndHomeofficeMoeglich(Arbeitsmodell $stelleModell, Arbeitsmodell $ausMail, Arbeitsmodell $erwartet): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        new Anzeige($stelle, 'ba', '10001-1', new \DateTimeImmutable(self::GESEHEN));
        $stelle->setArbeitsmodell($stelleModell);
        $mail = new Anzeige($stelle, Anzeige::QUELLE_STEPSTONE, '1:abc', new \DateTimeImmutable(self::GESEHEN), $anna);
        $mail->arbeitsmodellSetzen($ausMail);

        self::assertSame($erwartet, $stelle->fuer($anna)->getArbeitsmodell());
        self::assertSame($stelleModell, $stelle->fuer($ben)->getArbeitsmodell(), 'für andere ändert sich nichts');
    }

    public function testNennenZweiMailsVerschiedeneArbeitsmodelleGiltDieGenauereSonstDieZuletztGesehene(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable(self::GESEHEN));
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $linkedin = new Anzeige($stelle, Anzeige::QUELLE_LINKEDIN, '1:4000000001', new \DateTimeImmutable('2026-11-25 08:00:00'), $anna);
        $linkedin->arbeitsmodellSetzen(Arbeitsmodell::Hybrid);
        $stepstone = new Anzeige($stelle, Anzeige::QUELLE_STEPSTONE, '1:abc', new \DateTimeImmutable('2026-11-26 08:00:00'), $anna);
        $stepstone->arbeitsmodellSetzen(Arbeitsmodell::HomeofficeMoeglich);

        self::assertSame(Arbeitsmodell::Hybrid, $stelle->fuer($anna)->getArbeitsmodell(), 'hybrid ist genauer als Homeoffice möglich');

        $zweite = new Anzeige($stelle, Anzeige::QUELLE_LINKEDIN, '1:4000000002', new \DateTimeImmutable('2026-11-27 08:00:00'), $anna);
        $zweite->arbeitsmodellSetzen(Arbeitsmodell::Remote);

        self::assertSame(Arbeitsmodell::Remote, $stelle->fuer($anna)->getArbeitsmodell(), 'die zuletzt gesehene');
    }
}

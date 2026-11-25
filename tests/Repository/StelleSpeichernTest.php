<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;
use App\Repository\StelleRepository;
use App\Service\Zuordnung\Normalisierung;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class StelleSpeichernTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private const string GESEHEN = '2026-11-25 08:00:00';

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testStelleMitOrtenUndAnzeigeWirdGespeichertUndGeladen(): void
    {
        $em = $this->em();
        $stelle = new Stelle('AVENDIS GmbH', 'Senior PHP Fullstack Developer (w/m/d)', new \DateTimeImmutable(self::GESEHEN));
        $stelle->setBeschreibung('Wir suchen …');
        $stelle->setArbeitsmodell(Arbeitsmodell::HomeofficeMoeglich);
        $stelle->setGehalt(48000, 60000);
        $stelle->setIstVermittlerstelle(false);
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);
        $stelle->ortHinzufuegen('Penzberg', null, null, null);
        $anzeige = new Anzeige($stelle, 'ba', '10001-1004048536-S', new \DateTimeImmutable(self::GESEHEN));
        $anzeige->setUrl('https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1004048536-S');
        $anzeige->setRohdaten(['refnr' => '10001-1004048536-S', 'titel' => 'Senior PHP Fullstack Developer (w/m/d)']);
        $anzeige->setVeroeffentlichtAm(new \DateTimeImmutable('2026-11-20 00:00:00'));
        $em->persist($stelle);
        $em->persist($anzeige);
        $em->flush();
        $id = $stelle->getId();
        $em->clear();

        $geladen = self::getContainer()->get(StelleRepository::class)->find($id);

        self::assertInstanceOf(Stelle::class, $geladen);
        self::assertSame('AVENDIS GmbH', $geladen->getFirma());
        self::assertSame('avendis', $geladen->getFirmaNormalisiert());
        self::assertSame('senior php fullstack developer', $geladen->getTitelNormalisiert());
        self::assertSame((new Normalisierung())->fingerprint('Avendis', 'Senior PHP Fullstack Developer'), $geladen->getFingerprint());
        self::assertSame('Wir suchen …', $geladen->getBeschreibung());
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $geladen->getArbeitsmodell());
        self::assertSame([48000, 60000, false], [$geladen->getGehaltMin(), $geladen->getGehaltMax(), $geladen->istGehaltHochgerechnet()]);
        self::assertFalse($geladen->istVermittlerstelle());
        self::assertEquals(new \DateTimeImmutable(self::GESEHEN), $geladen->getErstmalsGesehen());

        $orte = $geladen->getOrte();
        self::assertCount(2, $orte);
        self::assertSame(['München', '81673', 48.132639, 11.615427], [$orte[0]->getLabel(), $orte[0]->getPlz(), $orte[0]->getLat(), $orte[0]->getLon()]);
        self::assertFalse($orte[1]->hatKoordinaten());

        $anzeigen = $geladen->getAnzeigen();
        self::assertCount(1, $anzeigen);
        self::assertSame('ba', $anzeigen[0]->getQuelle());
        self::assertSame('10001-1004048536-S', $anzeigen[0]->getExterneId());
        self::assertSame('https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1004048536-S', $anzeigen[0]->getUrl());
        self::assertSame(['refnr' => '10001-1004048536-S', 'titel' => 'Senior PHP Fullstack Developer (w/m/d)'], $anzeigen[0]->getRohdaten());
        self::assertEquals(new \DateTimeImmutable('2026-11-20 00:00:00'), $anzeigen[0]->getVeroeffentlichtAm());
        self::assertFalse($anzeigen[0]->istGetrennt());
    }

    public function testNormalisierteWerteUndFingerprintStehenBeimSpeichernInDerDatenbank(): void
    {
        $em = $this->em();
        $stelle = new Stelle('Muster  GmbH & Co. KG', 'Entwickler*in (m/w/d)', new \DateTimeImmutable(self::GESEHEN));
        $em->persist($stelle);
        $em->flush();

        $stelle->firmaUndTitelSetzen('Beispiel AG', 'Entwickler:in Backend');
        $em->flush();

        $zeile = $em->getConnection()->fetchAssociative(
            'SELECT firma_normalisiert, titel_normalisiert, fingerprint FROM stelle WHERE id = ?',
            [$stelle->getId()],
        );

        self::assertSame([
            'firma_normalisiert' => 'beispiel',
            'titel_normalisiert' => 'entwickler backend',
            'fingerprint' => (new Normalisierung())->fingerprint('Beispiel', 'Entwickler Backend'),
        ], $zeile);
    }

    public function testZweiStellenDuerfenDenselbenFingerprintHaben(): void
    {
        $em = $this->em();
        $eine = new Stelle('Muster GmbH', 'Entwickler (m/w/d)', new \DateTimeImmutable(self::GESEHEN));
        $getrennt = new Stelle('Muster', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $em->persist($eine);
        $em->persist($getrennt);
        $em->flush();

        self::assertSame($eine->getFingerprint(), $getrennt->getFingerprint());
        self::assertNotSame($eine->getId(), $getrennt->getId());
    }

    public function testQuelleUndExterneIdSindEindeutig(): void
    {
        $em = $this->em();
        $stelle = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable(self::GESEHEN));
        $em->persist($stelle);
        $em->persist(new Anzeige($stelle, 'ba', '10001-1004048536-S', new \DateTimeImmutable(self::GESEHEN)));
        $em->persist(new Anzeige($stelle, 'arbeitnow', '10001-1004048536-S', new \DateTimeImmutable(self::GESEHEN)));
        $em->flush();

        $em->persist(new Anzeige($stelle, 'ba', '10001-1004048536-S', new \DateTimeImmutable(self::GESEHEN)));

        $this->expectException(UniqueConstraintViolationException::class);
        $em->flush();
    }
}

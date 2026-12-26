<?php

declare(strict_types=1);

namespace App\Tests\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\Zuordnung;
use App\Service\Zuordnung\ZuordnungsArt;
use App\Service\Zuordnung\Zuordnungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Abgeschnittene Titel aus Mails (Konzept § 4.4 Punkt 2, #252): Endet der Titel einer Anzeige aus einer Mail mit
 * „...“, hängt sie an der Stelle derselben Firma, deren Titel genauso beginnt, wenn es genau eine solche Stelle gibt.
 * Sonst entsteht eine eigene Stelle.
 */
final class AbgeschnittenerTitelTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string ABGESCHNITTEN = 'Lead Developer / Software Architect - Hybr...';

    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-25 10:00:00'));
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testOhneKandidatenEntstehtEineEigeneStelle(): void
    {
        $this->ba('1', 'Randstad Digital Germany AG', 'Lead Developer / Backend (m/w/d)');
        $this->ba('2', 'Andere GmbH', 'Lead Developer / Software Architect - Hybrid (m/w/d)');

        $ergebnis = $this->ausMail(self::ABGESCHNITTEN);

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art);
        self::assertSame(self::ABGESCHNITTEN, $ergebnis->stelle()->getTitel());
    }

    public function testMitGenauEinemKandidatenHaengtSieDort(): void
    {
        $stelle = $this->ba('1', 'Randstad Digital Germany AG', 'Lead Developer / Software Architect - Hybrid (m/w/d)');
        $this->ba('2', 'Randstad Digital Germany AG', 'Lead Developer / Backend (m/w/d)');
        $this->ba('3', 'Andere GmbH', 'Lead Developer / Software Architect - Hybrid (m/w/d)');

        $ergebnis = $this->ausMail(self::ABGESCHNITTEN, 'Randstad Digital Germany GmbH');

        self::assertSame(ZuordnungsArt::StelleZugeordnet, $ergebnis->art);
        self::assertSame($stelle->getId(), $ergebnis->stelle()->getId());
        self::assertSame('Lead Developer / Software Architect - Hybrid (m/w/d)', $ergebnis->stelle()->getTitel(), 'Die Stelle behält ihren Titel.');
        self::assertSame(self::ABGESCHNITTEN, $ergebnis->anzeige->getTitel(), 'Die Anzeige behält, was die Mail nennt.');
    }

    public function testEinAbgeschnittenerGenderzusatzStoertNicht(): void
    {
        $stelle = $this->ba('1', 'CHECK24', '(Junior) Fullstack Software Entwickler (m/w/d)');

        $ergebnis = $this->ausMail('(Junior) Fullstack Software Entwickler (m/...', 'CHECK24');

        self::assertSame($stelle->getId(), $ergebnis->stelle()->getId());
    }

    public function testMitMehrerenKandidatenEntstehtEineEigeneStelle(): void
    {
        $erste = $this->ba('1', 'Randstad Digital Germany AG', 'Lead Developer / Software Architect - Hybrid (m/w/d)');
        $zweite = $this->ba('2', 'Randstad Digital Germany AG', 'Lead Developer / Software Architect - Hybrid Cloud (m/w/d)');

        $ergebnis = $this->ausMail(self::ABGESCHNITTEN);

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art);
        self::assertNotContains($ergebnis->stelle()->getId(), [$erste->getId(), $zweite->getId()]);
    }

    public function testEineVorMehrAls90TagenZuletztGeseheneStelleZaehltNicht(): void
    {
        $this->ba('1', 'Randstad Digital Germany AG', 'Lead Developer / Software Architect - Hybrid (m/w/d)');
        self::mockTime(new \DateTimeImmutable('2027-03-26 10:00:00'));

        $ergebnis = $this->ausMail(self::ABGESCHNITTEN);

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art);
    }

    public function testDieselbeAbgeschnitteneStelleAusEinerSpaeterenMailHaengtAnDerselbenStelle(): void
    {
        $erste = $this->ausMail(self::ABGESCHNITTEN, externeId: 'a');
        $zweite = $this->ausMail(self::ABGESCHNITTEN, externeId: 'b');

        self::assertSame($erste->stelle()->getId(), $zweite->stelle()->getId());
    }

    public function testEinVollstaendigerTitelWirdWieBisherNurUeberDenFingerprintZugeordnet(): void
    {
        $this->ba('1', 'Randstad Digital Germany AG', 'Lead Developer / Software Architect - Hybrid (m/w/d)');

        $ergebnis = $this->ausMail('Lead Developer / Software Architect');

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art);
    }

    public function testFuerAnzeigenAndererQuellenGiltDieRegelNicht(): void
    {
        $this->ba('1', 'Randstad Digital Germany AG', 'Lead Developer / Software Architect - Hybrid (m/w/d)');

        $ergebnis = $this->zuordnung()->zuordnen(new NormalisierteAnzeige('ba', '2', 'Randstad Digital Germany AG', self::ABGESCHNITTEN));

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art);
    }

    private function ba(string $id, string $firma, string $titel): Stelle
    {
        return $this->zuordnung()->zuordnen(new NormalisierteAnzeige('ba', $id, $firma, $titel))->stelle();
    }

    private function ausMail(string $titel, string $firma = 'Randstad Digital Germany AG', string $externeId = 'x'): Zuordnungsergebnis
    {
        return $this->zuordnung()->zuordnen(new NormalisierteAnzeige(
            quelle: Anzeige::QUELLE_STEPSTONE,
            externeId: $this->anna->getId().':'.$externeId,
            firma: $firma,
            titel: $titel,
            hinzugefuegtVon: $this->anna,
        ));
    }

    private function zuordnung(): Zuordnung
    {
        return self::getContainer()->get(Zuordnung::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:bewerbungsadressen:zaehlen` (#299): zählt über den Bestand, wie viele Treffer eine Bewerbungsadresse haben,
 * ohne Adressen auszugeben.
 */
final class BewerbungsadressenZaehlenCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-28 12:00:00';

    public function testZaehltJeStandOhneAdressenAuszugeben(): void
    {
        self::bootKernel();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->sichtung($anna, 'Bewerbung bitte an bewerbung@example.com');
        $this->sichtung($anna, 'Bewerbung bitte an muster.jobs@gmx.de');
        $this->sichtung($anna, 'Bei Fragen: team@example.com');
        $this->sichtung($anna, "Muster GmbH\nkontakt@example.com");
        $this->sichtung($anna, 'Bewerbungen ausschließlich über unser Bewerberportal.');
        $this->sichtung($anna, null);
        $geaendert = $this->sichtung($anna, null);
        $geaendert->bewerbungsadresseSetzen('verschluesselt', new \DateTimeImmutable(self::JETZT));
        $entfernt = $this->sichtung($anna, 'Bewerbung bitte an jobs@example.com');
        $entfernt->bewerbungsadresseSetzen(null, new \DateTimeImmutable(self::JETZT));
        // Keine Treffer: zählen nicht
        $this->sichtung($anna, 'Bewerbung bitte an anders@example.com', treffer: false);
        $this->em()->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:bewerbungsadressen:zaehlen'));
        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        $ausgabe = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringNotContainsString('@', $ausgabe);
        self::assertStringContainsString('Bewerbungsadresse erkannt 3 38 %', $ausgabe);
        self::assertStringContainsString('davon Freemail 1 13 %', $ausgabe);
        self::assertStringContainsString('Portal oder ein Formular 1 13 %', $ausgabe);
        self::assertStringContainsString('(etwa Rückfragen oder Datenschutz) 1 13 %', $ausgabe);
        self::assertStringContainsString('zum Bewerben gedacht sind 1 13 %', $ausgabe);
        self::assertStringContainsString('Keine Mailadresse im Anzeigentext 2 25 %', $ausgabe);
        self::assertStringContainsString('keine eindeutig 0 0 %', $ausgabe);
        self::assertStringContainsString('Treffer gesamt 8', $ausgabe);
        self::assertStringContainsString('geändert oder eingetragen 1', $ausgabe);
        self::assertStringContainsString('Bewerbungsadresse entfernt 1', $ausgabe);
    }

    private function sichtung(Jobsuchender $jobsuchender, ?string $beschreibung, bool $treffer = true): Sichtung
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler '.uniqid(), new \DateTimeImmutable(self::JETZT));
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable(self::JETZT));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis($treffer ? [1] : [], []), new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

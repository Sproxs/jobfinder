<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\QuellenLaufArt;
use App\Entity\Suchprofil;
use App\Message\BaLaufStarten;
use App\Message\TrefferBewerten;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Repository\SichtungRepository;
use App\Service\Ba\BaJobsuche;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\BaFixturesAttrappe;
use App\Tests\BaJobsucheAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class BaVollAbgleichCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testOhneOptionGehtDerVollAbgleichAnDenWorker(): void
    {
        $befehl = $this->befehl(BaFixturesAttrappe::jobsuche());

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());
        $nachricht = [...$async->all()][0]->getMessage();
        self::assertInstanceOf(BaLaufStarten::class, $nachricht);
        self::assertSame(QuellenLaufArt::VollAbgleich, $nachricht->art);
        self::assertStringContainsString('Voll-Abgleich an den Worker übergeben', $befehl->getDisplay());
    }

    public function testSofortFuehrtDenVollAbgleichImBefehlAusUndZeigtDasErgebnis(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $jobsuche = BaFixturesAttrappe::jobsuche();
        $befehl = $this->befehl($jobsuche);

        self::assertSame(Command::SUCCESS, $befehl->execute(['--sofort' => true]));

        $ausgabe = $befehl->getDisplay();
        self::assertStringContainsString('„PHP“ in München (25 km) (ohne Datumsgrenze)', $ausgabe);
        self::assertStringContainsString('Verschwunden', $ausgabe);
        self::assertStringContainsString('Teilabfragen', $ausgabe);
        // Abgerufen, neu, aktualisiert, verschwunden, Teilabfragen, vollständig
        self::assertMatchesRegularExpression('/„PHP“ in München \(25 km\)\s+16\s+6\s+0\s+0\s+0\s+ja/u', $ausgabe);
        self::assertStringContainsString('Verschwunden, Abfrage läuft nicht mehr: 0', $ausgabe);
        self::assertStringNotContainsString('veroeffentlichtseit=', implode("\n", $jobsuche->pfade));
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertSame(QuellenLaufArt::VollAbgleich, $laeufe[0]->getArt());
        self::assertTrue($laeufe[0]->istBeendet());
        // Für den Worker bleibt nur das Bewerten der neuen Treffer (Pipeline-Schritt 5)
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $nachrichten = array_map(static fn (Envelope $umschlag): object => $umschlag->getMessage(), [...$async->all()]);
        self::assertNotSame([], $nachrichten);
        self::assertContainsOnlyInstancesOf(TrefferBewerten::class, $nachrichten);
        self::assertCount(self::getContainer()->get(SichtungRepository::class)->count(['istTreffer' => true]), $nachrichten);
    }

    public function testSofortMeldetFehler(): void
    {
        $this->suchprofilAnlegen(['Kaputt', 'PHP']);
        $befehl = $this->befehl(BaFixturesAttrappe::jobsuche([
            'PHP' => 'suche-v6-normal.json',
            'Kaputt' => [500, 'Interner Fehler', 'text/plain'],
        ]));

        self::assertSame(Command::FAILURE, $befehl->execute(['--sofort' => true]));

        self::assertStringContainsString('1 von 2 Abfragen mit Fehler', $befehl->getDisplay());
        self::assertStringContainsString('Verschwunden, Abfrage läuft nicht mehr: nicht geprüft, weil der Voll-Abgleich unvollständig ist', $befehl->getDisplay());
    }

    /**
     * Das Suchprofil fragt inzwischen „Java“ ab, „PHP“ läuft nicht mehr: Die sechs Anzeigen von „PHP“
     * verschwinden und stehen getrennt von der Spalte „Verschwunden“ der Abfragen (Konzept § 4.3).
     */
    public function testSofortWeistAnzeigenOhneLaufendeAbfrageGetrenntAus(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-24 10:00:00'));
        $this->suchprofilAnlegen(['PHP']);
        $regulaer = self::bootKernel();
        self::getContainer()->set(BaJobsuche::class, BaFixturesAttrappe::jobsuche());
        self::assertSame(Command::SUCCESS, (new CommandTester((new Application($regulaer))->find('app:ba:lauf')))->execute(['--sofort' => true]));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $suchprofil = $em->getRepository(Suchprofil::class)->findOneBy([]) ?? self::fail('Suchprofil fehlt');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->keywords = ['Java'];
        $angaben->umkreisKm = 25;
        $suchprofil->aendern($angaben, new \DateTimeImmutable('2026-11-25 10:00:00'));
        $em->flush();
        self::ensureKernelShutdown();
        self::mockTime(new \DateTimeImmutable('2026-11-28 03:00:00'));
        $befehl = $this->befehl(BaFixturesAttrappe::jobsuche([]));

        self::assertSame(Command::SUCCESS, $befehl->execute(['--sofort' => true]));

        $ausgabe = $befehl->getDisplay();
        // Abgerufen, neu, aktualisiert, verschwunden, Teilabfragen, vollständig
        self::assertMatchesRegularExpression('/„Java“ in München \(25 km\)\s+0\s+0\s+0\s+0\s+0\s+ja/u', $ausgabe);
        self::assertStringContainsString('Verschwunden, Abfrage läuft nicht mehr: 6', $ausgabe);
        $anzeigen = self::getContainer()->get(AnzeigeRepository::class)->findAll();
        self::assertCount(6, $anzeigen);
        foreach ($anzeigen as $anzeige) {
            self::assertFalse($anzeige->istAktiv(), $anzeige->getExterneId());
        }
    }

    public function testSofortOhneSuchprofileWarnt(): void
    {
        $befehl = $this->befehl(BaFixturesAttrappe::jobsuche());

        self::assertSame(Command::SUCCESS, $befehl->execute(['--sofort' => true]));
        self::assertStringContainsString('Keine aktiven Suchprofile', $befehl->getDisplay());
        self::assertStringContainsString('Verschwunden, Abfrage läuft nicht mehr: 0', $befehl->getDisplay());
    }

    private function befehl(BaJobsucheAttrappe $jobsuche): CommandTester
    {
        $kernel = self::bootKernel();
        self::getContainer()->set(BaJobsuche::class, $jobsuche);

        return new CommandTester((new Application($kernel))->find('app:ba:voll-abgleich'));
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(array $keywords): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $am = new \DateTimeImmutable('2026-11-24 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 25;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $jobsuchender->setWohnort('München', 48.137, 11.575);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
        self::ensureKernelShutdown();
    }
}

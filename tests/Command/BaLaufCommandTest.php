<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Suchprofil;
use App\Message\BaLaufStarten;
use App\Message\TrefferBewerten;
use App\Repository\QuellenLaufRepository;
use App\Repository\SichtungRepository;
use App\Repository\StelleRepository;
use App\Service\Ba\BaJobsuche;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\BaFixturesAttrappe;
use App\Tests\BaJobsucheAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class BaLaufCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testOhneOptionGehtDerLaufAnDenWorker(): void
    {
        $befehl = $this->befehl(BaFixturesAttrappe::jobsuche());

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());
        self::assertInstanceOf(BaLaufStarten::class, [...$async->all()][0]->getMessage());
        self::assertStringContainsString('an den Worker übergeben', $befehl->getDisplay());
    }

    public function testSofortFuehrtDenLaufImBefehlAusUndZeigtDasErgebnis(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $jobsuche = BaFixturesAttrappe::jobsuche();
        $befehl = $this->befehl($jobsuche);

        self::assertSame(Command::SUCCESS, $befehl->execute(['--sofort' => true]));

        $ausgabe = $befehl->getDisplay();
        self::assertStringContainsString('„PHP“ in München (25 km) (veroeffentlichtseit=14)', $ausgabe);
        self::assertMatchesRegularExpression('/„PHP“ in München \(25 km\)\s+16\s+6\s+0\s+ja/u', $ausgabe);
        self::assertMatchesRegularExpression('/Stellen insgesamt: \d+/', $ausgabe);
        self::assertNotEmpty($jobsuche->pfade);
        // Sichten nach dem Zuordnen läuft im Befehl mit: jede Stelle eine Sichtung für Anna
        $stellen = self::getContainer()->get(StelleRepository::class)->count();
        $sichtungen = self::getContainer()->get(SichtungRepository::class);
        $treffer = $sichtungen->count(['istTreffer' => true]);
        self::assertGreaterThan(0, $stellen);
        self::assertSame($stellen, $sichtungen->count());
        self::assertGreaterThan(0, $treffer);
        self::assertStringContainsString(\sprintf('Gesichtet: %d Sichtungen, %d neue Treffer, 0 zurückgefallen', $stellen, $treffer), $ausgabe);
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertTrue($laeufe[0]->istBeendet());
        // Für den Worker bleibt nur das Bewerten der neuen Treffer (Pipeline-Schritt 5)
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $nachrichten = array_map(static fn (Envelope $umschlag): object => $umschlag->getMessage(), [...$async->all()]);
        self::assertNotSame([], $nachrichten);
        self::assertContainsOnlyInstancesOf(TrefferBewerten::class, $nachrichten);
        self::assertCount(self::getContainer()->get(SichtungRepository::class)->count(['istTreffer' => true]), $nachrichten);
    }

    public function testSofortMeldetFehlerUndLaesstDieAnderenAbfragenWeiterlaufen(): void
    {
        $this->suchprofilAnlegen([BaFixturesAttrappe::ABSTURZ, 'Kaputt', 'PHP']);
        $befehl = $this->befehl(BaFixturesAttrappe::jobsuche([
            'PHP' => 'suche-v6-normal.json',
            'Kaputt' => [500, 'Interner Fehler', 'text/plain'],
        ]));

        self::assertSame(Command::FAILURE, $befehl->execute(['--sofort' => true]));

        self::assertStringContainsString('2 von 3 Abfragen mit Fehler', $befehl->getDisplay());
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(
            ['Abgebrochen: Absichtlicher Absturz der Suche', 'Seite 1: HTTP 500', null],
            array_map(static fn ($l): ?string => $l->getFehler(), $laeufe),
        );
        self::assertSame(6, $laeufe[2]->getNeu());
    }

    public function testSofortOhneSuchprofileWarnt(): void
    {
        $befehl = $this->befehl(BaFixturesAttrappe::jobsuche());

        self::assertSame(Command::SUCCESS, $befehl->execute(['--sofort' => true]));
        self::assertStringContainsString('Keine aktiven Suchprofile', $befehl->getDisplay());
    }

    private function befehl(BaJobsucheAttrappe $jobsuche): CommandTester
    {
        $kernel = self::bootKernel();
        self::getContainer()->set(BaJobsuche::class, $jobsuche);

        return new CommandTester((new Application($kernel))->find('app:ba:lauf'));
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

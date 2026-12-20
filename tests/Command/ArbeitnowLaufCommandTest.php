<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use App\Message\ArbeitnowLaufStarten;
use App\Repository\QuellenLaufRepository;
use App\Repository\SichtungRepository;
use App\Service\Arbeitnow\ArbeitnowFeed;
use App\Service\Arbeitnow\ArbeitnowFeedFehler;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\ArbeitnowFeedAttrappe;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class ArbeitnowLaufCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testOhneOptionGehtDerLaufAnDenWorker(): void
    {
        $feed = new ArbeitnowFeedAttrappe([]);
        $befehl = $this->befehl($feed);

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());
        self::assertInstanceOf(ArbeitnowLaufStarten::class, [...$async->all()][0]->getMessage());
        self::assertSame([], $feed->abgerufen);
        self::assertStringContainsString('an den Worker übergeben', $befehl->getDisplay());
    }

    public function testSofortFuehrtDenLaufImBefehlAusUndSichtet(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $befehl = $this->befehl(new ArbeitnowFeedAttrappe([[
            self::eintrag('php', 'PHP Developer', 'München'),
            self::eintrag('java', 'Java Developer', 'München'),
            self::eintrag('ohne-ort', 'PHP Developer', ''),
        ]]));

        self::assertSame(Command::SUCCESS, $befehl->execute(['--sofort' => true]));

        $ausgabe = $befehl->getDisplay();
        self::assertMatchesRegularExpression('/^\s*3\s+1\s+0\s+1\s+1\s+ja\s*$/mu', $ausgabe);
        self::assertStringContainsString('Gesichtet: 1 Sichtungen, 1 neue Treffer, 0 zurückgefallen', $ausgabe);
        self::assertSame(1, self::getContainer()->get(SichtungRepository::class)->count(['istTreffer' => true]));
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertSame('arbeitnow', $laeufe[0]->getQuelle());
        self::assertTrue($laeufe[0]->istBeendet());
    }

    public function testSofortMeldetEinenFehlerDesFeeds(): void
    {
        $befehl = $this->befehl(new ArbeitnowFeedAttrappe([new ArbeitnowFeedFehler('Seite 1: HTTP 503')]));

        self::assertSame(Command::FAILURE, $befehl->execute(['--sofort' => true]));

        self::assertStringContainsString('Seite 1: HTTP 503', $befehl->getDisplay());
    }

    public function testSofortMeldetEinScheiterndesSichtenAlsFehler(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $kernel = self::bootKernel();
        self::getContainer()->set(SichtungRepository::class, new class(self::getContainer()->get('doctrine')) extends SichtungRepository {
            public function vonJobsuchendemZuStellen(Jobsuchender $jobsuchender, array $stellenIds): array
            {
                throw new \RuntimeException('Sichten kaputt');
            }
        });
        $befehl = $this->befehl(new ArbeitnowFeedAttrappe([[self::eintrag('php', 'PHP Developer', 'München')]]), $kernel);

        self::assertSame(Command::FAILURE, $befehl->execute(['--sofort' => true]));

        $ausgabe = $befehl->getDisplay();
        self::assertStringContainsString('Sichten nach dem Arbeitnow-Lauf gescheitert: Sichten kaputt', $ausgabe);
        self::assertStringNotContainsString('Arbeitnow-Lauf abgeschlossen', $ausgabe);
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertTrue($laeufe[0]->istBeendet());
        self::assertSame(1, $laeufe[0]->getNeu());
    }

    public function testSofortSchliesstDenLaufAuchNachGeschlossenerDatenbankverbindungAb(): void
    {
        $kernel = self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $feed = new class($em) implements ArbeitnowFeed {
            public function __construct(private readonly EntityManagerInterface $em)
            {
            }

            public function seite(int $nummer): array
            {
                $this->em->close();

                throw new \RuntimeException('Datenbank weg');
            }
        };
        self::getContainer()->set(ArbeitnowFeed::class, $feed);
        $befehl = new CommandTester((new Application($kernel))->find('app:arbeitnow:lauf'));

        self::assertSame(Command::FAILURE, $befehl->execute(['--sofort' => true]));

        self::assertStringContainsString('Abgebrochen: Datenbank weg', $befehl->getDisplay());
        self::ensureKernelShutdown();
        self::bootKernel();
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertTrue($laeufe[0]->istBeendet());
        self::assertSame('Abgebrochen: Datenbank weg', $laeufe[0]->getFehler());
    }

    private function befehl(ArbeitnowFeedAttrappe $feed, ?\Symfony\Component\HttpKernel\KernelInterface $kernel = null): CommandTester
    {
        $kernel ??= self::bootKernel();
        self::getContainer()->set(ArbeitnowFeed::class, $feed);
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(nachOrt: ['München' => Geocodierung::gefunden(48.137, 11.575)]));

        return new CommandTester((new Application($kernel))->find('app:arbeitnow:lauf'));
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(array $keywords): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $am = new \DateTimeImmutable('2026-12-19 10:00:00');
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

    /**
     * @return array<string, mixed>
     */
    private static function eintrag(string $slug, string $titel, string $location): array
    {
        return [
            'slug' => $slug,
            'company_name' => 'Beispiel',
            'title' => $titel,
            'description' => '<p>Text</p>',
            'remote' => false,
            'url' => 'https://www.arbeitnow.com/jobs/companies/beispiel/'.$slug,
            'tags' => [],
            'job_types' => [],
            'location' => $location,
            'created_at' => time(),
        ];
    }
}

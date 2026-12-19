<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Suchprofil;
use App\Message\ArbeitnowAnzeigenAbrufen;
use App\Message\ArbeitnowLaufStarten;
use App\Message\StellenSichten;
use App\MessageHandler\ArbeitnowAnzeigenAbrufenMessageHandler;
use App\MessageHandler\ArbeitnowLaufStartenMessageHandler;
use App\Repository\QuellenLaufRepository;
use App\Service\Arbeitnow\ArbeitnowFeed;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\ArbeitnowFeedAttrappe;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Die beiden Schritte eines Arbeitnow-Laufs im Worker (#231): Starten legt den Lauf an und schickt das Abrufen als
 * eigene Message, das Abrufen schickt die angelegten Stellen zum Sichten.
 */
final class ArbeitnowLaufMessageHandlerTest extends KernelTestCase
{
    use AsyncNachrichten;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(nachOrt: ['München' => Geocodierung::gefunden(48.137, 11.575)]));
    }

    public function testStartenSchicktDasAbrufenUndDasAbrufenDieStellenZumSichten(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $feed = new ArbeitnowFeedAttrappe([[
            self::eintrag('php', 'PHP Developer', 'München'),
            self::eintrag('java', 'Java Developer', 'München'),
        ]]);
        self::getContainer()->set(ArbeitnowFeed::class, $feed);

        self::getContainer()->get(ArbeitnowLaufStartenMessageHandler::class)(new ArbeitnowLaufStarten());

        $abrufen = $this->asyncNachrichten(ArbeitnowAnzeigenAbrufen::class);
        self::assertCount(1, $abrufen);
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertSame($laeufe[0]->getId(), $abrufen[0]->quellenLaufId);
        self::assertSame([], $feed->abgerufen, 'Starten ruft noch nichts ab');

        self::getContainer()->get(ArbeitnowAnzeigenAbrufenMessageHandler::class)($abrufen[0]);

        self::assertSame([1, 2], $feed->abgerufen);
        $sichten = $this->asyncNachrichten(StellenSichten::class);
        self::assertCount(1, $sichten);
        self::assertCount(1, $sichten[0]->stellenIds);
    }

    public function testOhnePassendeAnzeigeGehtNichtsZumSichten(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        self::getContainer()->set(ArbeitnowFeed::class, new ArbeitnowFeedAttrappe([[self::eintrag('java', 'Java Developer', 'München')]]));

        self::getContainer()->get(ArbeitnowLaufStartenMessageHandler::class)(new ArbeitnowLaufStarten());
        self::getContainer()->get(ArbeitnowAnzeigenAbrufenMessageHandler::class)($this->asyncNachrichten(ArbeitnowAnzeigenAbrufen::class)[0]);

        self::assertSame([], $this->asyncNachrichten(StellenSichten::class));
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

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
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

<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Message\OrteNachholen;
use App\Message\StellenSichten;
use App\MessageHandler\OrteNachholenMessageHandler;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Sofortiger Start des Nachholens per `app:orte:nachholen` und der tägliche Lauf im Worker (#245).
 */
final class OrteNachholenCommandTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use TestzustandZuruecksetzen;

    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-22 03:00:00'));
        $this->geocoder = new GeocoderAttrappe(Geocodierung::gefunden(48.37, 10.89));
        self::getContainer()->set(Geocoder::class, $this->geocoder);
        $this->stelleMitOrten(['Augsburg', 'Berlin']);
    }

    public function testDerBefehlHoltOrteSofortNachUndGibtDieStellenZumSichten(): void
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:orte:nachholen'));

        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['Augsburg', 'Berlin'], $this->geocoder->anfragen);
        $anzeige = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertIsString($anzeige);
        self::assertStringContainsString('Versucht', $anzeige);
        self::assertStringContainsString(' 2 2 0 0 0 ', $anzeige);
        self::assertCount(1, $this->asyncNachrichten(StellenSichten::class));
    }

    public function testDasLimitLaesstSichAlsOptionSetzen(): void
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:orte:nachholen'));

        $status = $tester->execute(['--limit' => '1']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(['Augsburg'], $this->geocoder->anfragen);
    }

    public function testEinUngueltigesLimitWirdAbgelehnt(): void
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:orte:nachholen'));

        $status = $tester->execute(['--limit' => '0']);

        self::assertSame(Command::INVALID, $status);
        self::assertSame([], $this->geocoder->anfragen);
    }

    public function testDerWorkerHoltOrteNach(): void
    {
        $handler = self::getContainer()->get(OrteNachholenMessageHandler::class);

        $handler(new OrteNachholen());

        self::assertSame(['Augsburg', 'Berlin'], $this->geocoder->anfragen);
        self::assertCount(1, $this->asyncNachrichten(StellenSichten::class));
    }

    /**
     * @param list<string> $orte
     */
    private function stelleMitOrten(array $orte): void
    {
        self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: '1',
            firma: 'Beispiel GmbH',
            titel: 'PHP-Entwickler',
            orte: array_map(static fn (string $ort): NormalisierterOrt => new NormalisierterOrt($ort), $orte),
            rohdaten: ['suche' => ['referenznummer' => '1', 'firma' => 'Beispiel GmbH', 'stellenangebotsTitel' => 'PHP-Entwickler', 'stellenlokationen' => array_map(static fn (string $ort): array => ['adresse' => ['ort' => $ort]], $orte)]],
        ));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }
}

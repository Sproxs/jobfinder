<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\GeocodeCommand;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class GeocodeCommandTest extends TestCase
{
    public function testZeigtKoordinatenBeiTreffer(): void
    {
        $tester = new CommandTester(new GeocodeCommand($this->geocoder(Geocodierung::gefunden(47.7529, 11.3766))));

        $status = $tester->execute(['ort' => 'Penzberg']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Penzberg', $tester->getDisplay());
        self::assertStringContainsString('47.7529', $tester->getDisplay());
        self::assertStringContainsString('11.3766', $tester->getDisplay());
    }

    public function testMeldetUnbekanntOhneTreffer(): void
    {
        $tester = new CommandTester(new GeocodeCommand($this->geocoder(Geocodierung::keinTreffer())));

        $status = $tester->execute(['ort' => 'Nirgendwo']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('unbekannt', $tester->getDisplay());
        self::assertStringContainsString('kein Treffer', $tester->getDisplay());
    }

    public function testMeldetUnbekanntBeiFehler(): void
    {
        $tester = new CommandTester(new GeocodeCommand($this->geocoder(Geocodierung::fehler())));

        $status = $tester->execute(['ort' => 'Penzberg']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('unbekannt', $tester->getDisplay());
        self::assertStringContainsString('nicht erreichbar', $tester->getDisplay());
    }

    private function geocoder(Geocodierung $ergebnis): Geocoder
    {
        return new class($ergebnis) implements Geocoder {
            public function __construct(private readonly Geocodierung $ergebnis)
            {
            }

            public function geocode(string $anfrage, bool $weltweit = false): Geocodierung
            {
                return $this->ergebnis;
            }
        };
    }
}

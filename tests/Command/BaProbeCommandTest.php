<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BaProbeCommand;
use App\Service\Ba\BaProbe;
use App\Service\Testdaten\Anonymisierung;
use App\Tests\BaJobsucheAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class BaProbeCommandTest extends TestCase
{
    private string $ziel;

    protected function setUp(): void
    {
        $this->ziel = sys_get_temp_dir().'/jobfinder-ba-probe-befehl-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->ziel);
    }

    public function testLegtDateienImZielverzeichnisAnUndZeigtSieAn(): void
    {
        $tester = $this->tester(self::verguetungswerte(25));

        $status = $tester->execute(['--ziel' => $this->ziel]);

        self::assertSame(Command::SUCCESS, $status, $tester->getDisplay());
        self::assertFileExists($this->ziel.'/abrufe.json');
        self::assertFileExists($this->ziel.'/suche-v6-normal.json');
        self::assertStringContainsString('suche-v6-normal.json', $tester->getDisplay());
        self::assertStringContainsString('25 verschiedene Vergütungsangaben', $tester->getDisplay());
        self::assertStringContainsString('Vor dem Commit durchsehen', $tester->getDisplay());
    }

    public function testScheitertMitWarnungBeiZuWenigenVerguetungswerten(): void
    {
        $tester = $this->tester(self::verguetungswerte(3));

        $status = $tester->execute(['--ziel' => $this->ziel]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Nur 3 verschiedene Vergütungsangaben', $tester->getDisplay());
    }

    /**
     * @param list<array<string, mixed>> $verguetung
     */
    private function tester(array $verguetung): CommandTester
    {
        $jobsuche = new BaJobsucheAttrappe(static function (string $pfad) use ($verguetung): array {
            if (str_starts_with($pfad, 'v4/jobdetails/')) {
                return [200, '{"stellenangebotsTitel":"PHP-Entwickler"}', 'application/json'];
            }
            $anzeigen = str_contains($pfad, 'size=100')
                ? $verguetung
                : array_map(static fn (int $i): array => ['referenznummer' => "R-{$i}"], range(1, 6));

            return [200, json_encode(['ergebnisliste' => $anzeigen], \JSON_THROW_ON_ERROR), 'application/json'];
        });
        $probe = new BaProbe($jobsuche, new Anonymisierung(), new MockClock());

        return new CommandTester(new BaProbeCommand($probe, '/nicht/benutzt'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function verguetungswerte(int $anzahl): array
    {
        return array_map(
            static fn (int $i): array => ['verguetungsangabe' => 'JAHRESGEHALT', 'gehaltsspanneVon' => 40000 + $i],
            range(1, $anzahl),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BackupWiederherstellenCommand;
use App\Service\Backup\BackupAblage;
use App\Tests\DatenbankdumpAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupWiederherstellenCommandTest extends TestCase
{
    private string $verzeichnis;

    protected function setUp(): void
    {
        $this->verzeichnis = sys_get_temp_dir().'/jobfinder-wiederherstellen-'.bin2hex(random_bytes(6));
        mkdir($this->verzeichnis);
        file_put_contents($this->verzeichnis.'/jobfinder-2026-11-22-030000.dump', 'alt');
        file_put_contents($this->verzeichnis.'/jobfinder-2026-11-29-030000.dump', 'neu');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->verzeichnis.'/*') ?: []);
        rmdir($this->verzeichnis);
    }

    private function tester(DatenbankdumpAttrappe $dump): CommandTester
    {
        return new CommandTester(new BackupWiederherstellenCommand($dump, new BackupAblage($this->verzeichnis)));
    }

    public function testOhneDateiListetDieBackupsNeuesteZuerst(): void
    {
        $dump = new DatenbankdumpAttrappe();
        $tester = $this->tester($dump);

        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        $ausgabe = $tester->getDisplay();
        self::assertLessThan(
            strpos($ausgabe, 'jobfinder-2026-11-22-030000.dump'),
            strpos($ausgabe, 'jobfinder-2026-11-29-030000.dump'),
        );
        self::assertSame([], $dump->wiederhergestellt);
    }

    public function testStelltNachBestaetigungWiederHer(): void
    {
        $dump = new DatenbankdumpAttrappe();
        $tester = $this->tester($dump);
        $tester->setInputs(['ja']);

        $status = $tester->execute(['datei' => 'jobfinder-2026-11-22-030000.dump']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame([$this->verzeichnis.'/jobfinder-2026-11-22-030000.dump'], $dump->wiederhergestellt);
        self::assertStringContainsString('wiederhergestellt', $tester->getDisplay());
    }

    public function testOhneBestaetigungPassiertNichts(): void
    {
        $dump = new DatenbankdumpAttrappe();
        $tester = $this->tester($dump);
        $tester->setInputs(['nein']);

        $status = $tester->execute(['datei' => 'jobfinder-2026-11-22-030000.dump']);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame([], $dump->wiederhergestellt);
        self::assertStringContainsString('Abgebrochen', $tester->getDisplay());
    }

    public function testOhneInteraktionNurMitForce(): void
    {
        $dump = new DatenbankdumpAttrappe();

        $ohneForce = $this->tester($dump)->execute(['datei' => 'jobfinder-2026-11-22-030000.dump'], ['interactive' => false]);
        self::assertSame(Command::FAILURE, $ohneForce);
        self::assertSame([], $dump->wiederhergestellt);

        $mitForce = $this->tester($dump)->execute(['datei' => 'jobfinder-2026-11-22-030000.dump', '--force' => true], ['interactive' => false]);
        self::assertSame(Command::SUCCESS, $mitForce);
        self::assertCount(1, $dump->wiederhergestellt);
    }

    public function testNimmtAuchEinenPfad(): void
    {
        $dump = new DatenbankdumpAttrappe();

        $status = $this->tester($dump)->execute(['datei' => $this->verzeichnis.'/jobfinder-2026-11-29-030000.dump', '--force' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame([$this->verzeichnis.'/jobfinder-2026-11-29-030000.dump'], $dump->wiederhergestellt);
    }

    public function testUnbekannteDateiNenntDieVorhandenen(): void
    {
        $dump = new DatenbankdumpAttrappe();
        $tester = $this->tester($dump);

        $status = $tester->execute(['datei' => 'gibt-es-nicht.dump', '--force' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame([], $dump->wiederhergestellt);
        self::assertStringContainsString('nicht gefunden', $tester->getDisplay());
        self::assertStringContainsString('jobfinder-2026-11-29-030000.dump', $tester->getDisplay());
    }

    public function testMeldetEinenFehlerBeimEinspielen(): void
    {
        $tester = $this->tester(new DatenbankdumpAttrappe(fehler: 'pg_restore: error: could not execute query'));

        $status = $tester->execute(['datei' => 'jobfinder-2026-11-29-030000.dump', '--force' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('pg_restore: error: could not execute query', $tester->getDisplay());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\PostgresDatenbankdump;
use App\Service\KandidatenprofilBearbeitung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Ein Backup enthält Lebenslauf und Prioritäten nicht im Klartext (#152). Sichert die Test-Datenbank dieses
 * Prozesses mit dem echten pg_dump, so wie es das wöchentliche Backup tut, und liest den Dump mit pg_restore als SQL
 * zurück (der Dump selbst ist komprimiert). Braucht die Client-Programme wie PostgresWiederherstellungTest.
 */
final class DumpOhneKlartextTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string LEBENSLAUF = "Erika Musterfrau, Beispielweg 7\nFachinformatikerin, Symfony seit 2019, Zeichenkette-nur-im-Lebenslauf";
    private const string PRIORITAETEN = 'Hybrid, Produktfirma, Zeichenkette-nur-in-den-Prioritaeten';

    private ?string $datei = null;

    protected function tearDown(): void
    {
        if (null !== $this->datei && is_file($this->datei)) {
            unlink($this->datei);
        }
        parent::tearDown();
    }

    public function testDerDumpEnthaeltLebenslaufPrioritaetenUndMusteranschreibenNurVerschluesselt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        self::getContainer()->get(KandidatenprofilBearbeitung::class)->speichern($jobsuchender, self::LEBENSLAUF, self::PRIORITAETEN, '', 'Zeichenkette-nur-im-Musteranschreiben');

        $sql = $this->dumpAlsSql();

        // Der Dump enthält die Zeile, aber nichts aus ihrem Klartext
        self::assertStringContainsString('nutzer@example.org', $sql, 'der Dump enthält die Daten dieser Datenbank');
        self::assertMatchesRegularExpression('/^COPY public\.kandidatenprofil /m', $sql);
        self::assertSame(3, substr_count($sql, 'verschluesselt:v1:'), 'Lebenslauf, Prioritäten und Musteranschreiben stehen verschlüsselt im Dump');
        foreach (['Musterfrau', 'Beispielweg', 'Fachinformatikerin', 'Symfony seit 2019', 'Zeichenkette-nur-im-Lebenslauf', 'Produktfirma', 'Zeichenkette-nur-in-den-Prioritaeten', 'Zeichenkette-nur-im-Musteranschreiben'] as $klartext) {
            self::assertStringNotContainsString($klartext, $sql);
        }
    }

    private function dumpAlsSql(): string
    {
        $datei = tempnam(sys_get_temp_dir(), 'dump-ohne-klartext-');
        self::assertIsString($datei);
        $this->datei = $datei;

        (new PostgresDatenbankdump(self::getContainer()->get(Connection::class)))->sichern($datei);

        $pgRestore = new Process(['pg_restore', '--file=-', $datei]);
        $pgRestore->mustRun();

        return $pgRestore->getOutput();
    }
}

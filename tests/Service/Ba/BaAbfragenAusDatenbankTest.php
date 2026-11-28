<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Repository\SuchprofilRepository;
use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaAbfragen;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BaAbfragenAusDatenbankTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testAktiveSuchprofileAllerJobsuchendenErgebenZusammengelegteAbfragen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $clara = $this->jobsuchendenAnlegen('clara@example.org');
        $this->wohnortSetzen($anna, 'München', 48.137, 11.575);
        $this->wohnortSetzen($ben, 'München', 48.137, 11.575);
        $this->wohnortSetzen($clara, 'Xyzzy');
        $this->suchprofilAnlegen($anna, 'B-Profil', ['PHP', 'Symfony'], 25);
        $this->suchprofilAnlegen($ben, 'A-Profil', ['PHP'], 25);
        $this->suchprofilAnlegen($ben, 'Remote', ['Go'], null, RemoteModus::NurRemote);
        $this->suchprofilAnlegen($anna, 'Inaktiv', ['Java'], 10, aktiv: false);
        $this->suchprofilAnlegen($clara, 'Ohne Wohnort', ['Rust'], 30);

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $abfragen = $this->baAbfragen()->fuerAktiveSuchprofile();

        self::assertEqualsCanonicalizing([
            new BaAbfrage('PHP', 'München', 25, false),
            new BaAbfrage('Symfony', 'München', 25, false),
            BaAbfrage::deutschlandweit('Go', false),
            BaAbfrage::deutschlandweit('Rust', false),
        ], $abfragen);
    }

    public function testOhneAktiveSuchprofileGibtEsKeineAbfragen(): void
    {
        self::assertSame([], $this->baAbfragen()->fuerAktiveSuchprofile());
    }

    private function baAbfragen(): BaAbfragen
    {
        return new BaAbfragen(self::getContainer()->get(SuchprofilRepository::class));
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(
        Jobsuchender $jobsuchender,
        string $name,
        array $keywords,
        ?int $umkreisKm,
        RemoteModus $remoteModus = RemoteModus::Egal,
        bool $aktiv = true,
    ): void {
        $am = new \DateTimeImmutable('2026-11-25 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
        $angaben->remoteModus = $remoteModus;

        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }
}

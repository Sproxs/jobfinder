<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Kandidatenprofil;
use App\Repository\KandidatenprofilRepository;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\KandidatenprofilRoh;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:kandidatenprofil:verschluesseln` holt nach, was die Migration ohne Server-Schlüssel stehen ließ (#152).
 */
final class KandidatenprofilVerschluesselnCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use KandidatenprofilRoh;
    use TestzustandZuruecksetzen;

    private function tester(): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();

        return new CommandTester((new Application($kernel))->find('app:kandidatenprofil:verschluesseln'));
    }

    public function testVerschluesseltWasNochImKlartextSteht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $clara = $this->jobsuchendenAnlegen('clara@example.org');
        $this->kandidatenprofilRohSchreiben($anna, 'Anna Beispiel, Symfony', 'Hybrid');
        $this->kandidatenprofilRohSchreiben($bernd, self::mitServerSchluesselVerschluesselt('Bernd Beispiel'), 'Remote');
        $this->kandidatenprofilRohSchreiben($clara, self::mitServerSchluesselVerschluesselt('Clara Beispiel'), self::mitServerSchluesselVerschluesselt(''));
        $claraVorher = $this->kandidatenprofilRoh($clara);

        $tester = $this->tester();
        $code = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('2 Kandidatenprofil(e) verschlüsselt', $tester->getDisplay());
        foreach ([$anna, $bernd, $clara] as $jobsuchender) {
            $roh = $this->kandidatenprofilRoh($jobsuchender);
            self::assertStringStartsWith('verschluesselt:v1:', $roh['lebenslauf']);
            self::assertStringStartsWith('verschluesselt:v1:', $roh['prioritaeten']);
            self::assertSame('2026-11-24 10:00:00', $roh['geaendert_am'], '„geändert am“ bleibt');
        }
        self::assertSame($claraVorher, $this->kandidatenprofilRoh($clara), 'schon Verschlüsseltes bleibt, wie es ist');
        self::assertSame(['Anna Beispiel, Symfony', 'Hybrid'], $this->klartext($anna->getId()));
        self::assertSame(['Bernd Beispiel', 'Remote'], $this->klartext($bernd->getId()));

        // Ein zweiter Lauf findet nichts mehr
        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Kein Kandidatenprofil steht im Klartext', $tester->getDisplay());
    }

    public function testOhneServerSchluesselScheitertDerBefehlUndAendertNichts(): void
    {
        self::bootKernel();
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->kandidatenprofilRohSchreiben($anna, 'Anna Beispiel, Symfony', 'Hybrid');
        $vorher = $this->kandidatenprofilRoh($anna);

        $tester = $this->tester();
        $code = $tester->execute([]);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('LLM_KEY_SCHLUESSEL', $tester->getDisplay());
        self::assertStringNotContainsString('Anna Beispiel', $tester->getDisplay());
        self::assertSame($vorher, $this->kandidatenprofilRoh($anna));
    }

    public function testOhneServerSchluesselUndOhneKlartextIstAllesInOrdnung(): void
    {
        self::bootKernel();
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));

        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    /**
     * @return array{string, string}
     */
    private function klartext(?int $jobsuchenderId): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $profil = self::getContainer()->get(KandidatenprofilRepository::class)->findOneBy(['jobsuchender' => $jobsuchenderId]);
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertTrue($profil->istEntschluesselbar());

        return [$profil->getLebenslauf(), $profil->getPrioritaeten()];
    }
}

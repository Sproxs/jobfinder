<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Einstellung;
use App\Repository\EinstellungRepository;
use App\Repository\JobsuchenderRepository;
use App\Service\EmailBereitsRegistriert;
use App\Service\Registrierung;
use App\Service\RegistrierungGeschlossen;
use App\Service\SetupToken;
use App\Service\SetupTokenFalsch;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RegistrierungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private const string PASSWORT = 'ein-langes-passwort';

    private function registrierung(): Registrierung
    {
        return self::getContainer()->get(Registrierung::class);
    }

    public function testOhneEinstellungIstDieRegistrierungOffen(): void
    {
        self::assertTrue($this->registrierung()->istOffen());
    }

    public function testErsterNutzerWirdAdminUndDieRegistrierungSchliesstSich(): void
    {
        $jobsuchender = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT);

        self::assertTrue($jobsuchender->istAdmin());
        self::assertFalse($this->registrierung()->istOffen());
        self::assertSame('0', self::getContainer()->get(EinstellungRepository::class)->wert(Einstellung::REGISTRIERUNG_OFFEN));
    }

    public function testWeitereNutzerSindKeineAdminsUndLassenDieRegistrierungOffen(): void
    {
        $this->registrierung()->registrieren('erste@example.org', self::PASSWORT);
        $this->registrierung()->oeffnen();

        $zweiter = $this->registrierung()->registrieren('zweite@example.org', self::PASSWORT);

        self::assertFalse($zweiter->istAdmin());
        self::assertTrue($this->registrierung()->istOffen());
    }

    public function testGeschlosseneRegistrierungNimmtNiemandenAn(): void
    {
        $this->registrierung()->schliessen();

        try {
            $this->registrierung()->registrieren('jemand@example.org', self::PASSWORT);
            self::fail('Registrierung trotz geschlossener Registrierung angenommen.');
        } catch (RegistrierungGeschlossen) {
        }

        self::assertSame(0, self::getContainer()->get(JobsuchenderRepository::class)->count());
    }

    public function testEmailDarfNurEinmalVorkommenUnabhaengigVonGrossKleinschreibung(): void
    {
        $this->registrierung()->registrieren('erste@example.org', self::PASSWORT);
        $this->registrierung()->oeffnen();

        $this->expectException(EmailBereitsRegistriert::class);
        $this->registrierung()->registrieren(' Erste@Example.org ', self::PASSWORT);
    }

    public function testPasswortWirdGehashtGespeichert(): void
    {
        $jobsuchender = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT);

        self::assertNotSame(self::PASSWORT, $jobsuchender->getPassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($jobsuchender, self::PASSWORT));
    }

    public function testRegistrierungIstGespeichert(): void
    {
        $this->registrierung()->registrieren('Erste@Example.org', self::PASSWORT);
        self::getContainer()->get('doctrine')->getManager()->clear();

        $gespeichert = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('erste@example.org');

        self::assertNotNull($gespeichert);
        self::assertSame('erste@example.org', $gespeichert->getEmail());
        self::assertTrue($gespeichert->istAdmin());
    }

    private function registrierungMitSetupToken(string $token): Registrierung
    {
        $container = self::getContainer();

        return new Registrierung(
            $container->get(EntityManagerInterface::class),
            $container->get(JobsuchenderRepository::class),
            $container->get(EinstellungRepository::class),
            $container->get(UserPasswordHasherInterface::class),
            $container->get(ClockInterface::class),
            new SetupToken($token),
        );
    }

    public function testOhneKonfiguriertesSetupTokenWirdKeinsVerlangt(): void
    {
        self::assertFalse($this->registrierung()->verlangtSetupToken());

        $jobsuchender = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT);

        self::assertTrue($jobsuchender->istAdmin());
    }

    public function testMitSetupTokenVerlangtDieErsteRegistrierungDasToken(): void
    {
        self::assertTrue($this->registrierungMitSetupToken('geheim')->verlangtSetupToken());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function falscheSetupTokens(): iterable
    {
        yield 'ohne Token' => [null];
        yield 'leeres Token' => [''];
        yield 'falsches Token' => ['falsch'];
    }

    #[DataProvider('falscheSetupTokens')]
    public function testErsteRegistrierungOhneRichtigesSetupTokenNimmtNiemandenAn(?string $eingabe): void
    {
        try {
            $this->registrierungMitSetupToken('geheim')->registrieren('erste@example.org', self::PASSWORT, $eingabe);
            self::fail('Registrierung ohne richtiges Setup-Token angenommen.');
        } catch (SetupTokenFalsch) {
        }

        self::assertSame(0, self::getContainer()->get(JobsuchenderRepository::class)->count());
        self::assertTrue($this->registrierung()->istOffen());
    }

    public function testErsteRegistrierungMitRichtigemSetupTokenWirdAdmin(): void
    {
        $jobsuchender = $this->registrierungMitSetupToken('geheim')->registrieren('erste@example.org', self::PASSWORT, 'geheim');

        self::assertTrue($jobsuchender->istAdmin());
        self::assertFalse($this->registrierung()->istOffen());
    }

    public function testAbDemZweitenNutzerSpieltDasSetupTokenKeineRolle(): void
    {
        $registrierung = $this->registrierungMitSetupToken('geheim');
        $registrierung->registrieren('erste@example.org', self::PASSWORT, 'geheim');
        $registrierung->oeffnen();

        self::assertFalse($registrierung->verlangtSetupToken());
        $zweiter = $registrierung->registrieren('zweite@example.org', self::PASSWORT);

        self::assertFalse($zweiter->istAdmin());
    }

    public function testAdminKannDieRegistrierungOeffnenUndSchliessen(): void
    {
        $this->registrierung()->schliessen();
        self::assertFalse($this->registrierung()->istOffen());

        $this->registrierung()->oeffnen();
        self::assertTrue($this->registrierung()->istOffen());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Einstellung;
use App\Entity\Jobsuchender;
use App\Entity\KontoLinkZweck;
use App\Repository\EinstellungRepository;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Service\Konto\Bestaetigung;
use App\Service\Registrierung;
use App\Service\RegistrierungGeschlossen;
use App\Service\SetupToken;
use App\Service\SetupTokenFalsch;
use App\Tests\BestaetigungsmailsVerschicken;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class RegistrierungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use BestaetigungsmailsVerschicken;
    use ClockSensitiveTrait;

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
        $jobsuchender = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT)->jobsuchender;

        self::assertTrue($jobsuchender->istAdmin());
        self::assertFalse($this->registrierung()->istOffen());
        self::assertSame('0', self::getContainer()->get(EinstellungRepository::class)->wert(Einstellung::REGISTRIERUNG_OFFEN));
    }

    public function testWeitereNutzerSindKeineAdminsUndLassenDieRegistrierungOffen(): void
    {
        $this->registrierung()->registrieren('erste@example.org', self::PASSWORT);
        $this->registrierung()->oeffnen();

        $zweiter = $this->registrierung()->registrieren('zweite@example.org', self::PASSWORT)->jobsuchender;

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

    public function testErstesKontoIstOhneMailBestaetigt(): void
    {
        self::mockTime('2026-12-12 10:00:00');

        $ergebnis = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT);

        self::assertTrue($ergebnis->erstesKonto);
        self::assertFalse($ergebnis->mailVerschickt);
        self::assertTrue($ergebnis->jobsuchender->istBestaetigt());
        self::assertTrue($ergebnis->jobsuchender->istZugelassen(), 'Das erste Konto ist ohne Admin zugelassen (#198).');
        self::assertSame('2026-12-12 10:00:00', $ergebnis->jobsuchender->getBestaetigtAm()?->format('Y-m-d H:i:s'));
        $this->assertBestaetigungsmails(0);
        self::assertSame(0, self::getContainer()->get(KontoLinkRepository::class)->count());
    }

    public function testAbDemZweitenKontoIstDasKontoUnbestaetigtUndBekommtEineMail(): void
    {
        $this->ersterUndOffen();

        $ergebnis = $this->registrierung()->registrieren('Zweite@Example.org', self::PASSWORT);

        self::assertFalse($ergebnis->erstesKonto);
        self::assertTrue($ergebnis->mailVerschickt);
        self::assertFalse($ergebnis->jobsuchender->istBestaetigt());
        self::assertFalse($ergebnis->jobsuchender->istAdmin());
        self::assertSame('', $ergebnis->jobsuchender->getPassword(), 'Das Passwort gilt erst mit dem Klick auf den Link.');
        $this->assertBestaetigungsmails(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'zweite@example.org');

        $links = self::getContainer()->get(KontoLinkRepository::class)->findAll();
        self::assertCount(1, $links);
        self::assertSame(KontoLinkZweck::Bestaetigen, $links[0]->getZweck());
        self::assertNotNull($links[0]->getPasswortHash());
        self::assertNotSame(self::PASSWORT, $links[0]->getPasswortHash());
    }

    /** B3: neue Mail, älterer Link ungültig, es gilt das Passwort der Registrierung, deren Link geklickt wird. */
    public function testErneuteRegistrierungMitUnbestaetigterAdresseSchicktEineNeueMail(): void
    {
        self::mockTime('2026-12-12 10:00:00');
        $this->ersterUndOffen();
        $this->registrierung()->registrieren('zweite@example.org', 'passwort-der-ersten-registrierung');
        $alt = $this->tokenAusMail(0);

        self::mockTime('2026-12-13 10:00:00');
        $ergebnis = $this->registrierung()->registrieren(' Zweite@Example.org ', 'passwort-der-zweiten-registrierung');
        $neu = $this->tokenAusMail(1);

        self::assertTrue($ergebnis->mailVerschickt);
        self::assertSame(2, self::getContainer()->get(JobsuchenderRepository::class)->count(), 'kein zweites Konto zur selben Adresse');
        self::assertSame('2026-12-12 10:00:00', $ergebnis->jobsuchender->getRegistriertAm()->format('Y-m-d H:i:s'));
        $this->assertBestaetigungsmails(2);

        $bestaetigung = self::getContainer()->get(Bestaetigung::class);
        self::assertFalse($bestaetigung->einloesen($alt));
        self::assertTrue($bestaetigung->einloesen($neu));
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($ergebnis->jobsuchender, 'passwort-der-zweiten-registrierung'));
        self::assertFalse($hasher->isPasswordValid($ergebnis->jobsuchender, 'passwort-der-ersten-registrierung'));
    }

    public function testRegistrierungMitBestaetigterAdresseAendertNichtsUndSchicktKeineMail(): void
    {
        $erster = $this->ersterUndOffen();
        $hashVorher = $erster->getPassword();

        $ergebnis = $this->registrierung()->registrieren(' Erste@Example.org ', 'ein-ganz-anderes-passwort');

        self::assertFalse($ergebnis->mailVerschickt);
        self::assertFalse($ergebnis->erstesKonto);
        self::assertSame($erster->getId(), $ergebnis->jobsuchender->getId());
        self::assertSame($hashVorher, $ergebnis->jobsuchender->getPassword());
        self::assertSame(1, self::getContainer()->get(JobsuchenderRepository::class)->count());
        $this->assertBestaetigungsmails(0);
        self::assertSame(0, self::getContainer()->get(KontoLinkRepository::class)->count());
    }

    private function ersterUndOffen(): Jobsuchender
    {
        $erster = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT)->jobsuchender;
        $this->registrierung()->oeffnen();

        return $erster;
    }

    private function tokenAusMail(int $index): string
    {
        $this->bestaetigungsmailsVerschicken();
        $mail = self::getMailerMessages()[$index] ?? null;
        self::assertInstanceOf(Email::class, $mail);
        if (1 !== preg_match('#/registrieren/bestaetigen/([A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer)) {
            self::fail('Kein Bestätigungslink in der Mail.');
        }

        return $treffer[1];
    }

    public function testPasswortWirdGehashtGespeichert(): void
    {
        $jobsuchender = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT)->jobsuchender;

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
            $container->get(Bestaetigung::class),
        );
    }

    public function testOhneKonfiguriertesSetupTokenWirdKeinsVerlangt(): void
    {
        self::assertFalse($this->registrierung()->verlangtSetupToken());

        $jobsuchender = $this->registrierung()->registrieren('erste@example.org', self::PASSWORT)->jobsuchender;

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
        $jobsuchender = $this->registrierungMitSetupToken('geheim')->registrieren('erste@example.org', self::PASSWORT, 'geheim')->jobsuchender;

        self::assertTrue($jobsuchender->istAdmin());
        self::assertFalse($this->registrierung()->istOffen());
    }

    public function testAbDemZweitenNutzerSpieltDasSetupTokenKeineRolle(): void
    {
        $registrierung = $this->registrierungMitSetupToken('geheim');
        $registrierung->registrieren('erste@example.org', self::PASSWORT, 'geheim');
        $registrierung->oeffnen();

        self::assertFalse($registrierung->verlangtSetupToken());
        $zweiter = $registrierung->registrieren('zweite@example.org', self::PASSWORT)->jobsuchender;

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

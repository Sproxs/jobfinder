<?php

declare(strict_types=1);

namespace App\Tests\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Message\PasswortMailSenden;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Service\Konto\PasswortZuruecksetzung;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\PasswortMailsVerschicken;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Link „Passwort zurücksetzen“ (Konzept § 4.1, ADR 0007 E3): zufälliges Token, nur gehasht gespeichert, 1 Stunde
 * gültig, einmal nutzbar; ein neuer Link macht ältere ungültig.
 */
final class PasswortZuruecksetzungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use AsyncNachrichten;
    use PasswortMailsVerschicken;
    use ClockSensitiveTrait;

    private const string NEUES_PASSWORT = 'das-neue-passwort';

    protected function setUp(): void
    {
        self::mockTime('2026-12-12 10:00:00');
    }

    private function zuruecksetzung(): PasswortZuruecksetzung
    {
        return self::getContainer()->get(PasswortZuruecksetzung::class);
    }

    private function links(): KontoLinkRepository
    {
        return self::getContainer()->get(KontoLinkRepository::class);
    }

    private function passwortGilt(string $email, string $passwort): bool
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($jobsuchender, $passwort);
    }

    public function testAnfrageStelltEinenLinkAusUndDerWorkerVerschicktDieMail(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->zuruecksetzung()->anfragen(' Nutzer@Example.org ');

        // Die Message trägt nur die ID des Links; vor dem Worker gibt es weder Mail noch Token.
        $links = $this->links()->findAll();
        self::assertCount(1, $links);
        self::assertSame(KontoLinkZweck::PasswortZuruecksetzen, $links[0]->getZweck());
        self::assertNull($links[0]->getPasswortHash());
        self::assertEquals(new \DateTimeImmutable('2026-12-12 11:00:00'), $links[0]->getGueltigBis());
        $nachrichten = $this->asyncNachrichten(PasswortMailSenden::class);
        self::assertCount(1, $nachrichten);
        self::assertSame($links[0]->getId(), $nachrichten[0]->kontoLinkId);
        self::assertEmailCount(0);

        $token = $this->tokenAusPasswortMail();

        self::assertEmailCount(1);
        self::assertQueuedEmailCount(0);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertEmailAddressContains($mail, 'To', 'nutzer@example.org');
        self::assertEmailTextBodyContains($mail, '1 Stunde');
        self::assertEmailTextBodyContains($mail, '11:00');
        // 32 zufällige Bytes als base64url
        self::assertSame(43, \strlen($token));
    }

    public function testInDerDatenbankStehtNurDerHashDesTokens(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');

        $token = $this->tokenAusPasswortMail();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $link = $this->links()->findAll()[0];
        self::assertSame(KontoLink::hashFuer($token), $link->getTokenHash());
        $verbindung = $entityManager->getConnection();
        $alles = json_encode([
            $verbindung->fetchAllAssociative('SELECT * FROM konto_link'),
            $verbindung->fetchAllAssociative('SELECT * FROM messenger_messages'),
        ]);
        self::assertIsString($alles);
        self::assertStringNotContainsString($token, $alles);
    }

    public function testZweiAnfragenErgebenVerschiedeneTokens(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $erstes = $this->tokenAusPasswortMail();
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $zweites = $this->tokenAusPasswortMail();

        self::assertNotSame($erstes, $zweites);
    }

    public function testOhneKontoGibtEsWederLinkNochMail(): void
    {
        $this->zuruecksetzung()->anfragen('niemand@example.org');

        self::assertSame(0, $this->links()->count());
        self::assertSame(0, $this->passwortMailsVerschicken());
        self::assertEmailCount(0);
    }

    /** Ein unbestätigtes Konto hat noch kein Passwort; es gilt erst das aus dem Bestätigungslink. */
    public function testUnbestaetigtesKontoBekommtKeinenLink(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Jobsuchender('neu@example.org', new \DateTimeImmutable('2026-12-12 09:00:00')));
        $entityManager->flush();

        $this->zuruecksetzung()->anfragen('neu@example.org');

        self::assertSame(0, $this->links()->count());
        self::assertSame(0, $this->passwortMailsVerschicken());
    }

    public function testEinloesenSetztDasNeuePasswort(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $token = $this->tokenAusPasswortMail();

        self::assertTrue($this->zuruecksetzung()->istEinloesbar($token));
        self::assertTrue($this->zuruecksetzung()->einloesen($token, self::NEUES_PASSWORT));

        self::assertTrue($this->passwortGilt('nutzer@example.org', self::NEUES_PASSWORT));
        self::assertFalse($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    /** Der Abruf des Links (auch durch den Link-Scanner eines Postfachs) verbraucht ihn nicht. */
    public function testPruefenVerbrauchtDenLinkNicht(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $token = $this->tokenAusPasswortMail();

        self::assertTrue($this->zuruecksetzung()->istEinloesbar($token));
        self::assertTrue($this->zuruecksetzung()->istEinloesbar($token));
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testEinLinkIstNurEinmalNutzbar(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $token = $this->tokenAusPasswortMail();
        self::assertTrue($this->zuruecksetzung()->einloesen($token, self::NEUES_PASSWORT));

        self::assertFalse($this->zuruecksetzung()->istEinloesbar($token));
        self::assertFalse($this->zuruecksetzung()->einloesen($token, 'noch-ein-anderes-passwort'));

        self::assertTrue($this->passwortGilt('nutzer@example.org', self::NEUES_PASSWORT));
    }

    public function testEinLinkGiltEineStunde(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $token = $this->tokenAusPasswortMail();

        self::mockTime('2026-12-12 10:59:59');
        self::assertTrue($this->zuruecksetzung()->istEinloesbar($token));

        self::mockTime('2026-12-12 11:00:00');
        self::assertFalse($this->zuruecksetzung()->istEinloesbar($token));
        self::assertFalse($this->zuruecksetzung()->einloesen($token, self::NEUES_PASSWORT));
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testEinNeuerLinkMachtAeltereUngueltig(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $alt = $this->tokenAusPasswortMail();

        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $neu = $this->tokenAusPasswortMail();

        self::assertFalse($this->zuruecksetzung()->istEinloesbar($alt));
        self::assertFalse($this->zuruecksetzung()->einloesen($alt, self::NEUES_PASSWORT));
        self::assertTrue($this->zuruecksetzung()->einloesen($neu, self::NEUES_PASSWORT));
        self::assertSame(1, $this->links()->count());
    }

    /** Der Link eines anderen Kontos bleibt gültig, wenn jemand einen neuen anfragt. */
    public function testEinNeuerLinkLaesstLinksAndererKontenGueltig(): void
    {
        $this->jobsuchendenAnlegen('eins@example.org');
        $this->jobsuchendenAnlegen('zwei@example.org');
        $this->zuruecksetzung()->anfragen('eins@example.org');
        $eins = $this->tokenAusPasswortMail();

        $this->zuruecksetzung()->anfragen('zwei@example.org');
        $this->tokenAusPasswortMail();

        self::assertTrue($this->zuruecksetzung()->istEinloesbar($eins));
    }

    /** Ein Bestätigungslink lässt sich nicht als Link zum Zurücksetzen einlösen. */
    public function testTokenEinesAnderenZwecksGiltNicht(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $jetzt = new \DateTimeImmutable('2026-12-12 10:00:00');
        $entityManager->persist(new KontoLink($jobsuchender, KontoLinkZweck::Bestaetigen, KontoLink::hashFuer('fremdes-token'), $jetzt, $jetzt->modify('+48 hours'), 'hash'));
        $entityManager->flush();

        self::assertFalse($this->zuruecksetzung()->istEinloesbar('fremdes-token'));
        self::assertFalse($this->zuruecksetzung()->einloesen('fremdes-token', self::NEUES_PASSWORT));
    }

    /** Wird der Link ersetzt, bevor der Worker die Mail erzeugt, geht für den alten keine Mail mehr raus. */
    public function testFuerEinenErsetztenLinkGehtKeineMailRaus(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');

        self::assertSame(2, $this->passwortMailsVerschicken());

        self::assertEmailCount(1);
    }

    public function testPasswortAendernMachtOffeneLinksUngueltig(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->zuruecksetzung()->anfragen('nutzer@example.org');
        $token = $this->tokenAusPasswortMail();

        $this->zuruecksetzung()->linksVerwerfen($jobsuchender);

        self::assertFalse($this->zuruecksetzung()->istEinloesbar($token));
    }
}

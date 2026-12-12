<?php

declare(strict_types=1);

namespace App\Tests\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Repository\KontoLinkRepository;
use App\Service\Konto\Bestaetigung;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Bestätigungslink (Konzept § 4.1, ADR 0007 E2 und B3): zufälliges Token, nur gehasht gespeichert, 48 Stunden
 * gültig, einmal nutzbar; es gilt das Passwort der Registrierung, deren Link geklickt wird.
 */
final class BestaetigungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string PASSWORT = 'ein-langes-passwort';

    protected function setUp(): void
    {
        self::mockTime('2026-12-12 10:00:00');
    }

    private function bestaetigung(): Bestaetigung
    {
        return self::getContainer()->get(Bestaetigung::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function unbestaetigt(string $email = 'neu@example.org'): Jobsuchender
    {
        $jobsuchender = new Jobsuchender($email, new \DateTimeImmutable('2026-12-12 10:00:00'));
        $this->entityManager()->persist($jobsuchender);
        $this->entityManager()->flush();

        return $jobsuchender;
    }

    private function hash(Jobsuchender $jobsuchender, string $passwort = self::PASSWORT): string
    {
        return self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($jobsuchender, $passwort);
    }

    /**
     * Stellt einen Link aus und liefert das Token aus der Mail.
     */
    private function ausstellen(Jobsuchender $jobsuchender, string $passwort = self::PASSWORT): string
    {
        $vorher = \count(self::getMailerMessages());
        $this->bestaetigung()->linkAusstellen($jobsuchender, $this->hash($jobsuchender, $passwort));
        $this->entityManager()->flush();

        return $this->tokenAusMail($vorher);
    }

    private function tokenAusMail(int $index): string
    {
        $mail = self::getMailerMessages()[$index] ?? null;
        self::assertInstanceOf(Email::class, $mail, 'Es wurde keine Mail verschickt.');
        if (1 !== preg_match('#/registrieren/bestaetigen/([A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer)) {
            self::fail('Kein Bestätigungslink in der Mail.');
        }

        return $treffer[1];
    }

    /**
     * @return list<KontoLink>
     */
    private function links(): array
    {
        return self::getContainer()->get(KontoLinkRepository::class)->findBy([], ['id' => 'ASC']);
    }

    public function testTokenIstZufaelligUndStehtNurGehashtInDerDatenbank(): void
    {
        $jobsuchender = $this->unbestaetigt();

        $token = $this->ausstellen($jobsuchender);

        self::assertGreaterThanOrEqual(43, \strlen($token), 'mindestens 32 zufällige Bytes');
        $links = $this->links();
        self::assertCount(1, $links);
        self::assertSame(KontoLinkZweck::Bestaetigen, $links[0]->getZweck());
        self::assertSame(hash('sha256', $token), $links[0]->getTokenHash());
        self::assertNotSame($token, $links[0]->getTokenHash());
        self::assertSame('2026-12-14 10:00:00', $links[0]->getGueltigBis()->format('Y-m-d H:i:s'));

        $zeilen = $this->entityManager()->getConnection()->fetchAllAssociative('SELECT * FROM konto_link');
        self::assertStringNotContainsString($token, (string) json_encode($zeilen));
        self::assertNotSame($this->ausstellen($this->unbestaetigt('andere@example.org')), $token);
    }

    public function testMailGehtAnDieAdresseDesKontosMitLinkUndFrist(): void
    {
        $jobsuchender = $this->unbestaetigt('neu@example.org');

        $this->ausstellen($jobsuchender);

        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'neu@example.org');
        self::assertEmailAddressContains($mail, 'From', 'jobfinder@example.org');
        self::assertEmailSubjectContains($mail, 'bestätigen');
        self::assertEmailTextBodyContains($mail, 'http://localhost:8080/registrieren/bestaetigen/');
        self::assertEmailTextBodyContains($mail, '48 Stunden');
    }

    public function testEinloesenBestaetigtDasKontoMitDemPasswortDesLinks(): void
    {
        $jobsuchender = $this->unbestaetigt();
        self::assertFalse($jobsuchender->istBestaetigt());
        self::assertSame('', $jobsuchender->getPassword(), 'Das Passwort gilt erst mit dem Klick.');
        $token = $this->ausstellen($jobsuchender);

        self::mockTime('2026-12-13 08:00:00');
        self::assertTrue($this->bestaetigung()->einloesen($token));

        $this->entityManager()->clear();
        $gespeichert = $this->entityManager()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($gespeichert);
        self::assertTrue($gespeichert->istBestaetigt());
        self::assertSame('2026-12-13 08:00:00', $gespeichert->getBestaetigtAm()?->format('Y-m-d H:i:s'));
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($gespeichert, self::PASSWORT));
        self::assertSame('2026-12-13 08:00:00', $this->links()[0]->getEingeloestAm()?->format('Y-m-d H:i:s'));
    }

    public function testLinkIstNurEinmalNutzbar(): void
    {
        $token = $this->ausstellen($this->unbestaetigt());

        self::assertTrue($this->bestaetigung()->einloesen($token));
        self::assertFalse($this->bestaetigung()->einloesen($token));
    }

    public function testLinkGilt48Stunden(): void
    {
        $spaet = $this->ausstellen($this->unbestaetigt('spaet@example.org'));
        $knapp = $this->ausstellen($this->unbestaetigt('knapp@example.org'));

        self::mockTime('2026-12-14 09:59:59');
        self::assertTrue($this->bestaetigung()->einloesen($knapp));

        self::mockTime('2026-12-14 10:00:00');
        self::assertFalse($this->bestaetigung()->einloesen($spaet));
        self::assertFalse($this->links()[0]->getJobsuchender()->istBestaetigt());
    }

    public function testUnbekanntesTokenLoestNichtsEin(): void
    {
        $jobsuchender = $this->unbestaetigt();
        $this->ausstellen($jobsuchender);

        self::assertFalse($this->bestaetigung()->einloesen('gibt-es-nicht'));
        self::assertFalse($this->bestaetigung()->einloesen(''));
        self::assertFalse($jobsuchender->istBestaetigt());
    }

    /** B3: Jede neue Registrierung macht ältere Links ungültig; es gilt das Passwort des geklickten Links. */
    public function testNeuerLinkMachtAeltereUngueltig(): void
    {
        $jobsuchender = $this->unbestaetigt();
        $alt = $this->ausstellen($jobsuchender, 'passwort-des-ersten-links');
        $neu = $this->ausstellen($jobsuchender, 'passwort-des-zweiten-links');

        self::assertFalse($this->bestaetigung()->einloesen($alt));
        self::assertFalse($jobsuchender->istBestaetigt());

        self::assertTrue($this->bestaetigung()->einloesen($neu));
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($jobsuchender, 'passwort-des-zweiten-links'));
        self::assertFalse($hasher->isPasswordValid($jobsuchender, 'passwort-des-ersten-links'));
    }

    /** „Richtig“ ist beim unbestätigten Konto das Passwort des neuesten gültigen Links (PO 11.12.2026). */
    public function testPasswortPasstNurZumNeuestenGueltigenLink(): void
    {
        $jobsuchender = $this->unbestaetigt();
        self::assertFalse($this->bestaetigung()->passwortPasst($jobsuchender, self::PASSWORT), 'ohne Link');

        $this->ausstellen($jobsuchender, 'passwort-des-ersten-links');
        $this->ausstellen($jobsuchender, 'passwort-des-zweiten-links');

        self::assertTrue($this->bestaetigung()->passwortPasst($jobsuchender, 'passwort-des-zweiten-links'));
        self::assertFalse($this->bestaetigung()->passwortPasst($jobsuchender, 'passwort-des-ersten-links'));
        self::assertFalse($this->bestaetigung()->passwortPasst($jobsuchender, ''));

        self::mockTime('2026-12-14 10:00:00');
        self::assertFalse($this->bestaetigung()->passwortPasst($jobsuchender, 'passwort-des-zweiten-links'), 'Link abgelaufen');
    }

    /** „Mail erneut senden“ übernimmt den Hash des neuesten gültigen Links und macht ihn ungültig. */
    public function testErneutSendenUebernimmtDasPasswortUndMachtDenAltenLinkUngueltig(): void
    {
        $jobsuchender = $this->unbestaetigt();
        $alt = $this->ausstellen($jobsuchender);

        self::mockTime('2026-12-13 10:00:00');
        self::assertTrue($this->bestaetigung()->erneutSenden($jobsuchender));
        $neu = $this->tokenAusMail(1);

        self::assertNotSame($alt, $neu);
        self::assertCount(1, $this->links());
        self::assertSame('2026-12-15 10:00:00', $this->links()[0]->getGueltigBis()->format('Y-m-d H:i:s'));
        self::assertFalse($this->bestaetigung()->einloesen($alt));
        self::assertTrue($this->bestaetigung()->einloesen($neu));
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($jobsuchender, self::PASSWORT));
    }

    public function testErneutSendenOhneGueltigenLinkOderMitBestaetigtemKontoSchicktNichts(): void
    {
        $ohneLink = $this->unbestaetigt('ohne@example.org');
        self::assertFalse($this->bestaetigung()->erneutSenden($ohneLink));

        $abgelaufen = $this->unbestaetigt('abgelaufen@example.org');
        $bestaetigt = $this->unbestaetigt('bestaetigt@example.org');
        $this->ausstellen($abgelaufen);
        self::assertTrue($this->bestaetigung()->einloesen($this->ausstellen($bestaetigt)));

        self::assertFalse($this->bestaetigung()->erneutSenden($bestaetigt));
        self::mockTime('2026-12-14 10:00:00');
        self::assertFalse($this->bestaetigung()->erneutSenden($abgelaufen));

        self::assertCount(2, self::getMailerMessages());
    }
}

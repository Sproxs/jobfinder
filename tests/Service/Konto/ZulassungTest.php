<?php

declare(strict_types=1);

namespace App\Tests\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\KontoLink;
use App\Entity\Suchprofil;
use App\Message\FaelligeKontenLoeschen;
use App\Message\NeuesSichten;
use App\MessageHandler\FaelligeKontenLoeschenMessageHandler;
use App\Repository\JobsuchenderRepository;
use App\Service\Konto\Bestaetigung;
use App\Service\Konto\Mailversand;
use App\Service\Konto\Zulassung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AsyncNachrichten;
use App\Tests\BestaetigungsmailsVerschicken;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Zulassung neuer Konten durch den Admin (#198, ADR 0009): wartend nach der Bestätigung, Mail an die Admins, zulassen,
 * ablehnen, Zulassungsfrist von 30 Tagen und Erinnerung 7 Tage vorher.
 */
final class ZulassungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use AsyncNachrichten;
    use BestaetigungsmailsVerschicken;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-14 10:00:00';

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->jobsuchendenAnlegen('zweitadmin@example.org', istAdmin: true);
    }

    public function testDerSchalterIstOhneEinstellungAnUndLaesstSichUmschalten(): void
    {
        $zulassung = $this->zulassung();
        self::assertTrue($zulassung->istPflicht());

        $zulassung->pflichtSchalten(false);
        self::assertFalse($zulassung->istPflicht());

        $zulassung->pflichtSchalten(true);
        self::assertTrue($zulassung->istPflicht());
    }

    public function testMitPflichtWartetEinKontoNachDerBestaetigungUndDieAdminsBekommenEineMail(): void
    {
        $anna = $this->registrierenUndBestaetigen('anna@example.org');

        self::assertTrue($anna->istWartend());
        $mails = $this->mailsAnAdmins();
        self::assertCount(2, $mails, 'Jeder Admin bekommt eine eigene Mail.');
        self::assertSame(['admin@example.org', 'zweitadmin@example.org'], array_map(static fn (Email $m): string => $m->getTo()[0]->getAddress(), $mails));
        self::assertSame('Jobfinder: Neues Konto wartet auf Zulassung', $mails[0]->getSubject());
        self::assertStringContainsString('anna@example.org', (string) $mails[0]->getTextBody());
        self::assertStringContainsString('http://localhost:8080/konten#warten-auf-zulassung', (string) $mails[0]->getTextBody());
    }

    public function testWartetSchonEinKontoGehtKeineWeitereMailAnDieAdmins(): void
    {
        $this->registrierenUndBestaetigen('anna@example.org');
        $this->registrierenUndBestaetigen('bert@example.org');

        self::assertCount(2, $this->mailsAnAdmins());

        // Sind alle abgearbeitet, gibt es beim nächsten wartenden Konto wieder eine Mail.
        $this->zulassung()->zulassen($this->id('anna@example.org'));
        $this->zulassung()->ablehnen($this->id('bert@example.org'));
        $this->registrierenUndBestaetigen('carl@example.org');
        self::assertCount(4, $this->mailsAnAdmins());
    }

    public function testAdminsInDerLoeschfristBekommenKeineMail(): void
    {
        $zweitadmin = $this->geladen('zweitadmin@example.org');
        $zweitadmin->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $this->registrierenUndBestaetigen('anna@example.org');

        self::assertSame(['admin@example.org'], array_map(static fn (Email $m): string => $m->getTo()[0]->getAddress(), $this->mailsAnAdmins()));
    }

    public function testOhnePflichtIstEinKontoMitDerBestaetigungZugelassenUndWartendeBleibenWartend(): void
    {
        $this->registrierenUndBestaetigen('anna@example.org');
        $this->zulassung()->pflichtSchalten(false);

        $bert = $this->registrierenUndBestaetigen('bert@example.org');

        self::assertTrue($bert->istZugelassen());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $bert->getZugelassenAm());
        self::assertTrue($this->geladen('anna@example.org')->istWartend(), 'Umschalten ändert wartende Konten nicht.');

        // Wieder an: bestehende zugelassene Konten bleiben zugelassen.
        $this->zulassung()->pflichtSchalten(true);
        self::assertTrue($this->geladen('bert@example.org')->istZugelassen());
    }

    public function testZulassenSetztZugelassenAmSchicktEineMailUndHoltDasSichtenNach(): void
    {
        $this->registrierenUndBestaetigen('anna@example.org');
        self::mockTime(new \DateTimeImmutable('2026-12-15 09:00:00'));

        $ergebnis = $this->zulassung()->zulassen($this->id('anna@example.org'));

        self::assertNotNull($ergebnis);
        self::assertSame('anna@example.org', $ergebnis->email);
        self::assertTrue($ergebnis->mailVerschickt);
        self::assertEquals(new \DateTimeImmutable('2026-12-15 09:00:00'), $this->geladen('anna@example.org')->getZugelassenAm());
        $mail = $this->letzteMailAn('anna@example.org');
        self::assertSame('Jobfinder: Dein Konto ist zugelassen', $mail->getSubject());
        self::assertStringContainsString('http://localhost:8080/', (string) $mail->getTextBody());
        self::assertSame([$this->id('anna@example.org')], array_map(static fn (NeuesSichten $n): int => $n->jobsuchenderId, $this->asyncNachrichten(NeuesSichten::class)));

        // Ein zweites Mal gibt es nichts zuzulassen.
        self::assertNull($this->zulassung()->zulassen($this->id('anna@example.org')));
    }

    public function testNurWartendeKontenAusserhalbDerLoeschfristLassenSichZulassenOderAblehnen(): void
    {
        $zugelassen = $this->jobsuchendenAnlegen('bert@example.org');
        $wartendInDerLoeschfrist = $this->jobsuchendenAnlegen('carl@example.org', zugelassen: false);
        $wartendInDerLoeschfrist->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $unbestaetigt = new Jobsuchender('dora@example.org', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($unbestaetigt);
        $this->em()->flush();

        foreach ([$zugelassen, $wartendInDerLoeschfrist, $unbestaetigt] as $konto) {
            $id = (int) $konto->getId();
            self::assertNull($this->zulassung()->zulassen($id));
            self::assertNull($this->zulassung()->ablehnen($id));
        }
        self::assertNull($this->zulassung()->zulassen(999999));
        self::assertSame(5, $this->em()->getRepository(Jobsuchender::class)->count([]));
    }

    public function testAblehnenLoeschtSofortEndgueltigUndSchicktEineKurzeMail(): void
    {
        $anna = $this->registrierenUndBestaetigen('anna@example.org');
        $this->em()->persist(new Kandidatenprofil($anna, 'PHP seit 2019', 'Remote', new \DateTimeImmutable(self::JETZT)));
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'PHP';
        $angaben->aktiv = true;
        $angaben->keywords = ['PHP'];
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($anna, new \DateTimeImmutable(self::JETZT));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($suchprofil);
        $this->em()->flush();
        $id = (int) $anna->getId();

        $ergebnis = $this->zulassung()->ablehnen($id);

        self::assertNotNull($ergebnis);
        self::assertTrue($ergebnis->mailVerschickt);
        self::assertNull($this->em()->find(Jobsuchender::class, $id));
        self::assertSame(0, $this->em()->getRepository(Kandidatenprofil::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(Suchprofil::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(KontoLink::class)->count([]));
        $mail = $this->letzteMailAn('anna@example.org');
        self::assertSame('Jobfinder: Dein Konto wurde nicht zugelassen', $mail->getSubject());
        self::assertStringNotContainsString('http', (string) $mail->getTextBody());

        // Die Adresse ist wieder frei.
        self::assertTrue($this->registrierenUndBestaetigen('anna@example.org')->istWartend());
    }

    public function testOhneMailversandLassenSichKontenZulassenUndAblehnenOhneMail(): void
    {
        $this->registrierenUndBestaetigen('anna@example.org');
        $this->registrierenUndBestaetigen('bert@example.org');
        // Das Bestätigen hat den Mailversand schon geladen; die Attrappe geht nur in einen frischen Container.
        self::ensureKernelShutdown();
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(eingerichtet: false));

        $zugelassen = $this->zulassung()->zulassen($this->id('anna@example.org'));
        $abgelehnt = $this->zulassung()->ablehnen($this->id('bert@example.org'));

        self::assertNotNull($zugelassen);
        self::assertFalse($zugelassen->mailVerschickt);
        self::assertNotNull($abgelehnt);
        self::assertFalse($abgelehnt->mailVerschickt);
        self::assertCount(0, self::getMailerEvents());
        self::assertTrue($this->geladen('anna@example.org')->istZugelassen());
        self::assertNull(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('bert@example.org'));
    }

    public function testDerTaeglicheTaskLoeschtWartendeKonten30TageNachDerBestaetigung(): void
    {
        $this->registrierenUndBestaetigen('anna@example.org');
        self::mockTime(new \DateTimeImmutable('2026-12-15 10:00:00'));
        $this->registrierenUndBestaetigen('bert@example.org');
        $this->jobsuchendenAnlegen('carl@example.org');

        self::mockTime(new \DateTimeImmutable('2027-01-13 09:59:59'));
        $this->taeglicherTask();
        self::assertNotNull($this->repository()->findeMitEmail('anna@example.org'), 'Vor Ablauf der 30 Tage bleibt das Konto.');

        self::mockTime(new \DateTimeImmutable('2027-01-13 10:00:00'));
        $this->taeglicherTask();

        self::assertNull($this->repository()->findeMitEmail('anna@example.org'));
        self::assertNotNull($this->repository()->findeMitEmail('bert@example.org'));
        self::assertNotNull($this->repository()->findeMitEmail('carl@example.org'), 'Zugelassene Konten verfallen nicht.');
        $abgelehnt = $this->mailsMitBetreff('Jobfinder: Dein Konto wurde nicht zugelassen');
        self::assertCount(1, $abgelehnt, 'Dieselbe Mail wie beim Ablehnen.');
        self::assertSame('anna@example.org', $abgelehnt[0]->getTo()[0]->getAddress());
    }

    public function testDieAdminsWerden7TageVorDemEndeDerFristEinmalErinnert(): void
    {
        $this->registrierenUndBestaetigen('anna@example.org');
        self::mockTime(new \DateTimeImmutable('2026-12-14 12:00:00'));
        $this->registrierenUndBestaetigen('bert@example.org');
        self::mockTime(new \DateTimeImmutable('2026-12-20 10:00:00'));
        $this->registrierenUndBestaetigen('carl@example.org');

        // Ein dritter Admin ist in der Löschfrist und bekommt keine Erinnerung.
        $drittadmin = $this->jobsuchendenAnlegen('drittadmin@example.org', istAdmin: true);
        $drittadmin->loeschungBeantragen(new \DateTimeImmutable('2027-01-05 10:00:00'));
        $this->em()->flush();

        // 2027-01-06 10:00: Anna verfällt in 7 Tagen, Bert in 7 Tagen und 2 Stunden, Carl später.
        self::mockTime(new \DateTimeImmutable('2027-01-06 10:00:00'));
        $this->taeglicherTask();

        $erinnerungen = $this->erinnerungen();
        self::assertCount(2, $erinnerungen, 'Eine Sammelmail je Admin.');
        self::assertSame(['admin@example.org', 'zweitadmin@example.org'], array_map(static fn (Email $m): string => $m->getTo()[0]->getAddress(), $erinnerungen), 'Nur Admins außerhalb der Löschfrist.');
        $text = (string) $erinnerungen[0]->getTextBody();
        self::assertStringContainsString('anna@example.org: gelöscht am 13.01.2027 ab 10:00 Uhr', $text);
        self::assertStringNotContainsString('bert@example.org', $text);
        self::assertStringNotContainsString('carl@example.org', $text);

        // Am selben Tag keine zweite Sammelmail, auch wenn inzwischen Bert in die Erinnerung fällt.
        self::mockTime(new \DateTimeImmutable('2027-01-06 13:00:00'));
        $this->taeglicherTask();
        self::assertCount(2, $this->erinnerungen());

        // Am nächsten Tag nur Bert, nicht noch einmal Anna.
        self::mockTime(new \DateTimeImmutable('2027-01-07 10:00:00'));
        $this->taeglicherTask();
        $erinnerungen = $this->erinnerungen();
        self::assertCount(4, $erinnerungen);
        $text = (string) $erinnerungen[3]->getTextBody();
        self::assertStringContainsString('bert@example.org', $text);
        self::assertStringNotContainsString('anna@example.org', $text);

        // Danach keine weitere Erinnerung, solange kein neues Konto in die 7 Tage kommt.
        self::mockTime(new \DateTimeImmutable('2027-01-08 10:00:00'));
        $this->taeglicherTask();
        self::assertCount(4, $this->erinnerungen());
    }

    private function zulassung(): Zulassung
    {
        return self::getContainer()->get(Zulassung::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function repository(): JobsuchenderRepository
    {
        $this->em()->clear();

        return self::getContainer()->get(JobsuchenderRepository::class);
    }

    private function geladen(string $email): Jobsuchender
    {
        $jobsuchender = $this->repository()->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return $jobsuchender;
    }

    private function id(string $email): int
    {
        return (int) $this->geladen($email)->getId();
    }

    private function taeglicherTask(): void
    {
        self::getContainer()->get(FaelligeKontenLoeschenMessageHandler::class)(new FaelligeKontenLoeschen());
    }

    /**
     * Registriert ein Konto wie über die Seite, lässt den Worker die Bestätigungsmail schicken und klickt den Knopf.
     */
    private function registrierenUndBestaetigen(string $email): Jobsuchender
    {
        $jobsuchender = new Jobsuchender($email, self::getContainer()->get(\Psr\Clock\ClockInterface::class)->now());
        $this->em()->persist($jobsuchender);
        $this->em()->flush();
        $hash = self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($jobsuchender, self::TEST_PASSWORT);
        self::getContainer()->get(Bestaetigung::class)->linkAusstellen($jobsuchender, $hash);
        $this->bestaetigungsmailsVerschicken();
        $mail = $this->letzteMailAn($email);
        self::assertSame('Jobfinder: Bitte E-Mail-Adresse bestätigen', $mail->getSubject());
        if (1 !== preg_match('#/bestaetigen/([A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer)) {
            self::fail('Die Bestätigungsmail enthält keinen Link.');
        }
        self::assertTrue(self::getContainer()->get(Bestaetigung::class)->einloesen($treffer[1]));

        return $this->geladen($email);
    }

    /**
     * @return list<Email>
     */
    private function mailsAnAdmins(): array
    {
        return $this->mailsMitBetreff('Jobfinder: Neues Konto wartet auf Zulassung');
    }

    /**
     * @return list<Email>
     */
    private function erinnerungen(): array
    {
        return $this->mailsMitBetreff('Jobfinder: Wartende Konten werden bald gelöscht');
    }

    /**
     * Mails mit diesem Betreff, die in den Transport `async` gingen (also über den Worker). Liest die Ereignisse
     * statt getMailerMessages(): Das blendet eingereihte Mails aus, wenn danach im selben Prozess eine andere Mail
     * direkt verschickt wurde (hier die Bestätigungsmail im nachgestellten Worker).
     *
     * @return list<Email>
     */
    private function mailsMitBetreff(string $betreff): array
    {
        $mails = [];
        foreach (self::getMailerEvents() as $ereignis) {
            $mail = $ereignis->getMessage();
            if ($ereignis->isQueued() && $mail instanceof Email && $betreff === $mail->getSubject()) {
                $mails[] = $mail;
            }
        }

        return $mails;
    }

    private function letzteMailAn(string $email): Email
    {
        $mails = array_values(array_filter(
            self::getMailerMessages(),
            static fn ($mail): bool => $mail instanceof Email && $email === $mail->getTo()[0]->getAddress(),
        ));
        $mail = end($mails);
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
    }
}

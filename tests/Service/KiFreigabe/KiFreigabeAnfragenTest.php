<?php

declare(strict_types=1);

namespace App\Tests\Service\KiFreigabe;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeAnfrage;
use App\Entity\KiFreigabeStand;
use App\Entity\KiFunktion;
use App\Repository\KiFreigabeAnfrageRepository;
use App\Repository\KiFreigabeRepository;
use App\Service\KiFreigabe\KiFreigabeAnfragen;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\KiFreigabe\KiFreigabeSchaltung;
use App\Service\Konto\Kontoloeschung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

/**
 * Anfragen der KI-Freigabe (#197, ADR 0008): wer anfragen darf, Freigeben einer Anfrage ohne Zustimmungsschritt,
 * Ablehnen mit 30 Tagen Sperre, Zurückziehen, Erledigen durch einen gültigen eigenen Key und die endgültige Löschung.
 */
final class KiFreigabeAnfragenTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-14 10:00:00';

    private Jobsuchender $admin;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($this->admin);
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testOhneKeyUndOhneFreigabeLaesstSichAnfragenOhneMail(): void
    {
        $stand = $this->anfragen()->stand($this->anna);
        self::assertNotNull($stand);
        self::assertTrue($stand->kannAnfragen);
        self::assertNull($stand->anfrage);

        self::assertTrue($this->anfragen()->anfragen($this->anna));

        self::assertCount(0, self::getMailerMessages(), 'keine Mail bei einer neuen Anfrage');
        $anfrage = $this->anfrage($this->anna);
        self::assertTrue($anfrage->istOffen());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anfrage->getAngefragtAm());
        $stand = $this->anfragen()->stand($this->anna);
        self::assertNotNull($stand);
        self::assertFalse($stand->kannAnfragen, 'eine offene Anfrage genügt');
        self::assertFalse($this->anfragen()->anfragen($this->anna));
    }

    public function testMitGueltigemEigenemKeyGibtEsKeineAnfrage(): void
    {
        $this->apiKeyHinterlegen($this->anna);

        self::assertNull($this->anfragen()->stand($this->anna));
        self::assertFalse($this->anfragen()->anfragen($this->anna));
        self::assertNull($this->anfrageOderNull($this->anna));
    }

    public function testMitUngueltigemEigenemKeyLaesstSichAnfragen(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->apiKeyAlsUngueltigMarkieren($this->anna, new \DateTimeImmutable('2026-12-13 10:00:00'));

        self::assertTrue($this->anfragen()->anfragen($this->anna));
    }

    /**
     * Ein wartendes Konto (#198) fragt erst nach der Zulassung an; bis dahin zeigt die Kontenliste es nicht.
     */
    public function testEinWartendesKontoKannNichtAnfragen(): void
    {
        $wartend = $this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false);

        self::assertNull($this->anfragen()->stand($wartend));
        self::assertFalse($this->anfragen()->anfragen($wartend));
        self::assertNull($this->anfrageOderNull($wartend));
    }

    public function testMitFreigabeGibtEsKeineAnfrageAuchVorDerZustimmung(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->anna, KiFunktion::cases(), 20);

        self::assertNull($this->anfragen()->stand($this->anna));
        self::assertFalse($this->anfragen()->anfragen($this->anna));
    }

    public function testNachDemAusschaltenDurchDenAdminLaesstSichWiederAnfragen(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->anna, KiFunktion::cases(), 20);
        $this->kiFreigaben()->schalten($this->admin, $this->anna, [], 20);

        self::assertTrue($this->anfragen()->anfragen($this->anna));
    }

    public function testGibtDerAdminEineAnfrageFreiIstSieSofortAktivUndDieMailOhneZustimmungsschritt(): void
    {
        $this->anfragen()->anfragen($this->anna);

        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->anna, KiFunktion::cases(), 25);

        self::assertSame(KiFreigabeSchaltung::ERTEILT, $schaltung->art);
        self::assertTrue($schaltung->angefragt);
        self::assertTrue($schaltung->mailVerschickt);
        $this->entityManager()->clear();
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna);
        self::assertNotNull($freigabe);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $freigabe->zugestimmtAmFuer(KiFunktion::Bewerten));
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $freigabe->zugestimmtAmFuer(KiFunktion::Vorausfuellen));
        self::assertSame(KiFreigabeStand::Aktiv, $this->kiFreigaben()->stand($freigabe));
        self::assertNull($this->anfrageOderNull($this->anna), 'die Anfrage ist erledigt');

        $mails = self::getMailerMessages();
        self::assertCount(1, $mails);
        self::assertInstanceOf(Email::class, $mails[0]);
        self::assertSame('Jobfinder: KI über den Betreiber freigegeben', $mails[0]->getSubject());
        $text = (string) $mails[0]->getTextBody();
        self::assertStringContainsString('bis zu 25 LLM-Calls pro Tag', $text);
        self::assertStringContainsString('auf deine Anfrage', $text);
        self::assertStringContainsString('wirkt sofort', $text);
        self::assertStringNotContainsString('wenn du in den Einstellungen zustimmst', $text, 'kein Zustimmungsschritt');
        self::assertStringContainsString('/einstellungen#ki-freigabe', $text);
    }

    public function testOhneAnfrageBleibtEsBeimZustimmungsschritt(): void
    {
        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->anna, KiFunktion::cases(), 25);

        self::assertFalse($schaltung->angefragt);
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna);
        self::assertNotNull($freigabe);
        self::assertSame(KiFunktion::cases(), $freigabe->wartendeFunktionen());
    }

    /**
     * Schaltet der Admin nach einer Anfrage nur einen Teil frei, ist dieser sofort aktiv und die Anfrage erledigt; eine
     * später dazugeschaltete Funktion braucht eine eigene Zustimmung (#287).
     */
    public function testNachEinerAnfrageIstDerFreigegebeneTeilSofortAktivUndEineSpaetereFunktionWartet(): void
    {
        $this->anfragen()->anfragen($this->anna);

        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->anna, [KiFunktion::Vorausfuellen], 25);

        self::assertTrue($schaltung->angefragt);
        self::assertNull($this->anfrageOderNull($this->anna), 'die Anfrage ist erledigt');
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna);
        self::assertNotNull($freigabe);
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Vorausfuellen));
        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('nur der Text der Anzeige', $text);
        self::assertStringNotContainsString('Lebenslauf', $text, 'die Mail nennt nur die Daten der erteilten Funktionen');

        $this->kiFreigaben()->schalten($this->admin, $this->anna, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen], 25);

        $this->entityManager()->clear();
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna);
        self::assertNotNull($freigabe);
        self::assertSame([KiFunktion::Bewerten], $freigabe->wartendeFunktionen());
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Vorausfuellen));
    }

    /**
     * Seit #288 nennt der Hinweis beim Anfragen auch Anschreiben; die Anfrage gilt dann auch als Zustimmung dazu.
     */
    public function testEineNeueAnfrageGiltAuchAlsZustimmungZuAnschreiben(): void
    {
        $this->anfragen()->anfragen($this->anna);
        self::assertTrue($this->anfrage($this->anna)->nenntAnschreiben());

        $schaltung = $this->kiFreigaben()->schalten($this->verwaltet($this->admin), $this->verwaltet($this->anna), KiFunktion::cases(), 25);

        self::assertSame([], $schaltung->wartend);
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna);
        self::assertNotNull($freigabe);
        self::assertSame(KiFunktion::cases(), $freigabe->zugestimmteFunktionen());
        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString('Musteranschreiben', (string) $mail->getTextBody());
    }

    /**
     * Eine Anfrage, die schon vor #288 offen war, nannte Anschreiben nicht: Ihre Zustimmung gilt nur für Bewerten und
     * Vorausfüllen, Anschreiben warten auf eine eigene.
     */
    public function testEineAnfrageVonVorDenAnschreibenGiltNurFuerBewertenUndVorausfuellen(): void
    {
        $this->anfragen()->anfragen($this->anna);
        $this->entityManager()->getConnection()->executeStatement('UPDATE ki_freigabe_anfrage SET anschreiben_im_hinweis = false');
        $this->entityManager()->clear();

        $schaltung = $this->kiFreigaben()->schalten($this->verwaltet($this->admin), $this->verwaltet($this->anna), KiFunktion::cases(), 25);

        self::assertTrue($schaltung->angefragt);
        self::assertSame([KiFunktion::Anschreiben], $schaltung->wartend);
        self::assertNull($this->anfrageOderNull($this->anna), 'die Anfrage ist erledigt');
        $this->entityManager()->clear();
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna);
        self::assertNotNull($freigabe);
        self::assertSame([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], $freigabe->zugestimmteFunktionen());
        self::assertSame([KiFunktion::Anschreiben], $freigabe->wartendeFunktionen());
        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('wirkt sofort', $text);
        self::assertStringContainsString('Anschreiben wirken erst, wenn du in den Einstellungen zustimmst', $text);
    }

    /**
     * Erteilt der Admin auf eine Anfrage von vor #288 nur Anschreiben, wirkt davon nichts sofort: Schaltung und Mail
     * laufen wie ohne Anfrage, mit dem Schritt zur Zustimmung.
     */
    public function testNurAnschreibenAufEineAnfrageVonVorDenAnschreibenLaeuftWieOhneAnfrage(): void
    {
        $this->anfragen()->anfragen($this->anna);
        $this->entityManager()->getConnection()->executeStatement('UPDATE ki_freigabe_anfrage SET anschreiben_im_hinweis = false');
        $this->entityManager()->clear();

        $schaltung = $this->kiFreigaben()->schalten($this->verwaltet($this->admin), $this->verwaltet($this->anna), [KiFunktion::Anschreiben], 25);

        self::assertFalse($schaltung->angefragt, 'keine Funktion ist sofort aktiv');
        self::assertSame([], $schaltung->wartend);
        self::assertNull($this->anfrageOderNull($this->anna), 'die Anfrage ist trotzdem erledigt');
        $this->entityManager()->clear();
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna);
        self::assertNotNull($freigabe);
        self::assertSame([], $freigabe->zugestimmteFunktionen());
        self::assertSame([KiFunktion::Anschreiben], $freigabe->wartendeFunktionen());
        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        $text = (string) $mail->getTextBody();
        self::assertStringNotContainsString('wirkt sofort', $text);
        self::assertStringNotContainsString('auf deine Anfrage hin', $text);
        self::assertStringContainsString('Die Freigabe wirkt erst, wenn du in den Einstellungen zustimmst', $text);
    }

    public function testAblehnenOhneMailUndErneutFruehestens30TageDanach(): void
    {
        $this->anfragen()->anfragen($this->anna);

        self::assertTrue($this->anfragen()->ablehnen($this->anna));

        self::assertCount(0, self::getMailerMessages(), 'keine Mail bei der Ablehnung');
        $anfrage = $this->anfrage($this->anna);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anfrage->getAbgelehntAm());
        $stand = $this->anfragen()->stand($this->anna);
        self::assertNotNull($stand);
        self::assertFalse($stand->kannAnfragen);
        self::assertTrue($stand->anfrage?->istAbgelehnt());
        self::assertFalse($this->anfragen()->ablehnen($this->anna), 'nur offene Anfragen');

        self::mockTime(new \DateTimeImmutable('2027-01-13 09:59:59'));
        self::assertFalse($this->anfragen()->anfragen($this->anna));

        self::mockTime(new \DateTimeImmutable('2027-01-13 10:00:00'));
        $stand = $this->anfragen()->stand($this->anna);
        self::assertNotNull($stand);
        self::assertTrue($stand->kannAnfragen);
        self::assertTrue($this->anfragen()->anfragen($this->anna));
        $anfrage = $this->anfrage($this->anna);
        self::assertTrue($anfrage->istOffen());
        self::assertEquals(new \DateTimeImmutable('2027-01-13 10:00:00'), $anfrage->getAngefragtAm());
    }

    public function testGibtEinAdminNachEinerAblehnungDochFreiVerschwindetDieAblehnung(): void
    {
        $this->anfragen()->anfragen($this->anna);
        $this->anfragen()->ablehnen($this->anna);

        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->anna, KiFunktion::cases(), 25);

        self::assertFalse($schaltung->angefragt, 'eine abgelehnte Anfrage ist keine Zustimmung');
        self::assertNull($this->anfrageOderNull($this->anna));
    }

    public function testDerJobsuchendeZiehtSeineAnfrageZurueck(): void
    {
        $this->anfragen()->anfragen($this->anna);

        self::assertTrue($this->anfragen()->zurueckziehen($this->anna));

        self::assertNull($this->anfrageOderNull($this->anna));
        self::assertFalse($this->anfragen()->zurueckziehen($this->anna));
    }

    public function testEineAbgelehnteAnfrageLaesstSichNichtZurueckziehen(): void
    {
        $this->anfragen()->anfragen($this->anna);
        $this->anfragen()->ablehnen($this->anna);

        self::assertFalse($this->anfragen()->zurueckziehen($this->anna));
        self::assertTrue($this->anfrage($this->anna)->istAbgelehnt());
    }

    public function testDieZahlOffenerAnfragenZaehltNurZugelasseneKontenAusserhalbDerLoeschfristOhneDasEigene(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $clara = $this->jobsuchendenAnlegen('clara@example.org');
        $dora = $this->jobsuchendenAnlegen('dora@example.org');
        $zweiterAdmin = $this->jobsuchendenAnlegen('admin2@example.org', istAdmin: true);
        foreach ([$this->anna, $bernd, $clara, $dora, $zweiterAdmin] as $jobsuchender) {
            $this->anfragen()->anfragen($jobsuchender);
        }
        // Ein wartendes Konto (#198) kann nicht anfragen; eine offene Anfrage, die es trotzdem gibt (etwa aus der Zeit
        // vor der Zulassungspflicht), zählt nicht mit (Entscheidung des PO, Option A).
        $wartend = $this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false);
        $this->entityManager()->persist(new KiFreigabeAnfrage($wartend, new \DateTimeImmutable(self::JETZT)));
        $this->entityManager()->flush();
        $this->anfragen()->ablehnen($bernd);
        $this->jobsuchenderAendern($clara, static fn (Jobsuchender $j) => $j->loeschungBeantragen(new \DateTimeImmutable(self::JETZT)));

        self::assertSame(3, $this->anfragen()->anzahlOffene($this->admin), 'anna, dora, admin2');
        self::assertSame(2, $this->anfragen()->anzahlOffene($zweiterAdmin), 'ohne die eigene');
    }

    public function testDieEndgueltigeLoeschungEntferntAnfrageUndAblehnung(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $this->anfragen()->anfragen($this->anna);
        $this->anfragen()->anfragen($bernd);
        $this->anfragen()->ablehnen($bernd);
        foreach ([$this->anna, $bernd] as $jobsuchender) {
            $this->jobsuchenderAendern($jobsuchender, static fn (Jobsuchender $j) => $j->loeschungBeantragen(new \DateTimeImmutable('2026-12-01 10:00:00')));
        }

        self::assertSame(2, self::getContainer()->get(Kontoloeschung::class)->faelligeLoeschen());

        self::assertSame(0, self::getContainer()->get(KiFreigabeAnfrageRepository::class)->count([]));
    }

    private function anfragen(): KiFreigabeAnfragen
    {
        return self::getContainer()->get(KiFreigabeAnfragen::class);
    }

    private function kiFreigaben(): KiFreigaben
    {
        return self::getContainer()->get(KiFreigaben::class);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function verwaltet(Jobsuchender $jobsuchender): Jobsuchender
    {
        $verwaltet = $this->entityManager()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);

        return $verwaltet;
    }

    private function anfrage(Jobsuchender $jobsuchender): KiFreigabeAnfrage
    {
        $anfrage = $this->anfrageOderNull($jobsuchender);
        self::assertNotNull($anfrage);

        return $anfrage;
    }

    private function anfrageOderNull(Jobsuchender $jobsuchender): ?KiFreigabeAnfrage
    {
        $this->entityManager()->clear();

        return self::getContainer()->get(KiFreigabeAnfrageRepository::class)->vonJobsuchendem($jobsuchender);
    }
}

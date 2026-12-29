<?php

declare(strict_types=1);

namespace App\Tests\Service\Konto;

use App\Entity\AbfrageAnzeige;
use App\Entity\AbfrageHerkunft;
use App\Entity\Anschreiben;
use App\Entity\Ansprechpartner;
use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Dokument;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Postfach;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\StellenOrt;
use App\Entity\Suchprofil;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Entity\Vorschlagsergebnis;
use App\Entity\VorschlagZumTrennen;
use App\Message\LoeschmailSenden;
use App\Message\NeuesSichten;
use App\Repository\AbfrageAnzeigeRepository;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaLauf;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Dokument\Dokumentenablage;
use App\Service\KandidatenprofilBearbeitung;
use App\Service\Konto\Kontoloeschung;
use App\Service\Konto\LetzterAdmin;
use App\Service\Konto\Mailversand;
use App\Service\Konto\MailversandFehlt;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Termin\TerminAngaben;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\LoeschmailsVerschicken;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Konto löschen mit 7 Tagen Löschfrist (#139, Konzept § 4.1, ADR 0007 E5): Antrag, Link „Löschung abbrechen“ und
 * die endgültige Löschung.
 */
final class KontoloeschungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use AsyncNachrichten;
    use LoeschmailsVerschicken;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-12 10:00:00';

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    public function testDerAntragBeginntDieLoeschfristUndSchicktDieMailUeberDenWorker(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);

        $anna = $this->geladen('anna@example.org');
        self::assertTrue($anna->istInLoeschfrist());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anna->getLoeschungBeantragtAm());
        self::assertEquals(new \DateTimeImmutable('2026-12-19 10:00:00'), $anna->getLoeschtermin());

        // Der Link gilt bis zum Löschtermin; die Message trägt nur seine ID.
        $link = $this->link($anna);
        self::assertEquals(new \DateTimeImmutable('2026-12-19 10:00:00'), $link->getGueltigBis());
        self::assertEquals([new LoeschmailSenden((int) $link->getId())], $this->asyncNachrichten(LoeschmailSenden::class));
        self::assertCount(0, self::getMailerMessages());

        $token = $this->tokenAusLoeschmail();

        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('19.12.2026', $text);
        self::assertStringContainsString('Löschung abbrechen', $text);
        self::assertStringContainsString('http://localhost:8080/konto-loeschung-abbrechen/'.$token, $text);

        // In der Datenbank steht nur der Hash des Tokens.
        self::assertSame(KontoLink::hashFuer($token), $this->link($anna)->getTokenHash());
        self::assertStringNotContainsString($token, $this->link($anna)->getTokenHash());
    }

    public function testMitFalschemPasswortPassiertNichts(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        self::assertFalse($this->loeschung()->beantragen($anna, 'das-falsche-passwort'));

        self::assertFalse($this->geladen('anna@example.org')->istInLoeschfrist());
        self::assertSame([], $this->asyncNachrichten(LoeschmailSenden::class));
    }

    /** Alle Sitzungen des Kontos enden wie beim Passwort-Reset: Der Hash des Passworts ist danach ein anderer. */
    public function testDerAntragMachtAlleSitzungenUngueltig(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $vorher = $anna->getPassword();

        self::assertTrue($this->loeschung()->beantragen($anna, self::TEST_PASSWORT));

        $anna = $this->geladen('anna@example.org');
        self::assertNotSame($vorher, $anna->getPassword());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($anna, self::TEST_PASSWORT));
    }

    public function testDerLetzteAdminKannSeinKontoNichtLoeschen(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->jobsuchendenAnlegen('anna@example.org');

        self::assertTrue($this->loeschung()->istLetzterAdmin($admin));
        try {
            $this->loeschung()->beantragen($admin, self::TEST_PASSWORT);
            self::fail('Der letzte Admin darf sein Konto nicht löschen.');
        } catch (LetzterAdmin) {
        }

        self::assertFalse($this->geladen('admin@example.org')->istInLoeschfrist());
        self::assertSame([], $this->asyncNachrichten(LoeschmailSenden::class));
    }

    /**
     * Ohne eingerichteten Mailversand bekäme der Jobsuchende keinen Link „Löschung abbrechen“ und könnte sich in der
     * Löschfrist nicht anmelden; der Antrag wird deshalb nicht angenommen (Entscheidung des PO vom 12.12.2026).
     */
    public function testOhneEingerichtetenMailversandWirdDerAntragNichtAngenommen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $passwortHashVorher = $anna->getPassword();
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(eingerichtet: false));

        self::assertFalse($this->loeschung()->istMailversandEingerichtet());
        try {
            $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
            self::fail('Ohne eingerichteten Mailversand darf der Antrag nicht angenommen werden.');
        } catch (MailversandFehlt) {
        }

        $anna = $this->geladen('anna@example.org');
        self::assertFalse($anna->istInLoeschfrist());
        self::assertNull($anna->getLoeschungBeantragtAm());
        // Das Passwort bekam keinen neuen Hash: Die Sitzungen bleiben gültig.
        self::assertSame($passwortHashVorher, $anna->getPassword());
        self::assertSame([], self::getContainer()->get(KontoLinkRepository::class)->findAll());
        self::assertSame([], $this->asyncNachrichten(LoeschmailSenden::class));
    }

    public function testEinAdminKannSeinKontoLoeschenSolangeEinAndererBleibt(): void
    {
        $erster = $this->jobsuchendenAnlegen('erster@example.org', istAdmin: true);
        $zweiter = $this->jobsuchendenAnlegen('zweiter@example.org', istAdmin: true);

        self::assertFalse($this->loeschung()->istLetzterAdmin($erster));
        self::assertTrue($this->loeschung()->beantragen($erster, self::TEST_PASSWORT));

        // Ein Admin in der Löschfrist zählt nicht mehr: Der zweite ist jetzt der letzte.
        $zweiter = $this->geladen('zweiter@example.org');
        self::assertTrue($this->loeschung()->istLetzterAdmin($zweiter));
        $this->expectException(LetzterAdmin::class);
        $this->loeschung()->beantragen($zweiter, self::TEST_PASSWORT);
    }

    public function testDerLinkBrichtDieLoeschungAbUndGiltNurEinmal(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        $token = $this->tokenAusLoeschmail();

        // Der Abruf allein ändert nichts.
        self::assertTrue($this->loeschung()->istAbbrechbar($token));
        self::assertTrue($this->geladen('anna@example.org')->istInLoeschfrist());

        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:59'));
        self::assertTrue($this->loeschung()->abbrechen($token));

        $anna = $this->geladen('anna@example.org');
        self::assertFalse($anna->istInLoeschfrist());
        self::assertNull($anna->getLoeschungBeantragtAm());
        self::assertFalse($this->loeschung()->istAbbrechbar($token));
        self::assertFalse($this->loeschung()->abbrechen($token));

        // Was in der Löschfrist nicht gesichtet wurde, holt ein neues Sichten nach.
        self::assertEquals([new NeuesSichten((int) $anna->getId())], $this->asyncNachrichten(NeuesSichten::class));

        // Der tägliche Task löscht das Konto nicht mehr.
        self::mockTime(new \DateTimeImmutable('2026-12-30 10:00:00'));
        self::assertSame(0, $this->loeschung()->faelligeLoeschen());
        self::assertNotNull(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('anna@example.org'));
    }

    public function testDerLinkGiltNurBisZumLoeschtermin(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        $token = $this->tokenAusLoeschmail();

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));

        self::assertFalse($this->loeschung()->istAbbrechbar($token));
        self::assertFalse($this->loeschung()->abbrechen($token));
        self::assertTrue($this->geladen('anna@example.org')->istInLoeschfrist());
    }

    public function testEinFalschesTokenBrichtNichtsAb(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        $this->tokenAusLoeschmail();

        self::assertFalse($this->loeschung()->istAbbrechbar('irgendein-anderes-token'));
        self::assertFalse($this->loeschung()->abbrechen('irgendein-anderes-token'));
        self::assertTrue($this->geladen('anna@example.org')->istInLoeschfrist());
    }

    /** Ein Link „Passwort zurücksetzen“ bricht keine Löschung ab, auch wenn jemand sein Token dort einsetzt. */
    public function testNurEinLinkMitDemZweckLoeschungAbbrechenBrichtAb(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        $jetzt = new \DateTimeImmutable(self::JETZT);
        $this->em()->persist(new KontoLink($this->geladen('anna@example.org'), KontoLinkZweck::PasswortZuruecksetzen, KontoLink::hashFuer('anderes-token'), $jetzt, $jetzt->modify('+1 hour')));
        $this->em()->flush();

        self::assertFalse($this->loeschung()->abbrechen('anderes-token'));
        self::assertTrue($this->geladen('anna@example.org')->istInLoeschfrist());
    }

    /**
     * „Zuletzt aktiv“ (#195) steht nur in der Zeile des Kontos und verschwindet mit ihr.
     */
    public function testDieEndgueltigeLoeschungEntferntZuletztAktivMitDemKonto(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $anna->alsAktivVermerken(new \DateTimeImmutable('2026-12-11 18:00'));
        $bert->alsAktivVermerken(new \DateTimeImmutable('2026-12-10 18:00'));
        $this->em()->flush();
        $sql = 'SELECT email, zuletzt_aktiv FROM jobsuchender WHERE zuletzt_aktiv IS NOT NULL ORDER BY email';
        self::assertSame(
            [['email' => 'anna@example.org', 'zuletzt_aktiv' => '2026-12-11'], ['email' => 'bert@example.org', 'zuletzt_aktiv' => '2026-12-10']],
            $this->em()->getConnection()->fetchAllAssociative($sql),
        );

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        self::assertSame(
            [['email' => 'bert@example.org', 'zuletzt_aktiv' => '2026-12-10']],
            $this->em()->getConnection()->fetchAllAssociative($sql),
        );
    }

    public function testVorAblaufDerLoeschfristWirdNichtsGeloescht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->datenAnlegen($anna, 'PHP');
        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);

        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:59'));

        self::assertSame(0, $this->loeschung()->faelligeLoeschen());
        self::assertNotNull(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('anna@example.org'));
        self::assertSame(1, $this->anzahl(Suchprofil::class));
    }

    public function testNachDerLoeschfristSindDieDatenDesKontosWegUndDieDesAnderenUnberuehrt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->apiKeyHinterlegen($anna);
        $this->apiKeyHinterlegen($bert);
        $this->wohnortSetzen($anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($bert, 'Köln', 50.94, 6.96);

        // Stelle aus der BA, die beide gesichtet haben
        $baStelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $baAnzeige = new Anzeige($baStelle, 'ba', 'ba-1', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($baStelle);
        $this->em()->persist($baAnzeige);
        $this->em()->persist(new StellenOrt($baStelle, 'Köln', '50667', 50.94, 6.96));
        $this->em()->flush();

        $annasDaten = $this->datenAnlegen($anna, 'PHP', $baStelle);
        $bertsDaten = $this->datenAnlegen($bert, 'Java', $baStelle);

        // Abfragen: „php“ nur von Anna, „java“ nur von Bert, „symfony“ von beiden
        $this->suchprofilAnlegen($anna, 'Gemeinsam A', ['Symfony']);
        $this->suchprofilAnlegen($bert, 'Gemeinsam B', ['Symfony']);
        foreach (['PHP', 'Java', 'Symfony'] as $keyword) {
            $abfrage = new BaAbfrage($keyword, 'Köln', 30, false);
            $lauf = new QuellenLauf('ba', QuellenLaufArt::Regulaer, $abfrage->bezeichnung(), new \DateTimeImmutable(self::JETZT), $abfrage->schluessel());
            $this->em()->persist($lauf);
            $this->em()->persist(new AbfrageAnzeige($abfrage->schluessel(), $baAnzeige, new \DateTimeImmutable(self::JETZT), new \DateTimeImmutable(self::JETZT)));
        }
        $this->em()->flush();

        // Links: Bert hat einen eigenen, Anna dazu einen älteren mit anderem Zweck.
        $jetzt = new \DateTimeImmutable(self::JETZT);
        $this->em()->persist(new KontoLink($anna, KontoLinkZweck::PasswortZuruecksetzen, KontoLink::hashFuer('annas-token'), $jetzt, $jetzt->modify('+1 hour')));
        $bertsLink = new KontoLink($bert, KontoLinkZweck::PasswortZuruecksetzen, KontoLink::hashFuer('berts-token'), $jetzt, $jetzt->modify('+30 days'));
        $this->em()->persist($bertsLink);
        $this->em()->flush();

        $vorher = $this->zaehlen();
        self::assertSame(['anzeigen' => 3, 'kandidatenprofile' => 2, 'suchprofile' => 4, 'sichtungen' => 4, 'verlauf' => 4, 'bewertungen' => 2, 'llm_verbrauch' => 2, 'stellen' => 3, 'orte' => 3], $vorher);

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        $this->tokenAusLoeschmail();
        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));

        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $this->em()->clear();
        self::assertNull(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('anna@example.org'));
        // Von den Links bleibt nur Berts.
        $links = self::getContainer()->get(KontoLinkRepository::class)->findAll();
        self::assertCount(1, $links);
        self::assertSame($bertsLink->getId(), $links[0]->getId());
        self::assertSame('bert@example.org', $links[0]->getJobsuchender()->getEmail());
        self::assertSame(KontoLink::hashFuer('berts-token'), $links[0]->getTokenHash());

        // Übrig ist nur, was Bert gehört; Stellen und die BA-Anzeige bleiben.
        self::assertSame(['anzeigen' => 2, 'kandidatenprofile' => 1, 'suchprofile' => 2, 'sichtungen' => 2, 'verlauf' => 2, 'bewertungen' => 1, 'llm_verbrauch' => 1, 'stellen' => 3, 'orte' => 2], $this->zaehlen());
        self::assertNotNull($this->em()->find(Anzeige::class, $baAnzeige->getId()));
        self::assertNull($this->em()->find(Anzeige::class, $annasDaten['manuelle_anzeige']));
        self::assertNotNull($this->em()->find(Anzeige::class, $bertsDaten['manuelle_anzeige']));

        $bert = $this->geladen('bert@example.org');
        self::assertNotNull($bert->getApiKeyVerschluesselt());
        self::assertSame('Köln', $bert->getWohnortLabel());
        $bertsProfil = $this->em()->getRepository(Kandidatenprofil::class)->findOneBy(['jobsuchender' => $bert]);
        self::assertNotNull($bertsProfil);
        self::assertSame('Lebenslauf von bert@example.org', $bertsProfil->getLebenslauf());
        foreach ($this->em()->getRepository(Sichtung::class)->findAll() as $sichtung) {
            self::assertSame('bert@example.org', $sichtung->getJobsuchender()->getEmail());
            self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        }

        // Suchdaten: Läufe und Zuordnungen der Abfrage, die nur aus Annas Suchprofilen stammt, sind weg.
        $schluessel = static fn (string $keyword): string => (new BaAbfrage($keyword, 'Köln', 30, false))->schluessel();
        $laeufe = array_map(static fn (QuellenLauf $lauf): ?string => $lauf->getAbfrageSchluessel(), $this->em()->getRepository(QuellenLauf::class)->findBy([], ['id' => 'ASC']));
        self::assertSame([$schluessel('Java'), $schluessel('Symfony')], $laeufe);
        $zuordnungen = array_map(static fn (AbfrageAnzeige $eintrag): string => $eintrag->getAbfrageSchluessel(), $this->em()->getRepository(AbfrageAnzeige::class)->findBy([], ['id' => 'ASC']));
        self::assertSame([$schluessel('Java'), $schluessel('Symfony')], $zuordnungen);
    }

    /**
     * Dokumente (#211, Konzept § 4.11): In der Löschfrist bleiben sie wie die anderen Daten, die endgültige Löschung
     * entfernt alle Dokumente des Kontos; die eines anderen Kontos bleiben.
     */
    public function testDieEndgueltigeLoeschungEntferntAlleDokumenteDesKontos(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $ablage = self::getContainer()->get(Dokumentenablage::class);
        $ablage->hochladen($anna, "%PDF-1.4\nLebenslauf", 'cv.pdf', DokumentArt::Lebenslauf, '', true);
        $ablage->hochladen($anna, "\x89PNG\r\n\x1A\nZeugnis", 'zeugnis.png', DokumentArt::Zeugnis, '', false);
        $bertsDokument = $ablage->hochladen($bert, "%PDF-1.4\nBert", 'bert.pdf', DokumentArt::Sonstiges, '', false);

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:00'));
        self::assertSame(0, $this->loeschung()->faelligeLoeschen());
        self::assertSame(3, $this->anzahl(Dokument::class), 'in der Löschfrist bleiben die Dokumente');

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $this->em()->clear();
        $uebrig = $this->em()->getRepository(Dokument::class)->findAll();
        self::assertCount(1, $uebrig);
        self::assertSame($bertsDokument, $uebrig[0]->getId());
    }

    /**
     * Eigenes Postfach (#301, Konzept § 4.12): In der Löschfrist bleibt es, die endgültige Löschung entfernt den Zugang
     * samt App-Passwort; das Postfach eines anderen Kontos bleibt.
     */
    public function testDieEndgueltigeLoeschungEntferntDasPostfachDesKontos(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->em()->persist(new Postfach($anna, 'anna@gmail.com', 'verschluesselt-a', 'smtp.gmail.com', 465, new \DateTimeImmutable(self::JETZT)));
        $this->em()->persist(new Postfach($bert, 'bert@gmail.com', 'verschluesselt-b', 'smtp.gmail.com', 465, new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:00'));
        self::assertSame(0, $this->loeschung()->faelligeLoeschen());
        self::assertSame(2, $this->anzahl(Postfach::class), 'in der Löschfrist bleibt das Postfach');

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $this->em()->clear();
        $uebrig = $this->em()->getRepository(Postfach::class)->findAll();
        self::assertCount(1, $uebrig);
        self::assertSame('bert@gmail.com', $uebrig[0]->getAdresse());
    }

    /**
     * Ein wartendes Konto kann Dokumente ablegen wie andere Daten; abgelehnt oder nach Ablauf der Zulassungsfrist
     * verschwinden sie mit dem Konto (#211, #198).
     */
    public function testWartendeLoeschenEntferntDieDokumenteDesKontos(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $ablage = self::getContainer()->get(Dokumentenablage::class);
        $ablage->hochladen($anna, "%PDF-1.4\nLebenslauf", 'cv.pdf', DokumentArt::Lebenslauf, '', true);
        $ablage->hochladen($bert, "%PDF-1.4\nBert", 'bert.pdf', DokumentArt::Sonstiges, '', false);
        self::assertSame(2, $this->anzahl(Dokument::class));

        self::assertSame([(int) $anna->getId()], $this->loeschung()->wartendeLoeschen([(int) $anna->getId()]));

        self::assertSame(1, $this->anzahl(Dokument::class));
        self::assertSame(\strlen("%PDF-1.4\nBert"), $ablage->belegt($this->geladen('bert@example.org')));
    }

    /**
     * Termine (#212, Konzept § 4.11): In der Löschfrist bleiben sie, die endgültige Löschung entfernt sie mit den
     * Sichtungen des Kontos; die Termine eines anderen Kontos an derselben Stelle bleiben.
     */
    public function testDieEndgueltigeLoeschungEntferntDieTermineDesKontos(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->terminAnlegen($anna, $stelle, TerminArt::Gespraech);
        $this->terminAnlegen($anna, $stelle, TerminArt::Frist);
        $bertsTermin = $this->terminAnlegen($bert, $stelle, TerminArt::Nachfassen);

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:00'));
        self::assertSame(0, $this->loeschung()->faelligeLoeschen());
        self::assertSame(3, $this->anzahl(Termin::class), 'in der Löschfrist bleiben die Termine');

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $this->em()->clear();
        $uebrig = $this->em()->getRepository(Termin::class)->findAll();
        self::assertSame([$bertsTermin], array_map(static fn (Termin $termin): ?int => $termin->getId(), $uebrig));
    }

    /**
     * Vorschläge zum Trennen (#234, Konzept § 4.1, § 5): Die endgültige Löschung entfernt die offenen Vorschläge des
     * Kontos; entschiedene bleiben ohne Bezug zum Jobsuchenden. Die Vorschläge eines anderen Kontos bleiben.
     */
    public function testDieEndgueltigeLoeschungEntferntOffeneVorschlaegeZumTrennenUndLoestDieEntschiedenen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        [$a, $b] = $this->zweiAnzeigen();
        $this->em()->persist(new VorschlagZumTrennen($a, $anna, new \DateTimeImmutable(self::JETZT)));
        $abgelehnt = new VorschlagZumTrennen($b, $anna, new \DateTimeImmutable(self::JETZT));
        $abgelehnt->entscheiden(Vorschlagsergebnis::Abgelehnt);
        $this->em()->persist($abgelehnt);
        $this->em()->persist(new VorschlagZumTrennen($a, $bert, new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:00'));
        self::assertSame(0, $this->loeschung()->faelligeLoeschen());
        self::assertSame(3, $this->anzahl(VorschlagZumTrennen::class), 'in der Löschfrist bleiben die Vorschläge');

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $this->em()->clear();
        $uebrig = $this->em()->getRepository(VorschlagZumTrennen::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(
            [[$b->getId(), null, Vorschlagsergebnis::Abgelehnt], [$a->getId(), $bert->getId(), null]],
            array_map(static fn (VorschlagZumTrennen $v): array => [$v->getAnzeige()->getId(), $v->getJobsuchender()?->getId(), $v->getErgebnis()], $uebrig),
        );
    }

    public function testWartendeLoeschenEntferntDieOffenenVorschlaegeZumTrennen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        [$a, $b] = $this->zweiAnzeigen();
        $this->em()->persist(new VorschlagZumTrennen($a, $anna, new \DateTimeImmutable(self::JETZT)));
        $getrennt = new VorschlagZumTrennen($b, $anna, new \DateTimeImmutable(self::JETZT));
        $getrennt->entscheiden(Vorschlagsergebnis::Getrennt);
        $this->em()->persist($getrennt);
        $this->em()->persist(new VorschlagZumTrennen($a, $bert, new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();

        self::assertSame([(int) $anna->getId()], $this->loeschung()->wartendeLoeschen([(int) $anna->getId()]));

        $uebrig = $this->em()->getRepository(VorschlagZumTrennen::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(
            [[$b->getId(), null, Vorschlagsergebnis::Getrennt], [$a->getId(), $bert->getId(), null]],
            array_map(static fn (VorschlagZumTrennen $v): array => [$v->getAnzeige()->getId(), $v->getJobsuchender()?->getId(), $v->getErgebnis()], $uebrig),
        );
    }

    /**
     * Abgelehnte oder verfallene wartende Konten (#198) verlieren ihre Termine mit dem Konto (#212).
     */
    public function testWartendeLoeschenEntferntDieTermineDesKontos(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->terminAnlegen($anna, $stelle, TerminArt::Gespraech);
        $this->terminAnlegen($bert, $stelle, TerminArt::Gespraech);

        self::assertSame([(int) $anna->getId()], $this->loeschung()->wartendeLoeschen([(int) $anna->getId()]));

        self::assertSame(1, $this->anzahl(Termin::class));
    }

    /**
     * Ansprechpartner (#213, Konzept § 4.11): In der Löschfrist bleiben sie, die endgültige Löschung entfernt sie mit
     * den Sichtungen des Kontos; die Ansprechpartner eines anderen Kontos an derselben Stelle bleiben.
     */
    public function testDieEndgueltigeLoeschungEntferntDieAnsprechpartnerDesKontos(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->ansprechpartnerAnlegen($anna, $stelle, 'Erika Muster');
        $this->ansprechpartnerAnlegen($anna, $stelle, 'Max Beispiel');
        $bertsAnsprechpartner = $this->ansprechpartnerAnlegen($bert, $stelle, 'Berta Beispiel');

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:00'));
        self::assertSame(0, $this->loeschung()->faelligeLoeschen());
        self::assertSame(3, $this->anzahl(Ansprechpartner::class), 'in der Löschfrist bleiben die Ansprechpartner');

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $this->em()->clear();
        $uebrig = $this->em()->getRepository(Ansprechpartner::class)->findAll();
        self::assertSame([$bertsAnsprechpartner], array_map(static fn (Ansprechpartner $ansprechpartner): ?int => $ansprechpartner->getId(), $uebrig));
    }

    /**
     * Anschreiben und Musteranschreiben (#215, Konzept § 4.11): Die endgültige Löschung entfernt die Anschreiben mit den
     * Sichtungen und das Musteranschreiben mit dem Kandidatenprofil; das Anschreiben eines anderen Kontos bleibt.
     */
    public function testDieEndgueltigeLoeschungEntferntAnschreibenUndMusteranschreiben(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->ansprechpartnerAnlegen($anna, $stelle, 'Erika Muster');
        $this->ansprechpartnerAnlegen($bert, $stelle, 'Berta Beispiel');
        $verwaltung = self::getContainer()->get(Anschreibenverwaltung::class);
        $sichtungen = $this->em()->getRepository(Sichtung::class);
        $verwaltung->speichern($sichtungen->findOneBy(['jobsuchender' => $anna]) ?? self::fail('keine Sichtung'), 'Annas Anschreiben');
        $verwaltung->speichern($sichtungen->findOneBy(['jobsuchender' => $bert]) ?? self::fail('keine Sichtung'), 'Berts Anschreiben');
        self::getContainer()->get(KandidatenprofilBearbeitung::class)->speichern($anna, 'Lebenslauf', '', '', 'Annas Musteranschreiben');

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $this->em()->clear();
        $uebrig = $this->em()->getRepository(Anschreiben::class)->findAll();
        self::assertCount(1, $uebrig);
        self::assertSame($bert->getId(), $uebrig[0]->getSichtung()->getJobsuchender()->getId());
        self::assertSame(0, $this->anzahl(Kandidatenprofil::class));
    }

    /**
     * Abgelehnte oder verfallene wartende Konten (#198) verlieren ihre Ansprechpartner mit dem Konto (#213).
     */
    public function testWartendeLoeschenEntferntDieAnsprechpartnerDesKontos(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->ansprechpartnerAnlegen($anna, $stelle, 'Erika Muster');
        $this->ansprechpartnerAnlegen($bert, $stelle, 'Berta Beispiel');

        self::assertSame([(int) $anna->getId()], $this->loeschung()->wartendeLoeschen([(int) $anna->getId()]));

        self::assertSame(1, $this->anzahl(Ansprechpartner::class));
    }

    /**
     * Gelöscht werden nur Einträge zu Abfragen, die aus den Suchprofilen des gelöschten Kontos stammen (auch den
     * inaktiven) und aus keinem Suchprofil eines verbleibenden Kontos (ADR 0007, „Suchdaten nach der Löschung“).
     */
    public function testEintraegeZuAbfragenAusInaktivenSuchprofilenDesKontosVerschwindenMit(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->wohnortSetzen($anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($bert, 'Köln', 50.94, 6.96);
        $this->suchprofilAnlegen($anna, 'Heute', ['PHP']);
        $this->suchprofilAnlegen($anna, 'Ruht', ['Rust'], aktiv: false);
        $this->suchprofilAnlegen($bert, 'Inaktiv', ['Go'], aktiv: false);

        $anzeige = $this->baAnzeigeAnlegen();
        $php = new BaAbfrage('PHP', 'Köln', 30, false);
        $rust = new BaAbfrage('Rust', 'Köln', 30, false);
        $go = new BaAbfrage('Go', 'Köln', 30, false);
        foreach ([$php, $rust, $go] as $abfrage) {
            $this->suchdatenAnlegen($abfrage, $anzeige);
        }
        // Ein Lauf ohne Abfrage (künftige Quellen wie Feed oder Postfach) gehört zu keinem Konto.
        $this->em()->persist(new QuellenLauf('feed', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-20 00:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        // Die Abfrage aus Berts inaktivem Suchprofil bleibt, der Lauf ohne Abfrage auch.
        self::assertSame([$go->schluessel(), null], $this->schluesselDerLaeufe());
        self::assertSame([$go->schluessel()], $this->schluesselDerZuordnungen());
    }

    /**
     * Ein wartendes Konto, das abgelehnt wird oder dessen Zulassungsfrist abläuft (#198), verschwindet sofort mit
     * denselben Suchdaten wie nach der Löschfrist; ein zugelassenes Konto löscht wartendeLoeschen() nicht.
     */
    public function testWartendeLoeschenEntferntDieSuchdatenDesKontosSofort(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->wohnortSetzen($anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($bert, 'Köln', 50.94, 6.96);
        $this->suchprofilAnlegen($anna, 'Heute', ['PHP']);
        $this->suchprofilAnlegen($bert, 'Inaktiv', ['Go'], aktiv: false);
        $anzeige = $this->baAnzeigeAnlegen();
        $php = new BaAbfrage('PHP', 'Köln', 30, false);
        $go = new BaAbfrage('Go', 'Köln', 30, false);
        foreach ([$php, $go] as $abfrage) {
            $this->suchdatenAnlegen($abfrage, $anzeige);
        }
        $this->em()->flush();

        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true, zugelassen: false);
        self::assertSame([], $this->loeschung()->wartendeLoeschen([(int) $bert->getId()]), 'zugelassene Konten bleiben');
        self::assertSame([], $this->loeschung()->wartendeLoeschen([(int) $admin->getId()]), 'ein Admin gilt als zugelassen');
        self::assertNotNull(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('admin@example.org'));
        self::assertSame([(int) $anna->getId()], $this->loeschung()->wartendeLoeschen([(int) $anna->getId()]));

        self::assertNull(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('anna@example.org'));
        self::assertSame([$go->schluessel()], $this->schluesselDerLaeufe());
        self::assertSame([$go->schluessel()], $this->schluesselDerZuordnungen());
    }

    /**
     * Einträge aus früheren Suchprofilen des Kontos (geändert, gelöscht, nach geändertem Wohnort) verschwinden mit
     * ihm (#182): Jeder BA-Lauf merkt sich, aus den Suchprofilen welcher Konten seine Abfragen stammen
     * (AbfrageHerkunft).
     */
    public function testEintraegeAusFrueherenSuchprofilenDesKontosVerschwindenMit(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->wohnortSetzen($anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($bert, 'Köln', 50.94, 6.96);
        $annasProfil = $this->suchprofilAnlegen($anna, 'Heute', ['Perl']);
        $annasZweites = $this->suchprofilAnlegen($anna, 'Später gelöscht', ['Rust']);
        $this->suchprofilAnlegen($bert, 'Heute', ['Java']);

        // Ein Lauf mit Annas damaligen Suchprofilen, dann ein Lauf nach geändertem Wohnort.
        $this->laufMitFunden();
        $this->wohnortSetzen($this->geladen('anna@example.org'), 'Bonn', 50.73, 7.10);
        $this->laufMitFunden();

        // Danach ändert Anna ihr Suchprofil, löscht das zweite und zieht noch einmal um.
        $annasProfil = $this->em()->find(Suchprofil::class, $annasProfil->getId());
        self::assertNotNull($annasProfil);
        $angaben = SuchprofilAngaben::aus($annasProfil);
        $angaben->keywords = ['PHP'];
        $annasProfil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $zweites = $this->em()->find(Suchprofil::class, $annasZweites->getId());
        self::assertNotNull($zweites);
        $this->em()->remove($zweites);
        $this->em()->flush();
        $this->wohnortSetzen($this->geladen('anna@example.org'), 'Düsseldorf', 51.23, 6.78);

        $this->loeschung()->beantragen($this->geladen('anna@example.org'), self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-20 00:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        // Übrig sind nur die Einträge zu Berts Abfrage, aus beiden Läufen.
        $java = (new BaAbfrage('Java', 'Köln', 30, false))->schluessel();
        self::assertSame([$java, $java], $this->schluesselDerLaeufe());
        self::assertSame([$java], $this->schluesselDerZuordnungen());
        self::assertSame([], $this->em()->getRepository(AbfrageHerkunft::class)->findBy(['jobsuchender' => $anna->getId()]));
    }

    /**
     * Eine frühere Abfrage, die auch aus einem Suchprofil eines anderen Kontos stammte, bleibt samt ihren
     * Einträgen, auch wenn sie heute aus keinem Suchprofil mehr stammt (#182, Test mit zwei Jobsuchenden).
     */
    public function testFruehereAbfragenAuchEinesAnderenKontosBleiben(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->wohnortSetzen($anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($bert, 'Köln', 50.94, 6.96);
        $annasProfil = $this->suchprofilAnlegen($anna, 'Damals', ['Perl', 'Rust']);
        $bertsProfil = $this->suchprofilAnlegen($bert, 'Damals', ['Perl']);

        $this->laufMitFunden();

        // Beide haben ihre Suchprofile inzwischen geändert; „Perl“ stammt aus keinem Suchprofil mehr.
        foreach ([[$annasProfil, ['PHP']], [$bertsProfil, ['Java']]] as [$profil, $keywords]) {
            $profil = $this->em()->find(Suchprofil::class, $profil->getId());
            self::assertNotNull($profil);
            $angaben = SuchprofilAngaben::aus($profil);
            $angaben->keywords = $keywords;
            $profil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        }
        $this->em()->flush();

        $this->loeschung()->beantragen($this->geladen('anna@example.org'), self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-20 00:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $perl = (new BaAbfrage('Perl', 'Köln', 30, false))->schluessel();
        self::assertSame([$perl], $this->schluesselDerLaeufe());
        self::assertSame([$perl], $this->schluesselDerZuordnungen());
    }

    /**
     * Einträge, zu denen keine Herkunft gespeichert ist und deren Abfrage aus keinem Suchprofil des gelöschten
     * Kontos stammt, bleiben: Sie können von einem anderen Konto stammen. Seit der Migration aus #182 gibt es
     * solche Einträge nur noch, wenn sie nach der Migration ohne BA-Lauf entstehen.
     */
    public function testEintraegeAusFrueherenSuchprofilenAndererKontenBleiben(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->wohnortSetzen($anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($bert, 'Köln', 50.94, 6.96);
        $this->suchprofilAnlegen($anna, 'Heute', ['PHP']);
        // Bert suchte früher von Bonn aus nach „Perl“; sein Suchprofil hat er inzwischen geändert.
        $this->suchprofilAnlegen($bert, 'Heute', ['Java']);

        $anzeige = $this->baAnzeigeAnlegen();
        $php = new BaAbfrage('PHP', 'Köln', 30, false);
        $java = new BaAbfrage('Java', 'Köln', 30, false);
        $bertsFruehere = new BaAbfrage('Perl', 'Bonn', 20, false);
        foreach ([$php, $java, $bertsFruehere] as $abfrage) {
            $this->suchdatenAnlegen($abfrage, $anzeige);
        }
        $this->em()->flush();

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-20 00:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        self::assertSame([$java->schluessel(), $bertsFruehere->schluessel()], $this->schluesselDerLaeufe());
        self::assertSame([$java->schluessel(), $bertsFruehere->schluessel()], $this->schluesselDerZuordnungen());
    }

    /** Ohne fälliges Konto bleibt jeder Eintrag, auch zu Abfragen, die aus keinem Suchprofil stammen. */
    public function testOhneFaelligesKontoBleibenAlleSuchdaten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, 'Heute', ['PHP']);
        $anzeige = $this->baAnzeigeAnlegen();
        $this->suchdatenAnlegen(BaAbfrage::deutschlandweit('PHP', false), $anzeige);
        $this->suchdatenAnlegen(new BaAbfrage('Perl', 'Bonn', 20, false), $anzeige);
        $this->em()->flush();

        $this->loeschung()->beantragen($anna, self::TEST_PASSWORT);
        self::mockTime(new \DateTimeImmutable('2026-12-19 09:59:59'));
        self::assertSame(0, $this->loeschung()->faelligeLoeschen());

        self::assertCount(2, $this->schluesselDerLaeufe());
        self::assertCount(2, $this->schluesselDerZuordnungen());
    }

    /**
     * Startet einen BA-Lauf mit den aktiven Suchprofilen (legt die Quellenläufe an und merkt sich die Herkunft der
     * Abfragen) und ordnet jeder Abfrage dieselbe BA-Anzeige zu, wie es der Schritt „zuordnen“ täte.
     */
    private function laufMitFunden(): void
    {
        $anzeige = $this->em()->getRepository(Anzeige::class)->findOneBy(['quelle' => 'ba', 'externeId' => 'ba-suchdaten']);
        if (null === $anzeige) {
            $anzeige = $this->baAnzeigeAnlegen();
            $this->em()->flush();
        }
        foreach (self::getContainer()->get(BaLauf::class)->starten() as $auftrag) {
            self::getContainer()->get(AbfrageAnzeigeRepository::class)->merken($auftrag->abfrage->schluessel(), [(int) $anzeige->getId()], new \DateTimeImmutable(self::JETZT));
        }
        $this->em()->clear();
    }

    private function baAnzeigeAnlegen(): Anzeige
    {
        $stelle = new Stelle('Beispiel GmbH', 'Entwickler', new \DateTimeImmutable(self::JETZT));
        $anzeige = new Anzeige($stelle, 'ba', 'ba-suchdaten', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);

        return $anzeige;
    }

    /** Ein Lauf der Abfrage und die Zuordnung der Anzeige zu ihr; ohne flush. */
    private function suchdatenAnlegen(BaAbfrage $abfrage, Anzeige $anzeige): void
    {
        $jetzt = new \DateTimeImmutable(self::JETZT);
        $this->em()->persist(new QuellenLauf('ba', QuellenLaufArt::Regulaer, $abfrage->bezeichnung(), $jetzt, $abfrage->schluessel()));
        $this->em()->persist(new AbfrageAnzeige($abfrage->schluessel(), $anzeige, $jetzt, $jetzt));
    }

    /**
     * @return list<string|null>
     */
    private function schluesselDerLaeufe(): array
    {
        $this->em()->clear();

        return array_map(static fn (QuellenLauf $lauf): ?string => $lauf->getAbfrageSchluessel(), $this->em()->getRepository(QuellenLauf::class)->findBy([], ['id' => 'ASC']));
    }

    /**
     * @return list<string>
     */
    private function schluesselDerZuordnungen(): array
    {
        $this->em()->clear();

        return array_map(static fn (AbfrageAnzeige $eintrag): string => $eintrag->getAbfrageSchluessel(), $this->em()->getRepository(AbfrageAnzeige::class)->findBy([], ['id' => 'ASC']));
    }

    private function loeschung(): Kontoloeschung
    {
        return self::getContainer()->get(Kontoloeschung::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function geladen(string $email): Jobsuchender
    {
        $this->em()->clear();
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return $jobsuchender;
    }

    private function link(Jobsuchender $jobsuchender): KontoLink
    {
        $this->em()->clear();
        $links = self::getContainer()->get(KontoLinkRepository::class)->findBy(['jobsuchender' => $jobsuchender->getId(), 'zweck' => KontoLinkZweck::LoeschungAbbrechen]);
        self::assertCount(1, $links);

        return $links[0];
    }

    /**
     * Ein Termin an einem Treffer des Jobsuchenden zu dieser Stelle (legt die Sichtung an, falls nötig).
     */
    private function terminAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, TerminArt $art): int
    {
        $jetzt = new \DateTimeImmutable(self::JETZT);
        $sichtung = $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $jobsuchender, 'stelle' => $stelle]);
        if (null === $sichtung) {
            $sichtung = new Sichtung($jobsuchender, $stelle, $jetzt);
            $sichtung->manuellAufnehmen($jetzt);
            $this->em()->persist($sichtung);
        }
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable('2026-12-21');
        $termin = new Termin($sichtung, $angaben, $jetzt);
        $this->em()->persist($termin);
        $this->em()->flush();

        return (int) $termin->getId();
    }

    /**
     * Ein Ansprechpartner an einem Treffer des Jobsuchenden zu dieser Stelle (legt die Sichtung an, falls nötig).
     */
    private function ansprechpartnerAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, string $name): int
    {
        $jetzt = new \DateTimeImmutable(self::JETZT);
        $sichtung = $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $jobsuchender, 'stelle' => $stelle]);
        if (null === $sichtung) {
            $sichtung = new Sichtung($jobsuchender, $stelle, $jetzt);
            $sichtung->manuellAufnehmen($jetzt);
            $this->em()->persist($sichtung);
            $this->em()->flush();
        }
        $angaben = new AnsprechpartnerAngaben();
        $angaben->name = $name;
        $angaben->email = 'kontakt@example.org';

        return (int) self::getContainer()->get(Ansprechpartnerverwaltung::class)->anlegen($sichtung, $angaben)->getId();
    }

    /**
     * Zwei BA-Anzeigen an derselben Stelle.
     *
     * @return array{Anzeige, Anzeige}
     */
    private function zweiAnzeigen(): array
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $a = new Anzeige($stelle, 'ba', 'ba-vorschlag-1', new \DateTimeImmutable(self::JETZT));
        $b = new Anzeige($stelle, 'ba', 'ba-vorschlag-2', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->em()->persist($a);
        $this->em()->persist($b);
        $this->em()->flush();

        return [$a, $b];
    }

    /**
     * @param class-string $klasse
     */
    private function anzahl(string $klasse): int
    {
        return $this->em()->getRepository($klasse)->count([]);
    }

    /**
     * @return array<string, int>
     */
    private function zaehlen(): array
    {
        return [
            'anzeigen' => $this->anzahl(Anzeige::class),
            'kandidatenprofile' => $this->anzahl(Kandidatenprofil::class),
            'suchprofile' => $this->anzahl(Suchprofil::class),
            'sichtungen' => $this->anzahl(Sichtung::class),
            'verlauf' => $this->anzahl(StandVerlauf::class),
            'bewertungen' => $this->anzahl(Bewertung::class),
            'llm_verbrauch' => $this->anzahl(LlmVerbrauch::class),
            'stellen' => $this->anzahl(Stelle::class),
            'orte' => $this->anzahl(StellenOrt::class),
        ];
    }

    /**
     * Alles, was ein Konto an Daten haben kann: Kandidatenprofil, Suchprofil, eine manuelle Anzeige samt Ort an
     * einer eigenen Stelle, Sichtungen (Treffer mit Verlauf, eine davon bewertet) und LLM-Verbrauch.
     *
     * @return array{manuelle_anzeige: int}
     */
    private function datenAnlegen(Jobsuchender $jobsuchender, string $keyword, ?Stelle $gemeinsameStelle = null): array
    {
        $jetzt = new \DateTimeImmutable(self::JETZT);
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($jobsuchender);
        $email = $jobsuchender->getEmail();

        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Lebenslauf von '.$email, 'Prioritäten von '.$email, $jetzt));
        $this->suchprofilAnlegen($jobsuchender, $keyword, [$keyword]);

        $eigeneStelle = new Stelle('Privat AG', $keyword.' bei '.$email, $jetzt);
        $manuell = new Anzeige($eigeneStelle, 'manuell', 'manuell-'.$email, $jetzt, $jobsuchender);
        $this->em()->persist($eigeneStelle);
        $this->em()->persist($manuell);
        $this->em()->persist(new StellenOrt($eigeneStelle, 'Bonn', '53111', 50.73, 7.1, $manuell));

        $stellen = [$eigeneStelle];
        if (null !== $gemeinsameStelle) {
            $stellen[] = $gemeinsameStelle;
        }
        foreach ($stellen as $nummer => $stelle) {
            $sichtung = new Sichtung($jobsuchender, $stelle, $jetzt);
            $sichtung->manuellAufnehmen($jetzt);
            $this->em()->persist($sichtung);
            if (0 === $nummer) {
                $antwort = Bewertungsantwort::pruefen(['score' => 70, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
                $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, $jetzt));
            }
        }
        $this->em()->persist(new LlmVerbrauch($jobsuchender, LlmZweck::Bewerten, 'claude-haiku-5-5', 100, 20, $jetzt));
        $this->em()->flush();

        return ['manuelle_anzeige' => (int) $manuell->getId()];
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $name, array $keywords, bool $aktiv = true): Suchprofil
    {
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($jobsuchender);
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable(self::JETZT));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }
}

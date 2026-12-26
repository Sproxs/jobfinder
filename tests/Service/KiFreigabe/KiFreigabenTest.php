<?php

declare(strict_types=1);

namespace App\Tests\Service\KiFreigabe;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeStand;
use App\Entity\KiFunktion;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Repository\KiFreigabeRepository;
use App\Service\KiFreigabe\FremdeKiFreigabe;
use App\Service\KiFreigabe\GleichzeitigeKiFreigabe;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\KiFreigabe\KiFreigabeSchaltung;
use App\Service\Konto\Kontoloeschung;
use App\Service\Konto\Mailversand;
use App\Service\Llm\Llm;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

/**
 * KI-Freigabe durch den Admin (ADR 0008, #196): schalten, zustimmen, beenden, Mails und das Ende mit der endgültigen
 * Löschung.
 */
final class KiFreigabenTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-12 10:00:00';

    private Jobsuchender $admin;
    private Jobsuchender $jobsuchender;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($this->admin);
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testEinschaltenSpeichertAdminUndTageslimitUndSchicktDieMailMitLinkZurZustimmung(): void
    {
        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);

        self::assertSame(KiFreigabeSchaltung::ERTEILT, $schaltung->art);
        self::assertTrue($schaltung->mailVerschickt);
        $freigabe = $this->freigabe();
        self::assertSame($this->admin->getId(), $freigabe->getAdmin()?->getId());
        self::assertSame(50, $freigabe->getTageslimit());
        self::assertSame(KiFreigabeStand::WartetAufZustimmung, $this->kiFreigaben()->stand($freigabe));

        $mails = self::getMailerMessages();
        self::assertCount(1, $mails);
        self::assertInstanceOf(Email::class, $mails[0]);
        self::assertSame('anna@example.org', $mails[0]->getTo()[0]->getAddress());
        self::assertStringContainsString('/einstellungen#ki-freigabe', (string) $mails[0]->getTextBody());
        self::assertStringContainsString('Anthropic-Konto des Betreibers', (string) $mails[0]->getTextBody());
        self::assertStringNotContainsString('sk-ant-', (string) $mails[0]->getTextBody());
    }

    public function testErstNachDerZustimmungIstDieFreigabeAktiv(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);
        self::assertFalse($this->llm()->istEingerichtet($this->jobsuchender));

        self::assertSame(KiFunktion::cases(), $this->kiFreigaben()->zustimmen($this->jobsuchender, KiFunktion::cases()));

        self::assertSame(KiFreigabeStand::Aktiv, $this->kiFreigaben()->stand($this->freigabe()));
        $weg = $this->llm()->zustand($this->jobsuchender);
        self::assertTrue($weg->istUeberFreigabe());
        self::assertSame(self::JETZT, $weg->ab?->format('Y-m-d H:i:s'), 'ab der Zustimmung (K7 analog)');
    }

    public function testDerAdminAendertDasTageslimitOhneMail(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);

        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 20);

        self::assertSame(KiFreigabeSchaltung::GEAENDERT, $schaltung->art);
        self::assertSame(20, $this->freigabe()->getTageslimit());
        self::assertCount(1, self::getMailerMessages(), 'nur die Mail vom Einschalten');
    }

    public function testAusschaltenWirktSofortUndSchicktEineKurzeMail(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);
        $this->kiFreigaben()->zustimmen($this->jobsuchender, KiFunktion::cases());

        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [], 50);

        self::assertSame(KiFreigabeSchaltung::AUSGESCHALTET, $schaltung->art);
        self::assertTrue($schaltung->mailVerschickt);
        self::assertFalse($this->llm()->istEingerichtet($this->jobsuchender));
        self::assertSame(KiFreigabeStand::Aus, $this->kiFreigaben()->stand($this->freigabe()));
        self::assertNotNull($this->kiFreigaben()->beendeteVon($this->jobsuchender), 'Hinweis in der App');
        $mails = self::getMailerMessages();
        self::assertCount(2, $mails);
        self::assertInstanceOf(Email::class, $mails[1]);
        self::assertStringContainsString('beendet', (string) $mails[1]->getSubject());
        $text = (string) $mails[1]->getTextBody();
        self::assertSame('Jobfinder: KI über den Betreiber beendet', $mails[1]->getSubject());
        self::assertStringContainsString('die KI über das Anthropic-Konto des Betreibers ist für dich beendet', $text);
        self::assertStringContainsString('Über den Betreiber läuft keine KI-Funktion mehr', $text, 'alle Funktionen über den Betreiber enden');
        self::assertStringContainsString('vorhandene Bewertungen bleiben', $text);
        self::assertStringContainsString('Mit einem eigenen Anthropic-API-Key nutzt du die KI weiter', $text, 'eigener Key möglich');
        self::assertStringContainsString('/einstellungen#ki-freigabe', $text);
    }

    public function testEndetEineFreigabeNurFuerVorausfuellenSprichtDieMailNichtVomBewerten(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Vorausfuellen], 50);
        $this->kiFreigaben()->zustimmen($this->jobsuchender, [KiFunktion::Vorausfuellen]);

        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [], 50);

        self::assertSame(KiFreigabeSchaltung::AUSGESCHALTET, $schaltung->art);
        $mails = self::getMailerMessages();
        self::assertCount(2, $mails);
        self::assertInstanceOf(Email::class, $mails[1]);
        $betreff = (string) $mails[1]->getSubject();
        $text = (string) $mails[1]->getTextBody();
        foreach (['KI-Bewertung', 'Treffer nicht mehr bewertet', 'bewertet der Jobfinder weiter'] as $falsch) {
            self::assertStringNotContainsString($falsch, $betreff, $falsch);
            self::assertStringNotContainsString($falsch, $text, $falsch);
        }
        self::assertStringContainsString('die KI über das Anthropic-Konto des Betreibers ist für dich beendet', $text);
    }

    public function testOhneEingerichtetenMailversandWirdTrotzdemGeschaltetAberKeineMailVerschickt(): void
    {
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(eingerichtet: false));

        $an = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);
        $aus = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [], 50);

        self::assertFalse($an->mailVerschickt);
        self::assertFalse($aus->mailVerschickt);
        self::assertSame(KiFreigabeSchaltung::AUSGESCHALTET, $aus->art);
        self::assertCount(0, self::getMailerMessages());
    }

    public function testEinAdminAendertKeineFremdeFreigabe(): void
    {
        $zweiterAdmin = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);

        foreach ([KiFunktion::cases(), [KiFunktion::Bewerten], []] as $an) {
            try {
                $this->kiFreigaben()->schalten($zweiterAdmin, $this->jobsuchender, $an, 10);
                self::fail('FremdeKiFreigabe erwartet');
            } catch (FremdeKiFreigabe $e) {
                self::assertStringContainsString('admin@example.org', $e->getMessage());
            }
        }

        self::assertSame(50, $this->freigabe()->getTageslimit());
        self::assertFalse($this->freigabe()->istBeendet());
    }

    /**
     * Schalten zwei Admins gleichzeitig ein, sehen beide noch keine Freigabe; der zweite stößt beim Speichern auf die
     * des ersten (höchstens eine je Jobsuchendem). Simuliert mit einem Repository, das die Freigabe des ersten noch
     * nicht sieht.
     */
    public function testSchaltenZweiAdminsGleichzeitigEinGewinntDerErsteOhneFehlerseite(): void
    {
        $zweiterAdmin = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->kiFreigabeAnlegen($this->jobsuchender, $zweiterAdmin, tageslimit: 10, zugestimmtAm: null);
        self::getContainer()->set(KiFreigabeRepository::class, new class(self::getContainer()->get('doctrine')) extends KiFreigabeRepository {
            public function vonJobsuchendem(Jobsuchender $jobsuchender): ?KiFreigabe
            {
                return null;
            }
        });

        try {
            $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);
            self::fail('GleichzeitigeKiFreigabe erwartet');
        } catch (GleichzeitigeKiFreigabe $e) {
            self::assertStringContainsString('anderer Admin', $e->getMessage());
        }

        self::assertCount(0, self::getMailerMessages(), 'keine Mail für die nicht gespeicherte Freigabe');
        $zeilen = self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchAllAssociative('SELECT admin_id, tageslimit FROM ki_freigabe');
        self::assertSame([['admin_id' => $zweiterAdmin->getId(), 'tageslimit' => 10]], $zeilen, 'die Freigabe des ersten bleibt');
    }

    public function testNachDemAusschaltenKannAuchEinAndererAdminNeuFreigeben(): void
    {
        $zweiterAdmin = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);
        $this->kiFreigaben()->zustimmen($this->jobsuchender, KiFunktion::cases());
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [], 50);

        $this->kiFreigaben()->schalten($zweiterAdmin, $this->jobsuchender, KiFunktion::cases(), 5);

        $freigabe = $this->freigabe();
        self::assertSame($zweiterAdmin->getId(), $freigabe->getAdmin()?->getId());
        self::assertFalse($freigabe->istZugestimmtFuer(KiFunktion::Bewerten), 'der Jobsuchende stimmt neu zu');
    }

    public function testFuerDasEigeneKontoUndOhneAdminrechteGibtEsKeineFreigabe(): void
    {
        foreach ([[$this->admin, $this->admin], [$this->jobsuchender, $this->admin]] as [$von, $fuer]) {
            try {
                $this->kiFreigaben()->schalten($von, $fuer, KiFunktion::cases(), 50);
                self::fail('InvalidArgumentException erwartet');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], self::getContainer()->get(KiFreigabeRepository::class)->findAll());
    }

    public function testDerJobsuchendeBeendetDieFreigabeOhneMail(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);
        $this->kiFreigaben()->zustimmen($this->jobsuchender, KiFunktion::cases());

        self::assertTrue($this->kiFreigaben()->beendenDurchJobsuchenden($this->jobsuchender));

        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->jobsuchender));
        self::assertFalse($this->llm()->istEingerichtet($this->jobsuchender));
        self::assertCount(1, self::getMailerMessages(), 'nur die Mail vom Einschalten');
    }

    public function testDerHinweisAufDieBeendeteFreigabeLaesstSichAusblenden(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, KiFunktion::cases(), 50);
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [], 50);

        $this->kiFreigaben()->hinweisAusblenden($this->jobsuchender);

        self::assertNull($this->kiFreigaben()->beendeteVon($this->jobsuchender));
    }

    public function testInDerLoeschfristDesAdminsRuhenSeineFreigaben(): void
    {
        $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        self::assertSame(KiFreigabeStand::Aktiv, $this->kiFreigaben()->stand($this->freigabe()));

        self::assertTrue($this->loeschung()->beantragen($this->admin, self::TEST_PASSWORT));

        self::assertSame(KiFreigabeStand::Ruht, $this->kiFreigaben()->stand($this->freigabe()));
        self::assertFalse($this->llm()->istEingerichtet($this->jobsuchender));
    }

    public function testMitDerEndgueltigenLoeschungDesAdminsEndenSeineFreigabenMitMail(): void
    {
        $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $this->kiFreigabeAnlegen($bert, $this->admin, zugestimmtAm: null);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new LlmVerbrauch($this->jobsuchender, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable(self::JETZT), $this->admin));
        $entityManager->flush();
        $this->loeschung()->beantragen($this->admin, self::TEST_PASSWORT);
        $mailsVorher = \count(self::getMailerMessages());

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        $freigaben = self::getContainer()->get(KiFreigabeRepository::class)->findAll();
        self::assertCount(2, $freigaben, 'beendet, mit Hinweis in der App');
        foreach ($freigaben as $freigabe) {
            self::assertTrue($freigabe->istBeendet());
            self::assertNull($freigabe->getAdmin());
        }
        $mails = \array_slice(self::getMailerMessages(), $mailsVorher);
        $empfaenger = array_map(static function ($mail): string {
            self::assertInstanceOf(Email::class, $mail);
            self::assertStringContainsString('beendet', (string) $mail->getSubject());

            return $mail->getTo()[0]->getAddress();
        }, $mails);
        sort($empfaenger);
        self::assertSame(['anna@example.org', 'bert@example.org'], $empfaenger);

        // Der Verbrauch über seinen Key bleibt beim Jobsuchenden, nur ohne Verweis auf den Admin
        $verbrauch = $entityManager->getRepository(LlmVerbrauch::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmKeyHerkunft::Admin, $verbrauch[0]->getKeyHerkunft());
        self::assertNull($verbrauch[0]->getKeyAdmin());

        // Danach kann ein anderer Admin neu freigeben
        $zweiter = self::getContainer()->get(\App\Repository\JobsuchenderRepository::class)->findeMitEmail('zweiter-admin@example.org');
        $anna = self::getContainer()->get(\App\Repository\JobsuchenderRepository::class)->findeMitEmail('anna@example.org');
        self::assertNotNull($zweiter);
        self::assertNotNull($anna);
        self::assertSame(KiFreigabeSchaltung::ERTEILT, $this->kiFreigaben()->schalten($zweiter, $anna, KiFunktion::cases(), 10)->art);
    }

    /**
     * wartendeLoeschen() (#198) beendet nur die Freigaben von Konten, die es wirklich löscht: Für einen Admin, der
     * nicht wartet, bleibt alles, wie es ist, und niemand bekommt eine Mail.
     */
    public function testWartendeLoeschenLaesstDieFreigabenEinesNichtWartendenAdminsStehen(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $mailsVorher = \count(self::getMailerMessages());

        self::assertSame([], $this->loeschung()->wartendeLoeschen([(int) $this->admin->getId(), (int) $this->jobsuchender->getId()]));

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertFalse($this->freigabe()->istBeendet());
        self::assertNotNull($this->freigabe()->getAdmin());
        self::assertCount($mailsVorher, self::getMailerMessages());
    }

    public function testDieEndgueltigeLoeschungDesJobsuchendenEntferntSeineFreigabe(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $this->loeschung()->beantragen($this->jobsuchender, self::TEST_PASSWORT);
        $mailsVorher = \count(self::getMailerMessages());

        self::mockTime(new \DateTimeImmutable('2026-12-19 10:00:00'));
        self::assertSame(1, $this->loeschung()->faelligeLoeschen());

        self::assertSame([], self::getContainer()->get(KiFreigabeRepository::class)->findAll());
        self::assertCount($mailsVorher, self::getMailerMessages(), 'keine Mail an ein gelöschtes Konto');
    }

    public function testSpeichernOhneHakenErteiltNichtsUndSchicktKeineMail(): void
    {
        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [], 50);

        self::assertSame(KiFreigabeSchaltung::UNVERAENDERT, $schaltung->art);
        self::assertFalse($schaltung->mailVerschickt);
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->jobsuchender));
        self::assertCount(0, self::getMailerMessages());
    }

    /**
     * Die Mail zur erteilten Freigabe nennt die erteilten Funktionen und nur deren Daten (#287).
     */
    public function testErteiltWerdenNurDieAngehaktenFunktionenUndDieMailNenntNurDiese(): void
    {
        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Vorausfuellen], 50);

        self::assertSame(KiFreigabeSchaltung::ERTEILT, $schaltung->art);
        self::assertSame([KiFunktion::Vorausfuellen], $schaltung->funktionen);
        self::assertSame([KiFunktion::Vorausfuellen], $this->freigabe()->funktionen());
        self::assertSame(KiFreigabeStand::Aus, $this->kiFreigaben()->stand($this->freigabe(), KiFunktion::Bewerten));
        self::assertSame(KiFreigabeStand::WartetAufZustimmung, $this->kiFreigaben()->stand($this->freigabe(), KiFunktion::Vorausfuellen));
        $mails = self::getMailerMessages();
        self::assertCount(1, $mails);
        self::assertInstanceOf(Email::class, $mails[0]);
        $text = (string) $mails[0]->getTextBody();
        self::assertStringContainsString('Vorausfüllen', $text);
        self::assertStringContainsString('nur der Text der Anzeige oder der abgerufenen Seite', $text);
        self::assertStringNotContainsString('Lebenslauf', $text, 'nur die Daten der erteilten Funktionen');
        self::assertStringNotContainsString('- Bewerten', $text);
    }

    /**
     * Fällt eine von mehreren Funktionen weg oder kommt eine dazu, geht keine Mail raus; die neue wartet auf Zustimmung,
     * die übrigen laufen weiter (#287).
     */
    public function testFaelltEineFunktionWegOderKommtEineDazuGehtKeineMailRaus(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen], 50);
        $this->kiFreigaben()->zustimmen($this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen]);
        $mailsVorher = \count(self::getMailerMessages());

        $weg = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten], 50);
        self::assertSame(KiFreigabeSchaltung::GEAENDERT, $weg->art);
        self::assertSame([], $weg->dazu);
        self::assertSame([KiFunktion::Vorausfuellen], $weg->weg);
        self::assertFalse($weg->tageslimitGeaendert);
        self::assertFalse($weg->mailVerschickt);

        self::mockTime(new \DateTimeImmutable('2026-12-13 10:00:00'));
        $dazu = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen], 40);
        self::assertSame([KiFunktion::Vorausfuellen], $dazu->dazu);
        self::assertSame([], $dazu->weg);
        self::assertTrue($dazu->tageslimitGeaendert);
        self::assertCount($mailsVorher, self::getMailerMessages(), 'keine Mail beim Umschalten einzelner Funktionen');

        $freigabe = $this->freigabe();
        self::assertSame(KiFreigabeStand::Aktiv, $this->kiFreigaben()->stand($freigabe, KiFunktion::Bewerten), 'läuft ohne Unterbrechung weiter');
        self::assertSame(KiFreigabeStand::WartetAufZustimmung, $this->kiFreigaben()->stand($freigabe, KiFunktion::Vorausfuellen), 'früher schon freigegeben, trotzdem neu zustimmen');
        self::assertSame(KiFreigabeStand::Aktiv, $this->kiFreigaben()->stand($freigabe), 'die ganze Freigabe');
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->wartendeFunktionen());
    }

    /**
     * Die Zustimmung gilt nur für die Funktionen, die der Hinweis beim Klick gezeigt hat (#287).
     */
    public function testDieZustimmungGiltNurFuerDieGezeigtenFunktionen(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten], 50);
        // Inzwischen gibt der Admin auch Vorausfüllen frei; der Hinweis zeigte nur Bewerten
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen], 50);

        self::assertSame([KiFunktion::Bewerten], $this->kiFreigaben()->zustimmen($this->jobsuchender, [KiFunktion::Bewerten]));

        $freigabe = $this->freigabe();
        self::assertTrue($freigabe->istZugestimmtFuer(KiFunktion::Bewerten));
        self::assertSame([KiFunktion::Vorausfuellen], $freigabe->wartendeFunktionen(), 'wartet weiter');
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $freigabe->zugestimmtAmFuer(KiFunktion::Bewerten));
    }

    /**
     * Der Jobsuchende beendet (oder lehnt ab) eine Funktion einzeln; mit der letzten endet die Freigabe, ohne Mail.
     */
    public function testDerJobsuchendeBeendetEineFunktionEinzelnUndMitDerLetztenDieFreigabeOhneMail(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Vorausfuellen], 50);
        $this->kiFreigaben()->zustimmen($this->jobsuchender, [KiFunktion::Bewerten]);
        $mailsVorher = \count(self::getMailerMessages());

        self::assertSame(KiFreigaben::FUNKTION_BEENDET, $this->kiFreigaben()->funktionBeendenDurchJobsuchenden($this->jobsuchender, KiFunktion::Vorausfuellen));
        self::assertNull($this->kiFreigaben()->funktionBeendenDurchJobsuchenden($this->jobsuchender, KiFunktion::Vorausfuellen), 'schon beendet');
        self::assertSame([KiFunktion::Bewerten], $this->freigabe()->funktionen());
        self::assertTrue($this->freigabe()->istZugestimmtFuer(KiFunktion::Bewerten), 'die andere läuft weiter');

        self::assertSame(KiFreigaben::FREIGABE_BEENDET, $this->kiFreigaben()->funktionBeendenDurchJobsuchenden($this->jobsuchender, KiFunktion::Bewerten));
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->jobsuchender));
        self::assertCount($mailsVorher, self::getMailerMessages(), 'keine Mail');
    }

    /**
     * Anschreiben (#288) haben ein eigenes Tageslimit, vorbelegt mit 5; der Admin ändert es ohne Mail, die Mail beim
     * Erteilen nennt es mit den Daten der Anschreiben.
     */
    public function testAnschreibenHabenEinEigenesTageslimitVorbelegtMit5(): void
    {
        $schaltung = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Anschreiben], 50);

        self::assertSame(KiFreigabeSchaltung::ERTEILT, $schaltung->art);
        self::assertSame(5, $this->kiFreigaben()->standardTageslimitAnschreiben());
        self::assertSame(5, $this->freigabe()->getTageslimitAnschreiben());
        self::assertSame(50, $this->freigabe()->getTageslimit());
        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('- Anschreiben:', $text);
        self::assertStringContainsString('Musteranschreiben, die Stelle und die Ansprechpartner des Treffers mit allen Angaben', $text);
        self::assertStringContainsString('der aktuelle Text und deine Anweisung', $text);
        self::assertStringContainsString('Eigenes Tageslimit: bis zu 5 Anschreiben-Calls pro Tag', $text);

        $geaendert = $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Anschreiben], 50, 8);
        self::assertSame(KiFreigabeSchaltung::GEAENDERT, $geaendert->art);
        self::assertTrue($geaendert->tageslimitAnschreibenGeaendert);
        self::assertFalse($geaendert->tageslimitGeaendert);
        self::assertSame(8, $this->freigabe()->getTageslimitAnschreiben());
        self::assertCount(1, self::getMailerMessages(), 'keine Mail beim Ändern');

        // Ohne Angabe bleibt das Tageslimit für Anschreiben einer offenen Freigabe
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Bewerten, KiFunktion::Anschreiben], 50);
        self::assertSame(8, $this->freigabe()->getTageslimitAnschreiben());
    }

    public function testBestehendeFreigabenBekommenAnschreibenNichtDazu(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);

        $freigabe = $this->freigabe();
        self::assertSame([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], $freigabe->funktionen());
        self::assertSame(KiFreigabeStand::Aus, $this->kiFreigaben()->stand($freigabe, KiFunktion::Anschreiben));
        self::assertFalse($this->llm()->istFuerAnschreibenEingerichtet($this->jobsuchender));
    }

    public function testDerJobsuchendeSenktDasTageslimitFuerAnschreiben(): void
    {
        $this->kiFreigaben()->schalten($this->admin, $this->jobsuchender, [KiFunktion::Anschreiben], 50, 6);

        self::assertTrue($this->kiFreigaben()->tageslimitAnschreibenSenken($this->jobsuchender, 2));
        self::assertSame(2, $this->freigabe()->wirksamesTageslimitAnschreiben());
        self::assertSame(50, $this->freigabe()->wirksamesTageslimit());
    }

    private function freigabe(): KiFreigabe
    {
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->jobsuchender);
        self::assertNotNull($freigabe);

        return $freigabe;
    }

    private function kiFreigaben(): KiFreigaben
    {
        return self::getContainer()->get(KiFreigaben::class);
    }

    private function loeschung(): Kontoloeschung
    {
        return self::getContainer()->get(Kontoloeschung::class);
    }

    private function llm(): Llm
    {
        return $this->llmBauen(new LlmAnbieterAttrappe());
    }
}

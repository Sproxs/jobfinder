<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeStand;
use App\Entity\KiFunktion;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\TageslimitErreicht;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Wahl des API-Keys mit KI-Freigabe (ADR 0008, #196): 1. der gültige eigene Key, sonst 2. bei aktiver Freigabe der
 * gültige Key des freigebenden Admins, sonst kein Call; Tageslimit der Freigabe, K5 für den Key des Admins und die
 * Herkunft des Keys im Verbrauch.
 */
final class LlmKiFreigabeTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string KEY_JOBSUCHENDER = 'sk-ant-api03-anna-0123456789abcdefghijklmnopqrstuvwxyz';
    private const string KEY_ADMIN = 'sk-ant-api03-admin-9876543210zyxwvutsrqponmlkjihgfedcba';

    private EntityManagerInterface $em;
    private LlmAnbieterAttrappe $anbieter;
    private Jobsuchender $jobsuchender;
    private Jobsuchender $admin;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->anbieter = new LlmAnbieterAttrappe();
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($this->admin, self::KEY_ADMIN);
        self::mockTime(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone('Europe/Berlin')));
    }

    public function testEinGueltigerEigenerKeyGehtVor(): void
    {
        $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_JOBSUCHENDER);
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);

        $this->llm()->anfragen($this->anfrage());

        self::assertSame([self::KEY_JOBSUCHENDER], $this->anbieter->apiKeys);
        self::assertSame(LlmKeyHerkunft::Eigener, $this->verbrauch()[0]->getKeyHerkunft());
        self::assertNull($this->verbrauch()[0]->getKeyAdmin());
    }

    public function testOhneEigenenKeyLaeuftDerCallUeberDenKeyDesAdmins(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $llm = $this->llm();

        self::assertTrue($llm->zustand($this->jobsuchender)->istUeberFreigabe());
        $llm->anfragen($this->anfrage());

        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
        $verbrauch = $this->verbrauch();
        self::assertCount(1, $verbrauch);
        self::assertSame($this->jobsuchender->getId(), $verbrauch[0]->getJobsuchender()->getId(), 'der Call zählt für den Jobsuchenden');
        self::assertSame(LlmKeyHerkunft::Admin, $verbrauch[0]->getKeyHerkunft());
        self::assertSame($this->admin->getId(), $verbrauch[0]->getKeyAdmin()?->getId());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function eigeneKeysOhneGueltigkeit(): iterable
    {
        yield 'ungültig geworden' => ['ungueltig'];
        yield 'nicht entschlüsselbar' => ['nicht_entschluesselbar'];
    }

    #[DataProvider('eigeneKeysOhneGueltigkeit')]
    public function testWirdDerEigeneKeyUngueltigSpringtDerKeyDesAdminsEin(string $fall): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        if ('ungueltig' === $fall) {
            $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_JOBSUCHENDER);
            $this->apiKeyAlsUngueltigMarkieren($this->jobsuchender, new \DateTimeImmutable('2026-12-09 10:00:00'));
        } else {
            $this->apiKeyNichtEntschluesselbar($this->jobsuchender);
        }

        $this->llm()->anfragen($this->anfrage());

        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
    }

    public function testMeldetAnthropic401FuerDenEigenenKeyGehtDerNaechsteCallUeberDenAdmin(): void
    {
        $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_JOBSUCHENDER);
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        try {
            $llm->anfragen($this->anfrage());
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler) {
        }
        $this->anbieter->fehler = null;

        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender)));

        self::assertSame([self::KEY_JOBSUCHENDER, self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertNull($this->neu($this->admin)->getApiKeyUngueltigSeit(), 'nur der eigene Key ist ungültig');
    }

    public function testSindAnschreibenNichtFreigegebenFindetKeinCallStattUndDerHinweisNenntDenEigenenKey(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: [KiFunktion::Bewerten]);
        $llm = $this->llm();

        foreach ([LlmZweck::Anschreiben, LlmZweck::Ueberarbeiten] as $zweck) {
            try {
                $llm->anfragen($this->anfrage(zweck: $zweck));
                self::fail('LlmFehler erwartet');
            } catch (LlmFehler $fehler) {
                self::assertSame(LlmFehlergrund::NichtEingerichtet, $fehler->grund);
                self::assertStringContainsString('Anschreiben sind für dich nicht freigegeben, du brauchst einen eigenen API-Key.', $fehler->getMessage());
            }
        }
        self::assertFalse($llm->istFuerAnschreibenEingerichtet($this->jobsuchender));
        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->verbrauch());

        // Bewerten geht weiter über die Freigabe
        $llm->anfragen($this->anfrage());
        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
    }

    public function testFreigegebeneUndZugestimmteAnschreibenLaufenUeberDenKeyDesAdmins(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: [KiFunktion::Anschreiben]);
        $llm = $this->llm();

        self::assertTrue($llm->istFuerAnschreibenEingerichtet($this->jobsuchender));
        self::assertFalse($llm->istEingerichtet($this->jobsuchender), 'Bewerten ist nicht freigegeben');
        $llm->anfragen($this->anfrage(zweck: LlmZweck::Anschreiben));
        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender), LlmZweck::Ueberarbeiten));

        self::assertSame([self::KEY_ADMIN, self::KEY_ADMIN], $this->anbieter->apiKeys);
        foreach ($this->verbrauch() as $eintrag) {
            self::assertSame(LlmKeyHerkunft::Admin, $eintrag->getKeyHerkunft());
            self::assertSame($this->admin->getId(), $eintrag->getKeyAdmin()?->getId());
        }
    }

    public function testFreigegebeneAnschreibenOhneZustimmungLaufenNichtUeberDenAdmin(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, zugestimmtAm: null, funktionen: [KiFunktion::Anschreiben]);
        $llm = $this->llm();

        self::assertSame(KiFreigabeStand::WartetAufZustimmung, $llm->zustand($this->jobsuchender, KiFunktion::Anschreiben)->freigabeStand);
        try {
            $llm->anfragen($this->anfrage(zweck: LlmZweck::Anschreiben));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $fehler) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $fehler->grund);
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testFuerAnschreibenGehtEinGueltigerEigenerKeyVorMitDemEigenenTageslimitFuerAnschreiben(): void
    {
        $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_JOBSUCHENDER);
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: [KiFunktion::Anschreiben], tageslimitAnschreiben: 1);
        $llm = $this->llmBauen($this->anbieter, standardTageslimitAnschreiben: 3);

        self::assertSame(3, $llm->tageslimitAnschreiben($this->jobsuchender));
        $llm->anfragen($this->anfrage(zweck: LlmZweck::Anschreiben));
        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender), LlmZweck::Anschreiben));

        self::assertSame([self::KEY_JOBSUCHENDER, self::KEY_JOBSUCHENDER], $this->anbieter->apiKeys);
        self::assertSame(1, $llm->restAnschreibenHeute($this->neu($this->jobsuchender)));
    }

    public function testDasTageslimitFuerAnschreibenDerFreigabeZaehltNurAnschreibenUeberDenAdminUndUmgekehrt(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, tageslimit: 1, funktionen: KiFunktion::cases(), tageslimitAnschreiben: 2);
        // Ein Anschreiben mit dem früheren eigenen Key zählt nicht fürs Tageslimit für Anschreiben der Freigabe
        $this->em->persist(new LlmVerbrauch($this->jobsuchender, LlmZweck::Anschreiben, 'claude-sonnet-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00')));
        $this->em->flush();
        $llm = $this->llmBauen($this->anbieter, standardTageslimitAnschreiben: 20);

        self::assertSame(2, $llm->tageslimitAnschreiben($this->jobsuchender), 'das Limit des Wegs über die Freigabe');
        self::assertSame(2, $llm->restAnschreibenHeute($this->jobsuchender));
        $llm->anfragen($this->anfrage());
        self::assertSame(0, $llm->restHeute($this->neu($this->jobsuchender)));
        self::assertSame(2, $llm->restAnschreibenHeute($this->neu($this->jobsuchender)), 'Bewerten zählt nicht fürs Tageslimit für Anschreiben');

        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender), LlmZweck::Anschreiben));
        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender), LlmZweck::Ueberarbeiten));
        try {
            $llm->anfragen($this->anfrage($this->neu($this->jobsuchender), LlmZweck::Anschreiben));
            self::fail('TageslimitErreicht erwartet');
        } catch (TageslimitErreicht $e) {
            self::assertSame(2, $e->tageslimit);
        }
        self::assertSame(1, $llm->callsUeberAdminHeute($this->neu($this->jobsuchender)), 'Anschreiben zählen nicht ins andere Tageslimit der Freigabe');
        self::assertSame(2, $llm->callsAnschreibenUeberAdminHeute($this->neu($this->jobsuchender)));
        self::assertCount(3, $this->anbieter->anfragen);
    }

    public function testDerJobsuchendeKannDasTageslimitFuerAnschreibenDerFreigabeNurSenken(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: [KiFunktion::Anschreiben], tageslimitAnschreiben: 5);
        $freigabe->tageslimitAnschreibenSenken(1);
        $this->em->flush();
        // Ein eigenes Tageslimit für Anschreiben aus den Einstellungen gilt nur für den eigenen Key
        $this->jobsuchender->setTageslimitAnschreiben(1000);
        $this->em->flush();
        $llm = $this->llm();

        self::assertSame(1, $llm->tageslimitAnschreiben($this->jobsuchender));
        $llm->anfragen($this->anfrage(zweck: LlmZweck::Anschreiben));
        $this->expectException(TageslimitErreicht::class);
        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender), LlmZweck::Anschreiben));
    }

    public function testMeldetAnthropicBeiAnschreibenUeberDenAdminFehlendesGuthabenFragtDerNaechsteVersuchTrotzdemAn(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: KiFunktion::cases());
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'Your credit balance is too low');

        try {
            $llm->anfragen($this->anfrage(zweck: LlmZweck::Anschreiben));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht $e) {
            self::assertTrue($e->ueberBetreiber, 'das Guthaben des Betreibers');
        }
        // Bewerten pausiert eine Stunde, Anschreiben fragen erneut an (#285)
        try {
            $llm->anfragen($this->anfrage($this->neu($this->jobsuchender)));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        self::assertCount(1, $this->anbieter->anfragen);
        $this->anbieter->fehler = null;
        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender), LlmZweck::Ueberarbeiten));
        self::assertCount(2, $this->anbieter->anfragen);
        self::assertSame(1, $llm->callsAnschreibenUeberAdminHeute($this->neu($this->jobsuchender)), 'der abgelehnte Call zählt nicht');
    }

    public function testMeldetAnthropicBeimEigenenKeyFehlendesGuthabenIstEsNichtDasDesBetreibers(): void
    {
        $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_JOBSUCHENDER);
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'Your credit balance is too low');

        try {
            $llm->anfragen($this->anfrage(zweck: LlmZweck::Anschreiben));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht $e) {
            self::assertFalse($e->ueberBetreiber);
        }
    }

    public function testWeistAnthropicBeiAnschreibenDenKeyDesAdminsAbRuhtDieFreigabe(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: KiFunktion::cases());
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');

        try {
            $llm->anfragen($this->anfrage(zweck: LlmZweck::Anschreiben));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::Zugang, $e->grund);
        }

        self::assertNotNull($this->neu($this->admin)->getApiKeyUngueltigSeit());
        foreach (KiFunktion::cases() as $funktion) {
            self::assertSame(KiFreigabeStand::Ruht, $llm->zustand($this->neu($this->jobsuchender), $funktion)->freigabeStand);
        }
    }

    public function testVorDerZustimmungFindetKeinCallStatt(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, zugestimmtAm: null);
        $llm = $this->llm();

        self::assertSame(KiFreigabeStand::WartetAufZustimmung, $llm->zustand($this->jobsuchender)->freigabeStand);
        $this->keinCallErwartet($llm, 'Kein API-Key hinterlegt');
    }

    public function testEineBeendeteFreigabeWirktNicht(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $freigabe->beenden(new \DateTimeImmutable('2026-12-10 13:00:00'));
        $this->em->flush();

        $this->keinCallErwartet($this->llm(), 'Kein API-Key hinterlegt');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminKeysOhneGueltigkeit(): iterable
    {
        yield 'Admin ohne Key' => ['ohne'];
        yield 'Key des Admins ungültig' => ['ungueltig'];
        yield 'Key des Admins nicht entschlüsselbar' => ['nicht_entschluesselbar'];
        yield 'Admin in der Löschfrist' => ['loeschfrist'];
    }

    #[DataProvider('adminKeysOhneGueltigkeit')]
    public function testOhneGueltigenKeyDesAdminsRuhtDieFreigabeOhneCallUndOhneFehler(string $fall): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        match ($fall) {
            'ohne' => $this->apiKeyEntfernen($this->admin),
            'ungueltig' => $this->apiKeyAlsUngueltigMarkieren($this->admin, new \DateTimeImmutable('2026-12-09 10:00:00')),
            'nicht_entschluesselbar' => $this->apiKeyNichtEntschluesselbar($this->admin),
            default => $this->loeschfristBeginnen($this->admin),
        };
        $llm = $this->llm();

        $weg = $llm->zustand($this->neu($this->jobsuchender));
        self::assertSame(KiFreigabeStand::Ruht, $weg->freigabeStand);
        self::assertFalse($weg->istBereit());
        self::assertSame('Bewertung aus: Key des Betreibers fehlt', $weg->bewertungAus());
        $fehler = $this->keinCallErwartet($llm, 'KI über den Betreiber ruht');
        self::assertStringNotContainsString(self::KEY_ADMIN, $fehler->getMessage());
    }

    public function testMitNeuemGueltigemKeyDesAdminsLaeuftDieRuhendeFreigabeWeiter(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $this->apiKeyAlsUngueltigMarkieren($this->admin, new \DateTimeImmutable('2026-12-09 10:00:00'));
        $llm = $this->llm();
        $this->keinCallErwartet($llm, 'KI über den Betreiber ruht');

        $this->apiKeyHinterlegen($this->admin, self::KEY_ADMIN);
        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender)));

        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
    }

    public function testUeberDenKeyDesAdminsGiltDasTageslimitDerFreigabe(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, tageslimit: 2);
        // Calls mit dem früheren eigenen Key zählen nicht fürs Tageslimit der Freigabe
        $this->em->persist(new LlmVerbrauch($this->jobsuchender, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00')));
        $this->em->flush();
        $llm = $this->llm(standardTageslimit: 300);

        self::assertSame(2, $llm->tageslimit($this->jobsuchender));
        self::assertSame(2, $llm->restHeute($this->jobsuchender));
        $llm->anfragen($this->anfrage());
        $llm->anfragen($this->anfrage());

        try {
            $llm->anfragen($this->anfrage());
            self::fail('TageslimitErreicht erwartet');
        } catch (TageslimitErreicht $e) {
            self::assertSame(2, $e->tageslimit);
        }
        self::assertCount(2, $this->anbieter->anfragen);
    }

    /**
     * Ein wegen Guthaben abgelehnter Call über den Key des Admins zählt nicht fürs Tageslimit der Freigabe (#285).
     */
    public function testEinWegenGuthabenAbgelehnterCallZaehltNichtFuersTageslimitDerFreigabe(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, tageslimit: 1);
        $llm = $this->llm(standardTageslimit: 300);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'Your credit balance is too low');

        try {
            $llm->anfragen($this->anfrage());
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        $this->anbieter->fehler = null;

        self::assertCount(1, $this->verbrauch(), 'der abgelehnte Call steht im Protokoll');
        self::assertSame(LlmKeyHerkunft::Admin, $this->verbrauch()[0]->getKeyHerkunft());
        self::assertTrue($this->verbrauch()[0]->istWegenGuthabenAbgelehnt());
        self::assertSame(1, $llm->restHeute($this->neu($this->jobsuchender)), 'zählt nicht fürs Tageslimit der Freigabe');

        // Nach der Pause geht der Call über die Freigabe trotz Limit 1 raus
        self::mockTime(new \DateTimeImmutable('2026-12-10 15:00:00', new \DateTimeZone('Europe/Berlin')));
        $llm->anfragen($this->anfrage($this->neu($this->jobsuchender)));
        self::assertSame([self::KEY_ADMIN, self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertSame(0, $llm->restHeute($this->neu($this->jobsuchender)));
    }

    public function testDerJobsuchendeKannDasTageslimitNurSenken(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, tageslimit: 5);
        $freigabe->tageslimitSenken(1);
        $this->em->flush();
        // Ein eigenes Tageslimit aus den Einstellungen gilt nur für den eigenen Key
        $this->jobsuchender->setTageslimit(1000);
        $this->em->flush();
        $llm = $this->llm();

        self::assertSame(1, $llm->tageslimit($this->jobsuchender));
        $llm->anfragen($this->anfrage());
        $this->expectException(TageslimitErreicht::class);
        $llm->anfragen($this->anfrage());
    }

    public function testMeldetAnthropicZugangVerweigertFuerDenKeyDesAdminsIstErFuerIhnUndAlleSeineFreigabenUngueltig(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $this->kiFreigabeAnlegen($bert, $this->admin);
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 403 permission_error');

        try {
            $llm->anfragen($this->anfrage());
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::Zugang, $e->grund);
        }

        self::assertNotNull($this->neu($this->admin)->getApiKeyUngueltigSeit(), 'der Key des Admins ist ungültig');
        self::assertNull($this->neu($this->jobsuchender)->getApiKeyUngueltigSeit());
        self::assertSame(KiFreigabeStand::Ruht, $llm->zustand($this->neu($bert))->freigabeStand);
        self::assertFalse($llm->zustand($this->neu($this->admin))->istBereit(), 'auch für den Admin selbst kein Call mehr');
        $this->keinCallErwartet($llm, 'KI über den Betreiber ruht', $this->neu($bert), bisher: 1);
    }

    public function testAufgebrauchtesGuthabenDesAdminsPausiertAlleSeineFreigabenUndIhnEineStunde(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $this->kiFreigabeAnlegen($bert, $this->admin);
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'Your credit balance is too low');

        try {
            $llm->anfragen($this->anfrage());
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        $this->anbieter->fehler = null;

        foreach ([$bert, $this->admin] as $betroffen) {
            try {
                $llm->anfragen($this->anfrage($this->neu($betroffen)));
                self::fail('GuthabenAufgebraucht erwartet');
            } catch (GuthabenAufgebraucht) {
            }
        }
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertNull($this->neu($this->admin)->getApiKeyUngueltigSeit(), 'der Key bleibt gültig');

        // Vorausfüllen über die Freigabe fragt trotz Pause an (#285) …
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'Your credit balance is too low');
        try {
            $llm->anfragen(new LlmAnfrage('System', 'Eingabe', ['type' => 'object'], LlmZweck::Vorausfuellen, $this->neu($bert)));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        self::assertCount(2, $this->anbieter->anfragen);
        self::assertTrue($llm->guthabenAufgebraucht($this->neu($bert)));
        $this->anbieter->fehler = null;

        // … und eine Stunde nach der letzten Ablehnung geht das Bewerten über die Freigabe weiter
        self::mockTime(new \DateTimeImmutable('2026-12-10 15:00:00', new \DateTimeZone('Europe/Berlin')));
        $llm->anfragen($this->anfrage($this->neu($bert)));
        self::assertSame([self::KEY_ADMIN, self::KEY_ADMIN, self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertFalse($llm->guthabenAufgebraucht($this->neu($this->jobsuchender)), 'ein gelungener Call über den Key des Admins');
    }

    public function testInDerLoeschfristDesJobsuchendenFindetKeinCallStatt(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $this->loeschfristBeginnen($this->jobsuchender);

        $this->keinCallErwartet($this->llm(), 'Löschfrist');
    }

    public function testDerKeyDesAdminsStehtInKeinemLogEintrag(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin);
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $zeilen = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->zeilen[] = $message.' '.json_encode($context);
            }
        };
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        $llm = $this->llmBauen($this->anbieter, logger: $logger);

        try {
            $llm->anfragen($this->anfrage());
        } catch (LlmFehler $e) {
            self::assertStringNotContainsString(self::KEY_ADMIN, $e->getMessage());
        }

        self::assertNotSame([], $logger->zeilen);
        foreach ($logger->zeilen as $zeile) {
            self::assertStringNotContainsString(self::KEY_ADMIN, $zeile);
            self::assertStringNotContainsString('sk-ant-', $zeile);
        }
    }

    /**
     * Je Funktion (#287): Ein Call läuft nur dann über den Key des Admins, wenn genau diese Funktion freigegeben und
     * zugestimmt ist.
     */
    public function testEinCallLaeuftNurUeberDieFreigabeWennGenauDieseFunktionFreigegebenUndZugestimmtIst(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: [KiFunktion::Vorausfuellen]);
        $llm = $this->llm();

        $this->llm()->anfragen($this->anfrage(zweck: LlmZweck::Vorausfuellen));
        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);

        $e = $this->keinCallErwartet($llm, 'Bewerten ist in deiner KI-Freigabe nicht freigegeben', bisher: 1);
        self::assertStringNotContainsString('Kein API-Key hinterlegt', $e->getMessage());
        $weg = $llm->zustand($this->neu($this->jobsuchender), KiFunktion::Bewerten);
        self::assertSame(KiFreigabeStand::Aus, $weg->freigabeStand);
        self::assertSame('Bewertung aus: nicht freigegeben', $weg->bewertungAus());
        self::assertSame(KiFreigabeStand::Aktiv, $llm->zustand($this->neu($this->jobsuchender), KiFunktion::Vorausfuellen)->freigabeStand);
    }

    public function testEineFreigegebeneFunktionOhneZustimmungLaeuftNichtUeberDenAdmin(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, zugestimmtAm: null);
        $freigabe->zustimmen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-10 10:00:00'));
        $this->em->flush();
        $llm = $this->llm();

        self::assertSame(KiFreigabeStand::WartetAufZustimmung, $llm->zustand($this->neu($this->jobsuchender), KiFunktion::Bewerten)->freigabeStand);
        $this->keinCallErwartet($llm, 'Kein API-Key hinterlegt');

        $llm->anfragen($this->anfrage(zweck: LlmZweck::Vorausfuellen));
        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
    }

    /**
     * Beim Vorausfüllen entsprechend (#287): Hinweis „nicht freigegeben“ statt „kein API-Key hinterlegt“.
     */
    public function testIstVorausfuellenNichtFreigegebenNenntDerHinweisDas(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: [KiFunktion::Bewerten]);
        $llm = $this->llm();

        $hinweis = $llm->zustand($this->neu($this->jobsuchender), KiFunktion::Vorausfuellen)->hinweis();

        self::assertStringContainsString('Vorausfüllen ist in deiner KI-Freigabe nicht freigegeben', $hinweis);
        self::assertStringContainsString('von Hand', $hinweis);
        try {
            $llm->anfragen($this->anfrage(zweck: LlmZweck::Vorausfuellen));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $e->grund);
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testEinGueltigerEigenerKeyGehtFuerJedeFunktionVorAuchFuerEineNichtFreigegebene(): void
    {
        $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_JOBSUCHENDER);
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: [KiFunktion::Vorausfuellen]);
        $llm = $this->llm();

        $llm->anfragen($this->anfrage());
        $llm->anfragen($this->anfrage(zweck: LlmZweck::Vorausfuellen));

        self::assertSame([self::KEY_JOBSUCHENDER, self::KEY_JOBSUCHENDER], $this->anbieter->apiKeys);
        self::assertNull($llm->zustand($this->neu($this->jobsuchender), KiFunktion::Bewerten)->bewertungAus());
    }

    #[DataProvider('adminKeysOhneGueltigkeit')]
    public function testRuhtDieFreigabeRuhtSieFuerAlleFunktionenZugleich(string $fall): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, funktionen: KiFunktion::cases());
        match ($fall) {
            'ohne' => $this->apiKeyEntfernen($this->admin),
            'ungueltig' => $this->apiKeyAlsUngueltigMarkieren($this->admin, new \DateTimeImmutable('2026-12-09 10:00:00')),
            'nicht_entschluesselbar' => $this->apiKeyNichtEntschluesselbar($this->admin),
            default => $this->loeschfristBeginnen($this->admin),
        };
        $llm = $this->llm();

        foreach (KiFunktion::cases() as $funktion) {
            self::assertSame(KiFreigabeStand::Ruht, $llm->zustand($this->neu($this->jobsuchender), $funktion)->freigabeStand, $funktion->value);
        }
        $this->keinCallErwartet($llm, 'ruht');
    }

    public function testDieTestanfrageLaeuftUeberDieFreigabeSobaldEineFunktionAktivIst(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, zugestimmtAm: null);
        $llm = $this->llm();
        self::assertFalse($llm->zustand($this->neu($this->jobsuchender), null)->istBereit(), 'ohne Zustimmung');

        $freigabe->zustimmen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-10 10:00:00'));
        $this->em->flush();
        $llm->anfragen($this->anfrage(zweck: LlmZweck::Probe));

        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertSame(LlmKeyHerkunft::Admin, $this->verbrauch()[0]->getKeyHerkunft());
    }

    public function testBewertenUndVorausfuellenTeilenSichDasEineTageslimitDerFreigabe(): void
    {
        $this->kiFreigabeAnlegen($this->jobsuchender, $this->admin, tageslimit: 2);
        $llm = $this->llm();

        $llm->anfragen($this->anfrage());
        self::assertSame(1, $llm->restHeute($this->neu($this->jobsuchender), KiFunktion::Vorausfuellen));
        $llm->anfragen($this->anfrage(zweck: LlmZweck::Vorausfuellen));

        try {
            $llm->anfragen($this->anfrage());
            self::fail('TageslimitErreicht erwartet');
        } catch (TageslimitErreicht $e) {
            self::assertSame(2, $e->tageslimit);
        }
        self::assertSame(0, $llm->restHeute($this->neu($this->jobsuchender), KiFunktion::Vorausfuellen));
        self::assertCount(2, $this->anbieter->anfragen);
    }

    private function llm(int $standardTageslimit = 300): Llm
    {
        return $this->llmBauen($this->anbieter, $standardTageslimit);
    }

    private function anfrage(?Jobsuchender $jobsuchender = null, LlmZweck $zweck = LlmZweck::Bewerten): LlmAnfrage
    {
        return new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], $zweck, $jobsuchender ?? $this->jobsuchender);
    }

    private function keinCallErwartet(Llm $llm, string $hinweis, ?Jobsuchender $jobsuchender = null, int $bisher = 0): LlmFehler
    {
        try {
            $llm->anfragen($this->anfrage($jobsuchender ?? $this->neu($this->jobsuchender)));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $e->grund);
            self::assertStringContainsString($hinweis, $e->getMessage());
        }
        self::assertCount($bisher, $this->anbieter->anfragen, 'kein Call');
        self::assertCount($bisher, $this->verbrauch(), 'nichts protokolliert');

        return $e;
    }

    private function loeschfristBeginnen(Jobsuchender $jobsuchender): void
    {
        $verwaltet = $this->neu($jobsuchender);
        $verwaltet->loeschungBeantragen(new \DateTimeImmutable('2026-12-09 10:00:00'));
        $this->em->flush();
    }

    private function neu(Jobsuchender $jobsuchender): Jobsuchender
    {
        $geladen = $this->em->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($geladen);

        return $geladen;
    }

    /**
     * @return list<LlmVerbrauch>
     */
    private function verbrauch(): array
    {
        return $this->em->getRepository(LlmVerbrauch::class)->findBy([], ['id' => 'ASC']);
    }
}

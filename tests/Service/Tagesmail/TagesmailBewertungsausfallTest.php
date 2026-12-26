<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmail;
use App\Service\Tagesmail\TagesmailAbbestellung;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Tagesmail\TagesmailNichtVerschickt;
use App\Service\Tagesmail\Tagesmailversand;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\MailTransportAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Hinweis in der Tagesmail, wenn die KI-Bewertung ausfällt (Konzept § 4.8, #265): Wartet ein Treffer, der in die Mail
 * kommen könnte, länger als 24 Stunden auf seine Bewertung, steht in der nächsten Tagesmail einmal je Ausfall, wie
 * viele Treffer warten, der Grund und ein Link zu den Einstellungen.
 */
final class TagesmailBewertungsausfallTest extends KernelTestCase
{
    use LlmBauen;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-26 07:00:00';
    private const string EINGESCHALTET = '2026-12-24 10:00:00';
    private const string KEY_AM = '2026-12-01 00:00:00';
    /** Mehr als 24 Stunden vor JETZT */
    private const string ALT = '2026-12-24 12:00:00';
    /** Weniger als 24 Stunden vor JETZT */
    private const string JUNG = '2026-12-25 12:00:00';

    private string $zeitzoneVorher;

    private LlmAnbieterAttrappe $anbieter;

    private MailTransportAttrappe $mailserver;

    protected function setUp(): void
    {
        $this->zeitzoneVorher = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->anbieter = new LlmAnbieterAttrappe(daten: []);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $this->mailserver = new MailTransportAttrappe(self::getContainer()->get(EventDispatcherInterface::class));
        $container = self::getContainer();
        $container->set(Tagesmail::class, new Tagesmail($this->mailserver, 'jobfinder@example.org', $container->get(TagesmailAbbestellung::class), $container->get(UrlGeneratorInterface::class), 'http://localhost:8080'));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->zeitzoneVorher);
    }

    public function testWartetEinTrefferLaengerAls24StundenStehtDerHinweisMitZahlGrundUndLinkInDerMail(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Wartet lange', self::ALT);
        $this->treffer($anna, 'Wartet auch lange', '2026-12-25 06:59:59');
        $this->treffer($anna, 'Wartet noch nicht lange', self::JUNG);

        $this->durchlaufen($anna);

        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 2 Treffer warten auf Bewertung', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('2 Treffer warten seit mehr als 24 Stunden auf ihre Bewertung.', $text);
        self::assertStringContainsString('Grund: Dein API-Key ist ungültig.', $text);
        self::assertStringContainsString('http://localhost:8080/einstellungen#api-key', $text);
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString('2 Treffer warten seit mehr als 24 Stunden auf ihre Bewertung.', $html);
        self::assertStringContainsString('Dein API-Key ist ungültig.', $html);
        self::assertStringContainsString('href="http://localhost:8080/einstellungen#api-key"', $html);
        self::assertStringNotContainsString('Wartet', $text, 'die wartenden Treffer selbst stehen nicht in der Mail');
    }

    public function testEinWartenderTrefferStehtAlsEinzahlImBetreff(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Wartet lange', self::ALT);
        $this->bewerten($this->treffer($anna, 'Neu bewertet', self::JUNG), 80);

        $this->durchlaufen($anna);

        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 1 neuer Treffer, 1 Treffer wartet auf Bewertung', $mail->getSubject());
        self::assertStringContainsString('1 Treffer wartet seit mehr als 24 Stunden auf seine Bewertung.', (string) $mail->getTextBody());
        self::assertStringContainsString('Neu bewertet', (string) $mail->getTextBody());
    }

    public function testDieMailNenntWederDenKeyNochTeileDavon(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);

        $mail = $this->einzigeMail();
        foreach ([(string) $mail->getTextBody(), (string) $mail->getHtmlBody(), (string) $mail->getSubject()] as $teil) {
            self::assertStringNotContainsString('sk-ant', $teil);
            self::assertStringNotContainsString(substr(self::TEST_API_KEY, -8), $teil);
            self::assertStringNotContainsString(substr(self::TEST_API_KEY, 0, 12), $teil);
        }
    }

    public function testGrundKeyNeuEingeben(): void
    {
        $anna = $this->konto('anna@example.org', mitKey: false);
        $this->apiKeyNichtEntschluesselbar($anna, am: self::KEY_AM);
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);

        self::assertStringContainsString('Grund: Dein API-Key muss neu eingegeben werden.', (string) $this->einzigeMail()->getTextBody());
    }

    public function testGrundGuthabenAufgebraucht(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 invalid_request_error – Your credit balance is too low');
        try {
            $this->llm()->anfragen(new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], LlmZweck::Bewerten, $anna));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);

        $text = (string) $this->einzigeMail()->getTextBody();
        self::assertStringContainsString('Grund: Das Guthaben bei Anthropic ist aufgebraucht. Bis es aufgeladen ist, wird es stündlich erneut versucht.', $text);
        self::assertStringNotContainsString('jeden Tag', $text);
        self::assertStringContainsString('http://localhost:8080/einstellungen#api-key', $text);
    }

    /**
     * Die Pause dauert nur eine Stunde (#285); der Grund bleibt, solange der letzte Call über den Key abgelehnt wurde,
     * auch in einem anderen Prozess mit eigenem Cache.
     */
    public function testGrundGuthabenAufgebrauchtAuchNachDerPause(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 invalid_request_error – Your credit balance is too low');
        self::mockTime((new \DateTimeImmutable(self::JETZT))->modify('-5 hours'));
        try {
            $this->llmBauen($this->anbieter)->anfragen(new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], LlmZweck::Bewerten, $anna));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);

        self::assertStringContainsString('Grund: Das Guthaben bei Anthropic ist aufgebraucht.', (string) $this->einzigeMail()->getTextBody());
    }

    public function testGrundTageslimitErreicht(): void
    {
        $anna = $this->konto('anna@example.org');
        $anna->setTageslimit(1);
        $this->em()->flush();
        $this->llm()->anfragen(new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], LlmZweck::Bewerten, $anna));
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);

        $text = (string) $this->einzigeMail()->getTextBody();
        self::assertStringContainsString('Grund: Das Tageslimit für die KI ist erreicht.', $text);
        self::assertStringContainsString('http://localhost:8080/einstellungen#tageslimit', $text);
    }

    public function testGrundKiFreigabeRuht(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->konto('anna@example.org', mitKey: false);
        $this->kiFreigabeAnlegen($anna, $admin, zugestimmtAm: self::KEY_AM);
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);

        $text = (string) $this->einzigeMail()->getTextBody();
        self::assertStringContainsString('Grund: Die KI über den Betreiber ruht, weil sein API-Key fehlt oder ungültig ist.', $text);
        self::assertStringContainsString('http://localhost:8080/einstellungen#ki-freigabe', $text);
    }

    public function testOhneErkennbarenGrundBewertungGeradeNichtMoeglich(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);

        self::assertStringContainsString('Grund: Bewertung gerade nicht möglich.', (string) $this->einzigeMail()->getTextBody());
    }

    /**
     * Kriterien 3 und 5: einmal je Ausfall, auch allein; die wartenden Treffer kommen nach ihrer Bewertung normal in
     * die Mail; erst wenn keiner mehr so lange wartet, kann ein neuer Ausfall wieder einen Hinweis auslösen.
     */
    public function testDerHinweisKommtJeAusfallEinmalUndErstNachDemEndeWieder(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $wartet = $this->treffer($anna, 'Wartet lange', self::ALT);

        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen, 'der Hinweis löst allein eine Mail aus');

        // Am nächsten Tag wartet der Treffer noch: kein zweiter Hinweis, also keine Mail
        self::mockTime(new \DateTimeImmutable('2026-12-27 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen);

        // Danach bewertet: Er kommt normal in die Mail, der Ausfall ist vorbei
        self::mockTime(new \DateTimeImmutable('2026-12-28 07:00:00'));
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);
        $this->bewerten($wartet, 85, '2026-12-27 20:00:00');
        $this->durchlaufen($anna);
        self::assertCount(2, $this->mailserver->angenommen);
        $mail = $this->mailserver->angenommen[1];
        self::assertSame('Jobfinder: 1 neuer Treffer', $mail->getSubject());
        self::assertStringContainsString('[Score 85] Wartet lange', (string) $mail->getTextBody());
        self::assertStringNotContainsString('auf seine Bewertung', (string) $mail->getTextBody());

        // Ein neuer Ausfall löst wieder einen Hinweis aus
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-28 08:00:00'));
        $this->treffer($anna, 'Neuer Ausfall', '2026-12-28 09:00:00');
        self::mockTime(new \DateTimeImmutable('2026-12-29 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(2, $this->mailserver->angenommen, 'der neue Treffer wartet noch keine 24 Stunden');
        self::mockTime(new \DateTimeImmutable('2026-12-30 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(3, $this->mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Treffer wartet auf Bewertung', $this->mailserver->angenommen[2]->getSubject());
    }

    public function testSolangeEinTrefferLangeWartetLoestEinWeitererKeinenNeuenHinweisAus(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Wartet lange', self::ALT);
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen);

        $this->treffer($anna, 'Kommt dazu', '2026-12-26 09:00:00');
        self::mockTime(new \DateTimeImmutable('2026-12-28 07:00:00'));
        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
    }

    public function testScheitertDerVersandKommtDerHinweisInDerNaechstenMail(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Wartet lange', self::ALT);
        $this->mailserver->ablehnen = ['anna@example.org'];
        try {
            $this->durchlaufen($anna);
            self::fail('TagesmailNichtVerschickt erwartet');
        } catch (TagesmailNichtVerschickt) {
        }

        $this->mailserver->ablehnen = [];
        self::mockTime(new \DateTimeImmutable('2026-12-27 07:00:00'));
        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Treffer wartet auf Bewertung', $this->mailserver->angenommen[0]->getSubject());
    }

    public function testKontenOhneKiBekommenDenHinweisNie(): void
    {
        $ohneKey = $this->konto('anna@example.org', mitKey: false);
        $this->treffer($ohneKey, 'Ohne Bewertung', self::ALT);
        $tageslimitNull = $this->konto('bernd@example.org');
        $tageslimitNull->setTageslimit(0);
        $this->em()->flush();
        $this->treffer($tageslimitNull, 'Ohne Bewertung', self::ALT);

        $this->durchlaufen($ohneKey);
        $this->durchlaufen($tageslimitNull);

        self::assertCount(2, $this->mailserver->angenommen);
        foreach ($this->mailserver->angenommen as $mail) {
            self::assertSame('Jobfinder: 1 neuer Treffer', $mail->getSubject());
            self::assertStringNotContainsString('Bewertung.', (string) $mail->getTextBody());
        }
    }

    public function testTrefferVonVorDemKeyOderDerZustimmungLoesenKeinenHinweisAus(): void
    {
        $anna = $this->konto('anna@example.org', mitKey: false);
        $this->apiKeyHinterlegen($anna, am: '2026-12-24 11:00:00');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Vor dem Key', '2026-12-24 10:30:00');

        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $bernd = $this->konto('bernd@example.org', mitKey: false);
        $this->kiFreigabeAnlegen($bernd, $admin, zugestimmtAm: '2026-12-24 11:00:00');
        $this->treffer($bernd, 'Vor der Zustimmung', '2026-12-24 10:30:00');

        $this->durchlaufen($anna);
        $this->durchlaufen($bernd);

        self::assertCount(2, $this->mailserver->angenommen);
        foreach ($this->mailserver->angenommen as $mail) {
            self::assertSame('Jobfinder: 1 neuer Treffer', $mail->getSubject(), 'ohne Score gemeldet, kein Hinweis');
        }
    }

    public function testTrefferVorDemEinschaltenOderSchonGeprueftOderNichtMehrInFrageZaehlenNicht(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Vor dem Einschalten', '2026-12-24 09:00:00');
        $verworfen = $this->treffer($anna, 'Verworfen', self::ALT);
        $verworfen->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::ALT));
        $this->em()->flush();

        $this->durchlaufen($anna);

        self::assertCount(0, $this->mailserver->angenommen);
    }

    /**
     * #268: Ein Treffer, der nur von der Tagesmail ausgenommene Suchprofile besteht, wartet nicht auf seine Bewertung,
     * käme ja nie in die Mail. Er zählt für den Hinweis nicht mit, auch wenn er länger als 24 Stunden unbewertet ist;
     * sind alle Suchprofile ausgenommen, kommt also kein Hinweis. Der Durchlauf vermerkt ihn als geprüft.
     */
    public function testEinTrefferNurAusAusgenommenenSuchprofilenLoestKeinenHinweisAus(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $ausgenommen = $this->treffer($anna, 'Nur ausgenommen', self::ALT);
        $this->nurAusgenommenesSuchprofil($ausgenommen);

        self::assertNull(self::getContainer()->get(Tagesmailauswahl::class)->auswaehlen($anna, new \DateTimeImmutable(self::EINGESCHALTET))->bewertungsausfall);
        $this->durchlaufen($anna);

        self::assertCount(0, $this->mailserver->angenommen, 'kein Hinweis, keine Mail');
        $anna = $this->neuGeladen($anna);
        self::assertNotNull($this->em()->find(Sichtung::class, $ausgenommen->getId())?->getTagesmailGeprueftAm());

        // Gemischt: Nur der Treffer mit Häkchen zählt mit
        $this->treffer($anna, 'Mit Häkchen', '2026-12-25 05:00:00');
        $this->nurAusgenommenesSuchprofil($this->treffer($anna, 'Auch nur ausgenommen', '2026-12-25 05:00:00'));
        self::mockTime(new \DateTimeImmutable('2026-12-27 07:00:00'));
        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Treffer wartet auf Bewertung', $this->mailserver->angenommen[0]->getSubject());
    }

    public function testDieVorschauZeigtDenHinweisUndVermerktNichts(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Wartet lange', self::ALT);

        $inhalt = self::getContainer()->get(Tagesmailauswahl::class)->auswaehlen($anna, new \DateTimeImmutable(self::EINGESCHALTET));

        self::assertNotNull($inhalt->bewertungsausfall);
        self::assertSame(1, $inhalt->bewertungsausfall->anzahl);
        self::assertFalse($inhalt->istLeer());
        self::assertNull($this->neuGeladen($anna)->getBewertungsausfallGemeldetAm());
    }

    private function konto(string $email, bool $mitKey = true): Jobsuchender
    {
        $konto = $this->jobsuchendenAnlegen($email);
        if ($mitKey) {
            $this->apiKeyHinterlegen($konto, am: self::KEY_AM);
        }
        $konto->tagesmailEinschalten(new \DateTimeImmutable(self::EINGESCHALTET));
        $this->em()->flush();

        return $konto;
    }

    private function treffer(Jobsuchender $jobsuchender, string $titel, string $trefferSeit): Sichtung
    {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(6)), $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([$this->standardSuchprofilId($jobsuchender)], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function bewerten(Sichtung $sichtung, int $score, string $am = '2026-12-25 20:00:00'): Sichtung
    {
        $antwort = Bewertungsantwort::pruefen(['score' => $score, 'begruendung' => 'Passt.', 'pro' => ['Symfony'], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable($am)));
        $this->em()->flush();

        return $sichtung;
    }

    private function durchlaufen(Jobsuchender $jobsuchender): void
    {
        self::getContainer()->get(Tagesmailversand::class)->durchlaufen((int) $jobsuchender->getId());
    }

    private function einzigeMail(): Email
    {
        self::assertCount(1, $this->mailserver->angenommen);

        return $this->mailserver->angenommen[0];
    }

    private function neuGeladen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();
        $neu = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($neu);

        return $neu;
    }

    private function llm(): Llm
    {
        return self::getContainer()->get(Llm::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

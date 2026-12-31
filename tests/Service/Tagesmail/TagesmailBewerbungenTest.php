<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmail;
use App\Service\Tagesmail\TagesmailAbbestellung;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Tagesmail\Tagesmailbewerbung;
use App\Service\Tagesmail\TagesmailNichtVerschickt;
use App\Service\Tagesmail\Tagesmailversand;
use App\Service\Termin\TerminAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\MailTransportAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\Webseitenfund;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Automatisch bewerben in der Tagesmail (Konzept § 4.8, § 4.12, #305): oben die verschickten Bewerbungen (Firma, Titel,
 * Link) und die neu wartenden mit Grund, je einmal; das löst auch allein eine Mail aus, und der Betreff nennt nur
 * Zahlen. Der Probelauf ist gekennzeichnet, Freemail ebenso, und ein pausierter Versand steht mit Grund darin.
 *
 * Der 30.12.2026 ist ein Mittwoch; die Tagesmail kommt an allen Tagen um 7 Uhr. Wie in Produktion rechnet PHP in
 * Europe/Berlin.
 */
final class TagesmailBewerbungenTest extends KernelTestCase
{
    use LlmBauen;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-30 07:00:00';
    private const string EINGESCHALTET = '2026-12-28 10:00:00';
    private const string MAILTEXT = "Sehr geehrte Damen und Herren,\n\nich bewerbe mich.\n\nMit freundlichen Grüßen\nErika Musterfrau";

    /** DEFAULT_URI der Testumgebung (.env) */
    private const string BASIS = 'http://localhost:8080';

    private string $zeitzoneVorher;

    private MailTransportAttrappe $mailserver;

    protected function setUp(): void
    {
        $this->zeitzoneVorher = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->set(Llm::class, $this->llmBauen(new LlmAnbieterAttrappe(daten: [])));
        $this->mailserver = new MailTransportAttrappe(self::getContainer()->get(EventDispatcherInterface::class));
        $container = self::getContainer();
        $container->set(Tagesmail::class, new Tagesmail($this->mailserver, 'jobfinder@example.org', $container->get(TagesmailAbbestellung::class), $container->get(UrlGeneratorInterface::class), self::BASIS));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->zeitzoneVorher);
    }

    public function testVerschickteUndNeuWartendeStehenObenJeEinmalUndLoesenAlleinEineMailAus(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $verschickt = $this->verschickt($anna, 'Beispiel AG', 'PHP-Entwickler (m/w/d)', '2026-12-29 10:15:00', 'jobs@beispiel.example');
        $wartet = $this->wartend($anna, 'Muster GmbH', 'Backend-Entwicklerin', '2026-12-29 11:00:00', [Wartegrund::KeineBewerbungsadresse, Wartegrund::GehaltswunschFehlt]);
        // Schon vor dem Einschalten der Tagesmail verschickt bzw. wartend: kommt nicht
        $this->verschickt($anna, 'Alt AG', 'Alte Stelle', '2026-12-27 10:00:00', 'jobs@alt.example');
        $this->wartend($anna, 'Alt GmbH', 'Alte wartende', '2026-12-27 10:00:00', [Wartegrund::PruefungNichtBestanden]);

        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
        $mail = $this->mailserver->angenommen[0];
        self::assertSame('Jobfinder: 1 Bewerbung verschickt, 1 Bewerbung wartet auf dich', $mail->getSubject(), 'nur Zahlen, keine Firmen oder Titel');
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString("Verschickt hat der Jobfinder für dich:\n\nPHP-Entwickler (m/w/d)\nBeispiel AG\nverschickt am 29.12.2026, 10:15 Uhr\nZur Detailansicht: ".self::BASIS.'/treffer/'.$verschickt->getSichtung()->getId()."\n", $text);
        self::assertStringContainsString("Wartet auf dich:\n\nBackend-Entwicklerin\nMuster GmbH\nGrund: Keine Bewerbungsadresse; trägst du beim Treffer eine ein, geht die Bewerbung an sie\nGrund: Die Anzeige fragt nach deinem Gehaltswunsch, in den Einstellungen fehlt er oder lässt sich nicht lesen\nZur Detailansicht: ".self::BASIS.'/treffer/'.$wartet->getSichtung()->getId()."\n", $text);
        self::assertStringContainsString('Alles zum automatischen Bewerben: '.self::BASIS.'/bewerbungen#automatisch-bewerben', $text);
        self::assertSame(1, substr_count($text, 'Beispiel AG'));
        self::assertSame(1, substr_count($text, 'Muster GmbH'));
        self::assertStringNotContainsString('Alt', $text, 'nur was seit dem Einschalten geschah');
        self::assertStringNotContainsString('Probelauf', $text);
        self::assertStringNotContainsString('neue Treffer', $text, 'keine Treffer');
        $html = (string) $mail->getHtmlBody();
        self::assertSame(1, substr_count($html, '>PHP-Entwickler (m/w/d)</a>'));
        self::assertStringContainsString('href="'.self::BASIS.'/treffer/'.$verschickt->getSichtung()->getId().'"', $html);
        self::assertStringContainsString('Grund: Keine Bewerbungsadresse', $html);

        // Am nächsten Tag ist nichts Neues geschehen: keine Mail
        self::mockTime(new \DateTimeImmutable('2026-12-31 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen, 'je einmal');

        // Danach neu verschickt: nur diese steht in der nächsten Mail
        $neu = $this->verschickt($anna, 'Neu KG', 'Neue Stelle', '2026-12-31 12:00:00', 'bewerbung@neu.example');
        self::mockTime(new \DateTimeImmutable('2027-01-01 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(2, $this->mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Bewerbung verschickt', $this->mailserver->angenommen[1]->getSubject());
        $text = (string) $this->mailserver->angenommen[1]->getTextBody();
        self::assertStringContainsString('Neu KG', $text);
        self::assertStringNotContainsString('Beispiel AG', $text);
        self::assertStringNotContainsString('Muster GmbH', $text);
        self::assertStringContainsString('/treffer/'.$neu->getSichtung()->getId(), $text);
    }

    public function testProbelaufUndFreemailSindGekennzeichnet(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf);
        $this->verschickt($anna, 'Probe GmbH', 'PHP-Entwickler', '2026-12-29 10:00:00', 'chefin.probe@web.de', probelauf: true, freemail: true);
        $this->verschickt($anna, 'Zweite GmbH', 'Symfony-Entwickler', '2026-12-29 11:00:00', 'jobs@zweite.example', probelauf: true);

        $this->durchlaufen($anna);

        $mail = $this->mailserver->angenommen[0] ?? self::fail('keine Mail');
        self::assertSame('Jobfinder: 2 Bewerbungen im Probelauf verschickt', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('Im Probelauf gehen Bewerbungen nur an deine eigene Adresse, an keine Firma.', $text);
        self::assertStringContainsString("PHP-Entwickler\nProbe GmbH\nim Probelauf an dich verschickt am 29.12.2026, 10:00 Uhr (an eine Freemail-Adresse)\n", $text);
        self::assertStringContainsString("Symfony-Entwickler\nZweite GmbH\nim Probelauf an dich verschickt am 29.12.2026, 11:00 Uhr\n", $text);
        self::assertStringNotContainsString('chefin.probe@web.de', $text, 'keine Adressen in der Tagesmail');
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString('Probelauf', $html);
        self::assertSame(1, substr_count($html, 'Freemail'));
    }

    /**
     * #327: Bei verschickten Bewerbungen nennt die Tagesmail den Fundort der Adresse, etwa die Webseite der Firma, ohne
     * die Adresse selbst.
     */
    public function testVerschickteNennenDenFundortDerAdresse(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $bewerbung = $this->verschickt($anna, 'Muster GmbH', 'PHP-Entwickler', '2026-12-29 10:00:00', 'bewerbung@muster-gmbh.example');
        $anzeige = $bewerbung->getSichtung()->getStelle()->getAnzeigen()[0] ?? self::fail('keine Anzeige');
        self::getContainer()->get(Webseitenablage::class)->speichern($anzeige, Webseitenfund::gewaehlt('bewerbung@muster-gmbh.example'));
        $this->verschickt($anna, 'Zweite GmbH', 'Symfony-Entwickler', '2026-12-29 11:00:00', 'jobs@zweite.example');
        // Hinweis der Prüfung von PR #338: Gilt heute eine andere Adresse als die, an die die Mail ging, kein Fundort
        $andere = $this->verschickt($anna, 'Dritte GmbH', 'Go-Entwickler', '2026-12-29 12:00:00', 'alt@dritte.example');
        $andereAnzeige = $andere->getSichtung()->getStelle()->getAnzeigen()[0] ?? self::fail('keine Anzeige');
        self::getContainer()->get(Webseitenablage::class)->speichern($andereAnzeige, Webseitenfund::gewaehlt('bewerbung@muster-gmbh.example'));
        $this->em()->flush();

        $this->durchlaufen($anna);

        $text = (string) ($this->mailserver->angenommen[0] ?? self::fail('keine Mail'))->getTextBody();
        self::assertStringContainsString("PHP-Entwickler\nMuster GmbH\nverschickt am 29.12.2026, 10:00 Uhr, Adresse auf der Webseite der Firma\n", $text);
        self::assertStringContainsString("Symfony-Entwickler\nZweite GmbH\nverschickt am 29.12.2026, 11:00 Uhr\n", $text, 'ohne Adresse am Treffer kein Fundort');
        self::assertStringContainsString("Go-Entwickler\nDritte GmbH\nverschickt am 29.12.2026, 12:00 Uhr\n", $text, 'Fundort nur für die Adresse, an die die Mail ging');
        self::assertStringNotContainsString('bewerbung@muster-gmbh.example', $text);
        self::assertStringContainsString('Adresse auf der Webseite der Firma', (string) $this->mailserver->angenommen[0]->getHtmlBody());
    }

    public function testEinPausierterVersandStehtMitGrundDarinUndLoestEinmalAlleinEineMailAus(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $this->postfach($anna)->anmeldungAbgelehnt(new \DateTimeImmutable('2026-12-29 15:00:00'));
        $this->em()->flush();

        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
        $mail = $this->mailserver->angenommen[0];
        self::assertSame('Jobfinder: Versand der Bewerbungen pausiert', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('Versand der Bewerbungen pausiert: Dein Postfach hat die Anmeldung abgelehnt; der Versand pausiert, bis du den Zugang in den Einstellungen mit einer neuen Testmail erneuerst.', $text);
        self::assertStringContainsString(self::BASIS.'/einstellungen#postfach', $text);

        // Die Pause dauert an: allein keine weitere Mail, mit anderem Inhalt steht sie wieder darin
        self::mockTime(new \DateTimeImmutable('2026-12-31 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen);
        $this->wartend($anna, 'Muster GmbH', 'Backend-Entwicklerin', '2026-12-31 09:00:00', [Wartegrund::PruefungNichtBestanden]);
        self::mockTime(new \DateTimeImmutable('2027-01-01 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(2, $this->mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Bewerbung wartet auf dich, Versand der Bewerbungen pausiert', $this->mailserver->angenommen[1]->getSubject());
        self::assertStringContainsString('Versand der Bewerbungen pausiert', (string) $this->mailserver->angenommen[1]->getTextBody());
    }

    public function testOhnePostfachPausiertDerVersandEbensoUndBeiAusStehtNichtsDarin(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf, mitPostfach: false);
        $this->wartend($anna, 'Muster GmbH', 'Backend-Entwicklerin', '2026-12-29 09:00:00', [Wartegrund::PruefungNichtBestanden]);

        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable('2026-12-29 07:00:00'));
        self::assertSame('Für den Versand fehlt dein eigenes Postfach; hinterlege es in den Einstellungen.', $inhalt->bewerbungen?->pausiert);

        $anna->versandSchalten(Versandmodus::Aus, new \DateTimeImmutable('2026-12-29 20:00:00'));
        $this->em()->flush();
        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable('2026-12-29 07:00:00'));
        self::assertNull($inhalt->bewerbungen?->pausiert, 'bei „Aus“ pausiert nichts');
        self::assertNotNull($inhalt->bewerbungen);
        self::assertCount(1, $inhalt->bewerbungen->wartend, 'wartende stehen trotzdem darin');
    }

    public function testNurBeiFreigegebenenKontenUndNurEigeneBewerbungen(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $bernd = $this->konto('bernd@example.org', Versandmodus::Echt);
        $this->verschickt($bernd, 'Bernd AG', 'Bernds Stelle', '2026-12-29 10:00:00', 'jobs@bernd.example');
        $carla = $this->konto('carla@example.org', Versandmodus::Aus, freigegeben: false);

        self::assertNull($this->auswahl()->auswaehlen($carla, new \DateTimeImmutable('2026-12-29 07:00:00'))->bewerbungen);
        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable('2026-12-29 07:00:00'));
        self::assertSame([], $inhalt->bewerbungen?->verschickt);
        self::assertTrue($inhalt->istLeer());
    }

    public function testWartendeTrefferBeiVerworfenKommenNichtUndGescheiterteMitHinweis(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $verworfen = $this->wartend($anna, 'Weg GmbH', 'Verworfene Stelle', '2026-12-29 09:00:00', [Wartegrund::PruefungNichtBestanden]);
        $verworfen->getSichtung()->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable('2026-12-29 09:30:00'));
        $gescheitert = $this->bewerbungAnlegen($anna, 'Kaputt GmbH', 'Gescheiterte Stelle');
        $gescheitert->scheitern('Die KI war nicht erreichbar.', new \DateTimeImmutable('2026-12-29 12:00:00'));
        $this->em()->flush();

        $this->durchlaufen($anna);

        $text = (string) ($this->mailserver->angenommen[0] ?? self::fail('keine Mail'))->getTextBody();
        self::assertStringNotContainsString('Weg GmbH', $text);
        self::assertStringContainsString("Gescheiterte Stelle\nKaputt GmbH\nGrund: Vorbereitung nicht fertig geworden; beim Treffer erneut anstoßen\n", $text);
    }

    public function testVersandfertigeOhneBewerbungsadresseStehtEinmalInDerNaechstenMailAuchBeiAusgeschaltetemVersand(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Aus);
        // Ohne Adresse im Anzeigentext: wie auf der Seite „Bewerbungen“ wartend mit „Keine Bewerbungsadresse“
        $ohne = $this->versandfertig($anna, 'Ohne GmbH', 'Ohne Adresse', '2026-12-29 23:10:00');
        $mit = $this->versandfertig($anna, 'Mit AG', 'Mit Adresse', '2026-12-29 09:00:00');
        self::mockTime(new \DateTimeImmutable('2026-12-29 09:05:00'));
        self::getContainer()->get(Bewerbungsadressen::class)->aendern($mit->getSichtung(), 'jobs@mit.example');
        self::mockTime(new \DateTimeImmutable(self::JETZT));

        $this->durchlaufen($anna);

        $mail = $this->mailserver->angenommen[0] ?? self::fail('keine Mail');
        self::assertSame('Jobfinder: 1 Bewerbung wartet auf dich', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString("Ohne Adresse\nOhne GmbH\nGrund: Keine Bewerbungsadresse; trägst du beim Treffer eine ein, geht die Bewerbung an sie\nZur Detailansicht: ".self::BASIS.'/treffer/'.$ohne->getSichtung()->getId()."\n", $text);
        self::assertStringNotContainsString('Mit AG', $text, 'eine versandfertige mit Bewerbungsadresse wartet nicht');

        // Lässt der Versand sie später mit demselben Grund warten, steht sie nicht noch einmal darin
        $ohne->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-30 08:00:00'));
        $this->em()->flush();
        self::mockTime(new \DateTimeImmutable('2026-12-31 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen, 'je einmal');
    }

    public function testEntferntDerJobsuchendeDieBewerbungsadresseStehtSieInDerNaechstenMail(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $bereit = $this->versandfertig($anna, 'Bereit AG', 'Versandfertig', '2026-12-27 09:00:00');
        $probelauf = $this->verschickt($anna, 'Probe GmbH', 'Aus dem Probelauf', '2026-12-27 10:00:00', 'jobs@probe.example', probelauf: true);
        self::mockTime(new \DateTimeImmutable('2026-12-27 09:05:00'));
        $adressen = self::getContainer()->get(Bewerbungsadressen::class);
        $adressen->aendern($bereit->getSichtung(), 'jobs@bereit.example');
        $adressen->aendern($probelauf->getSichtung(), 'jobs@probe.example');

        self::mockTime(new \DateTimeImmutable('2026-12-29 15:00:00'));
        $adressen->entfernen($bereit->getSichtung());
        $adressen->entfernen($probelauf->getSichtung());
        // Der Versand lässt die versandfertige noch vor der Tagesmail warten; sie steht trotzdem darin
        $bereit->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-29 15:15:00'));
        $this->em()->flush();
        self::mockTime(new \DateTimeImmutable(self::JETZT));

        $this->durchlaufen($anna);

        $mail = $this->mailserver->angenommen[0] ?? self::fail('keine Mail');
        self::assertSame('Jobfinder: 2 Bewerbungen warten auf dich', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString("Versandfertig\nBereit AG\nGrund: Keine Bewerbungsadresse", $text);
        self::assertStringContainsString("Aus dem Probelauf\nProbe GmbH\nGrund: Keine Bewerbungsadresse", $text);
    }

    public function testVerschwindetDieAdresseNachDemProbelaufOhneZeitpunktStehtSieDarinSobaldDerVersandSieWartenLaesst(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        // Im Probelauf an eine erkannte Adresse verschickt, die es heute nicht mehr gibt (Anzeigentext geändert)
        $probelauf = $this->verschickt($anna, 'Probe GmbH', 'Aus dem Probelauf', '2026-12-27 10:00:00', 'jobs@probe.example', probelauf: true);
        $probelauf->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-29 08:00:00'));
        $this->em()->flush();

        $this->durchlaufen($anna);

        $text = (string) ($this->mailserver->angenommen[0] ?? self::fail('keine Mail'))->getTextBody();
        self::assertStringContainsString("Aus dem Probelauf\nProbe GmbH\nGrund: Keine Bewerbungsadresse", $text);
    }

    public function testScheitertDerVersandStehenSieInDerNaechstenMail(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $this->verschickt($anna, 'Beispiel AG', 'PHP-Entwickler', '2026-12-29 10:15:00', 'jobs@beispiel.example');
        $this->mailserver->ablehnen = ['anna@example.org'];

        try {
            $this->durchlaufen($anna);
            self::fail('Der Versand hätte scheitern müssen');
        } catch (TagesmailNichtVerschickt) {
        }

        $this->mailserver->ablehnen = [];
        self::mockTime(new \DateTimeImmutable('2026-12-31 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen);
        self::assertStringContainsString('Beispiel AG', (string) $this->mailserver->angenommen[0]->getTextBody());
    }

    public function testDieBewerbungenStehenUeberTerminenUndTrefferUndImBetreffVorne(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $verschickt = $this->verschickt($anna, 'Beispiel AG', 'PHP-Entwickler', '2026-12-29 10:15:00', 'jobs@beispiel.example');
        $angaben = TerminAngaben::neu(TerminArt::Gespraech);
        $angaben->datum = new \DateTimeImmutable('2026-12-31');
        $this->em()->persist(new Termin($verschickt->getSichtung(), $angaben, new \DateTimeImmutable('2026-12-29 12:00:00')));
        $this->em()->flush();

        $this->durchlaufen($anna);

        $mail = $this->mailserver->angenommen[0] ?? self::fail('keine Mail');
        self::assertSame('Jobfinder: 1 Bewerbung verschickt, 1 Termin', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertLessThan(strpos($text, 'Termin bis zur nächsten Tagesmail'), strpos($text, 'Verschickt hat der Jobfinder'));
        $html = (string) $mail->getHtmlBody();
        self::assertLessThan(strpos($html, 'Termin bis zur nächsten Tagesmail'), strpos($html, 'Verschickt hat der Jobfinder'));
    }

    public function testProbemailUndVorschauZeigenDieBewerbungenDerLetzten24Stunden(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Echt);
        $this->verschickt($anna, 'Beispiel AG', 'PHP-Entwickler', '2026-12-29 10:15:00', 'jobs@beispiel.example');
        $this->verschickt($anna, 'Zu Alt AG', 'Vorgestern', '2026-12-28 12:00:00', 'jobs@alt.example');

        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable('2026-12-29 07:00:00'));

        self::assertNotNull($inhalt->bewerbungen);
        self::assertSame(['Beispiel AG'], array_map(static fn (Tagesmailbewerbung $b): string => $b->firma, $inhalt->bewerbungen->verschickt));
    }

    private function konto(string $email, Versandmodus $versand, bool $freigegeben = true, bool $mitPostfach = true): Jobsuchender
    {
        $konto = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($konto, am: '2026-12-01 00:00:00');
        $konto->tagesmailEinschalten(new \DateTimeImmutable(self::EINGESCHALTET));
        if ($freigegeben) {
            $konto->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-20 09:00:00'));
            $konto->versandSchalten($versand, new \DateTimeImmutable('2026-12-20 10:00:00'));
            if ($mitPostfach) {
                $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
                $this->em()->persist(new Postfach($konto, $email, $verschluesselung->verschluesseln('geheim'), 'smtp.example.org', 465, new \DateTimeImmutable('2026-12-20 10:00:00')));
            }
        }
        $this->em()->flush();

        return $konto;
    }

    private function postfach(Jobsuchender $jobsuchender): Postfach
    {
        return $this->em()->getRepository(Postfach::class)->findOneBy(['jobsuchender' => $jobsuchender]) ?? self::fail('kein Postfach');
    }

    private function bewerbungAnlegen(Jobsuchender $jobsuchender, string $firma, string $titel): AutomatischeBewerbung
    {
        $seit = new \DateTimeImmutable('2026-12-20 08:00:00');
        $stelle = new Stelle($firma, $titel, $seit);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(6)), $seit);
        $sichtung = new Sichtung($jobsuchender, $stelle, $seit);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([$this->standardSuchprofilId($jobsuchender)], []), $seit);
        // Nicht ab Einschalten Treffer, damit nur die Bewerbung in der Mail steht
        $sichtung->standWechseln(Bewerbungsstand::Interessant, $seit);
        $bewerbung = new AutomatischeBewerbung($sichtung, $seit);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->persist($bewerbung);
        $this->em()->flush();

        return $bewerbung;
    }

    /**
     * @param list<Wartegrund> $gruende
     */
    private function wartend(Jobsuchender $jobsuchender, string $firma, string $titel, string $am, array $gruende): AutomatischeBewerbung
    {
        $bewerbung = $this->bewerbungAnlegen($jobsuchender, $firma, $titel);
        $bewerbung->abschliessen($gruende, null, new \DateTimeImmutable($am));
        $this->em()->flush();

        return $bewerbung;
    }

    private function versandfertig(Jobsuchender $jobsuchender, string $firma, string $titel, string $am): AutomatischeBewerbung
    {
        return $this->wartend($jobsuchender, $firma, $titel, $am, []);
    }

    private function verschickt(Jobsuchender $jobsuchender, string $firma, string $titel, string $am, string $empfaenger, bool $probelauf = false, bool $freemail = false): AutomatischeBewerbung
    {
        $zeit = new \DateTimeImmutable($am);
        $bewerbung = $this->bewerbungAnlegen($jobsuchender, $firma, $titel);
        $bewerbung->abschliessen([], null, $zeit);
        $this->em()->flush();
        self::assertTrue(self::getContainer()->get(AutomatischeBewerbungRepository::class)->versandVermerken($bewerbung, AutomatischeBewerbungZustand::Bereit, $probelauf, $zeit));
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $bewerbung->verschickt($probelauf, $verschluesselung->verschluesseln($empfaenger), $freemail, $verschluesselung->verschluesseln(self::MAILTEXT), [], $zeit);
        if (!$probelauf) {
            $bewerbung->getSichtung()->standWechseln(Bewerbungsstand::Beworben, $zeit);
        }
        $this->em()->flush();

        return $bewerbung;
    }

    private function durchlaufen(Jobsuchender $jobsuchender): void
    {
        self::getContainer()->get(Tagesmailversand::class)->durchlaufen((int) $jobsuchender->getId());
        $this->em()->refresh($jobsuchender);
    }

    private function auswahl(): Tagesmailauswahl
    {
        return self::getContainer()->get(Tagesmailauswahl::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

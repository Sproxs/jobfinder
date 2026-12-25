<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmail;
use App\Service\Tagesmail\TagesmailAbbestellung;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Tagesmail\Tagesmailfunkstille;
use App\Service\Tagesmail\TagesmailNichtVerschickt;
use App\Service\Tagesmail\Tagesmailversand;
use App\Service\Termin\TerminAngaben;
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
 * Funkstille in der Tagesmail (Konzept § 4.8, § 4.11, #264): einmal, wenn sie beginnt, auch ohne neue Treffer; nach
 * „Nachfassen“, Termin oder Standwechsel und erneuter Funkstille wieder. Was beim Einschalten oder während einer Pause
 * begann, steht in der ersten Mail danach, wenn es noch besteht. Vermerkt wird erst nach angenommenem Versand.
 *
 * Der 25.12.2026 ist ein Freitag; X ist der Standard von 14 Tagen. Wie in Produktion rechnet PHP in Europe/Berlin.
 */
final class TagesmailFunkstilleTest extends KernelTestCase
{
    use LlmBauen;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-25 07:00:00';
    private const string EINGESCHALTET = '2026-12-24 10:00:00';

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
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $this->mailserver = new MailTransportAttrappe(self::getContainer()->get(EventDispatcherInterface::class));
        $container = self::getContainer();
        $container->set(Tagesmail::class, new Tagesmail($this->mailserver, 'jobfinder@example.org', $container->get(TagesmailAbbestellung::class), $container->get(UrlGeneratorInterface::class), self::BASIS));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->zeitzoneVorher);
    }

    public function testNurBewerbungenImStandBeworbenMitFunkstilleMitTitelFirmaBeworbenAmUndLink(): void
    {
        $anna = $this->konto('anna@example.org');
        $lange = $this->bewerbung($anna, 'Lange still', '2026-11-20 09:00:00', firma: 'Beispiel AG');
        $still = $this->bewerbung($anna, 'Still', '2026-12-01 09:00:00');
        $this->bewerbung($anna, 'Gerade beworben', '2026-12-20 09:00:00');
        $this->bewerbung($anna, 'Gespräch', '2026-11-20 09:00:00', Bewerbungsstand::Gespraech);
        $mitTermin = $this->bewerbung($anna, 'Termin morgen', '2026-11-20 09:00:00');
        $this->termin($mitTermin, '2026-12-26');
        $this->bewerbung($this->konto('bernd@example.org'), 'Bernds Bewerbung', '2026-11-20 09:00:00');

        $funkstille = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable('2026-12-24 07:00:00'))->funkstille;

        self::assertSame(['Lange still', 'Still'], array_map(static fn (Tagesmailfunkstille $f): string => $f->titel, $funkstille), 'längste Funkstille zuerst');
        self::assertSame((int) $lange->getId(), $funkstille[0]->sichtungId);
        self::assertSame('Beispiel AG', $funkstille[0]->firma);
        self::assertSame('20.11.2026', $funkstille[0]->beworbenAm);
        self::assertSame(self::BASIS.'/treffer/'.$lange->getId(), $funkstille[0]->link);
        self::assertSame('01.12.2026', $funkstille[1]->beworbenAm);
        self::assertNull($this->gemeldetAm($still), 'die Auswahl ändert nichts');
    }

    public function testFunkstilleAlleinLoestEineMailAusUndStehtGenauEinmalDarinNurMitLink(): void
    {
        $anna = $this->konto('anna@example.org');
        // Besteht seit dem 15.12., also schon beim Einschalten am 24.12.
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler (m/w/d)', '2026-12-01 09:00:00', firma: 'Beispiel AG');

        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
        $mail = $this->mailserver->angenommen[0];
        self::assertSame('Jobfinder: 1 Bewerbung mit Funkstille', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString("Funkstille bei einer Bewerbung: seit mindestens 14 Tagen kein Standwechsel und kein Termin. In der Detailansicht kannst du nachfassen.\n\n\nPHP-Entwickler (m/w/d)\nBeispiel AG\nbeworben am 01.12.2026\nZur Detailansicht: ".self::BASIS.'/treffer/'.$bewerbung->getId()."\n", $text);
        self::assertSame(1, substr_count($text, 'PHP-Entwickler (m/w/d)'), 'genau einmal');
        self::assertStringNotContainsString('neue', $text, 'keine Treffer');
        $html = (string) $mail->getHtmlBody();
        self::assertSame(1, substr_count($html, '>PHP-Entwickler (m/w/d)</a>'));
        self::assertStringContainsString('beworben am 01.12.2026', $html);
        self::assertStringContainsString('href="'.self::BASIS.'/treffer/'.$bewerbung->getId().'"', $html);
        $this->ohneKnopfNachfassen($mail);
        self::assertSame(self::JETZT, $this->gemeldetAm($bewerbung));

        // An den folgenden Tagen dauert sie an: kein neuer Hinweis, nichts zu melden
        foreach (['2026-12-26 07:00:00', '2027-01-15 07:00:00'] as $tag) {
            self::mockTime(new \DateTimeImmutable($tag));
            $this->durchlaufen($anna);
        }
        self::assertCount(1, $this->mailserver->angenommen);
        self::assertSame(self::JETZT, $this->gemeldetAm($bewerbung));
    }

    public function testNachNachfassenUndErneuterFunkstilleKommtEinNeuerHinweis(): void
    {
        $anna = $this->konto('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler', '2026-12-01 09:00:00');
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen);

        // „Nachfassen“ am Samstag, 26.12.: Die Mail nennt den Termin von heute, aber keine Funkstille
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $this->termin($bewerbung, '2026-12-26', TerminArt::Nachfassen);
        $this->durchlaufen($anna);
        self::assertCount(2, $this->mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Termin', $this->mailserver->angenommen[1]->getSubject());
        self::assertStringNotContainsString('Funkstille', (string) $this->mailserver->angenommen[1]->getTextBody());

        // Neue Funkstille ab dem 9.1. (26.12. + 14 Tage), vorher nichts
        self::mockTime(new \DateTimeImmutable('2027-01-08 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(2, $this->mailserver->angenommen);

        self::mockTime(new \DateTimeImmutable('2027-01-09 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(3, $this->mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Bewerbung mit Funkstille', $this->mailserver->angenommen[2]->getSubject());
        self::assertSame('2027-01-09 07:00:00', $this->gemeldetAm($bewerbung));
    }

    public function testNachEinemTerminOderStandwechselUndErneuterFunkstilleKommtEinNeuerHinweis(): void
    {
        $anna = $this->konto('anna@example.org');
        $mitGespraech = $this->bewerbung($anna, 'Mit Gespräch', '2026-12-01 09:00:00');
        $mitStandwechsel = $this->bewerbung($anna, 'Mit Standwechsel', '2026-12-01 09:00:00');
        $this->durchlaufen($anna);
        self::assertSame('Jobfinder: 2 Bewerbungen mit Funkstille', $this->mailserver->angenommen[0]->getSubject());

        // Ein Gespräch am 4.1. beendet die Funkstille bis dahin; danach läuft die Frist ab dem Gesprächstag (bis 18.1.)
        $this->termin($mitGespraech, '2027-01-04', TerminArt::Gespraech);
        // Wechsel auf „Gespräch“ am 28.12. und zurück auf „Beworben“ am 29.12.: Frist bis zum 12.1.
        $mitStandwechsel->standWechseln(Bewerbungsstand::Gespraech, new \DateTimeImmutable('2026-12-28 10:00:00'));
        $mitStandwechsel->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-12-29 10:00:00'));
        $this->em()->flush();

        self::mockTime(new \DateTimeImmutable('2027-01-12 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(2, $this->mailserver->angenommen);
        self::assertSame(['Mit Standwechsel'], $this->funkstilleInDerMail($this->mailserver->angenommen[1]));
        self::assertStringContainsString('beworben am 29.12.2026', (string) $this->mailserver->angenommen[1]->getTextBody());

        self::mockTime(new \DateTimeImmutable('2027-01-18 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(3, $this->mailserver->angenommen);
        self::assertSame(['Mit Gespräch'], $this->funkstilleInDerMail($this->mailserver->angenommen[2]));
    }

    /**
     * Gemeldet am 25.12. (beworben am 1.12., Funkstille seit dem 15.12.). Am 28.12. trägt der Jobsuchende einen Termin vom
     * 15.12. nach: Der Beginn rückt rechnerisch auf den 29.12., hinter die Meldung. Die Funkstille hat für ihn aber nie
     * geendet, sie kommt nicht noch einmal.
     */
    public function testEinNachgetragenerTerminVorDerMeldungLoestKeinenNeuenHinweisAus(): void
    {
        $anna = $this->konto('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler', '2026-12-01 09:00:00');
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen);

        self::mockTime(new \DateTimeImmutable('2026-12-28 10:00:00'));
        $this->termin($bewerbung, '2026-12-15', TerminArt::Nachfassen);

        self::mockTime(new \DateTimeImmutable('2026-12-29 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen);
        self::assertSame(self::JETZT, $this->gemeldetAm($bewerbung));
    }

    /**
     * Pause vom 26.12. bis 31.12.: Was während der Pause begann und noch besteht, steht in der ersten Mail danach; was
     * in der Pause begann und wieder endete, nicht. Eine vor der Pause gemeldete Funkstille, die andauert, kommt nicht
     * noch einmal.
     */
    public function testWasWaehrendEinerPauseBegannStehtInDerErstenMailDanachWennEsNochBesteht(): void
    {
        $anna = $this->konto('anna@example.org');
        $vorDerPause = $this->bewerbung($anna, 'Vor der Pause gemeldet', '2026-12-01 09:00:00');
        $this->durchlaufen($anna);
        self::assertSame(['Vor der Pause gemeldet'], $this->funkstilleInDerMail($this->mailserver->angenommen[0]));

        // Beide beginnen am 28.12. (14.12. + 14 Tage)
        $besteht = $this->bewerbung($anna, 'In der Pause begonnen', '2026-12-14 09:00:00');
        $beendet = $this->bewerbung($anna, 'In der Pause begonnen und beendet', '2026-12-14 09:00:00');
        $anna->tagesmailAusschalten();
        $this->em()->flush();

        self::mockTime(new \DateTimeImmutable('2026-12-29 07:00:00'));
        $this->durchlaufen($anna);
        self::assertCount(1, $this->mailserver->angenommen, 'ausgeschaltet');
        $this->termin($beendet, '2026-12-30', TerminArt::Nachfassen);

        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-12-31 10:00:00'));
        $this->em()->flush();
        self::mockTime(new \DateTimeImmutable('2027-01-01 07:00:00'));
        $this->durchlaufen($anna);

        self::assertCount(2, $this->mailserver->angenommen);
        self::assertSame(['In der Pause begonnen'], $this->funkstilleInDerMail($this->mailserver->angenommen[1]));
        self::assertSame('2027-01-01 07:00:00', $this->gemeldetAm($besteht));
        self::assertNull($this->gemeldetAm($beendet));
        self::assertSame(self::JETZT, $this->gemeldetAm($vorDerPause));
    }

    public function testScheitertDerVersandKommtDerHinweisInDerNaechstenMail(): void
    {
        $anna = $this->konto('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler', '2026-12-01 09:00:00');
        $this->mailserver->ablehnen = ['anna@example.org'];

        try {
            $this->durchlaufen($anna);
            self::fail('Der Versand hätte scheitern müssen.');
        } catch (TagesmailNichtVerschickt) {
        }
        self::assertNull($this->gemeldetAm($bewerbung));

        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $this->mailserver->ablehnen = [];
        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
        self::assertSame(['PHP-Entwickler'], $this->funkstilleInDerMail($this->mailserver->angenommen[0]));
        self::assertSame('2026-12-26 07:00:00', $this->gemeldetAm($bewerbung));
    }

    public function testMitTerminenUndTrefferStehtDieFunkstilleDazwischenUndImBetreff(): void
    {
        // Ohne KI, damit der neue Treffer ohne Bewertung in die Mail kommt
        $anna = $this->konto('anna@example.org', mitKey: false);
        $this->bewerbung($anna, 'Still', '2026-12-01 09:00:00');
        $mitTermin = $this->bewerbung($anna, 'Mit Gespräch', '2026-12-20 09:00:00');
        $this->termin($mitTermin, '2026-12-25', TerminArt::Gespraech);
        $treffer = $this->bewerbung($anna, 'Neuer Treffer', '2026-12-24 12:00:00', Bewerbungsstand::Neu);

        $this->durchlaufen($anna);

        self::assertCount(1, $this->mailserver->angenommen);
        $mail = $this->mailserver->angenommen[0];
        self::assertSame('Jobfinder: 1 Termin, 1 Bewerbung mit Funkstille, 1 neuer Treffer', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        $termin = strpos($text, 'heute · Gespräch');
        $funkstille = strpos($text, 'Funkstille bei einer Bewerbung');
        $neu = strpos($text, 'Außerdem gibt es im Jobfinder einen neuen Treffer');
        self::assertNotFalse($termin);
        self::assertNotFalse($funkstille);
        self::assertNotFalse($neu);
        self::assertTrue($termin < $funkstille && $funkstille < $neu, 'Termine, dann Funkstille, dann Treffer');
        self::assertStringContainsString(self::BASIS.'/treffer/'.$treffer->getId(), $text);
    }

    /**
     * In der Mail steht kein Knopf „Nachfassen“ und kein Link, der etwas ändert: nur Links zur Detailansicht.
     */
    private function ohneKnopfNachfassen(Email $mail): void
    {
        $html = (string) $mail->getHtmlBody();
        self::assertStringNotContainsStringIgnoringCase('<form', $html);
        self::assertStringNotContainsStringIgnoringCase('<button', $html);
        self::assertStringNotContainsString('/nachfassen', $html);
        self::assertStringNotContainsString('/nachfassen', (string) $mail->getTextBody());
        self::assertStringNotContainsString('Nachfassen<', $html);
    }

    /**
     * Titel der Bewerbungen im Abschnitt Funkstille der Textfassung.
     *
     * @return list<string>
     */
    private function funkstilleInDerMail(Email $mail): array
    {
        preg_match_all('/^(.+)\R.+\Rbeworben am /mu', (string) $mail->getTextBody(), $treffer);

        return $treffer[1];
    }

    private function konto(string $email, bool $mitKey = true): Jobsuchender
    {
        $konto = $this->jobsuchendenAnlegen($email);
        if ($mitKey) {
            $this->apiKeyHinterlegen($konto, am: '2026-12-01 00:00:00');
        }
        $konto->tagesmailEinschalten(new \DateTimeImmutable(self::EINGESCHALTET));
        $this->em()->flush();

        return $konto;
    }

    /**
     * Ein Treffer seit dem 1.11.2026 (bzw. $beworbenAm für Neu), der am $beworbenAm auf „Beworben“ (und danach ggf.
     * am selben Tag auf $stand) wechselt.
     */
    private function bewerbung(Jobsuchender $jobsuchender, string $titel, string $beworbenAm, Bewerbungsstand $stand = Bewerbungsstand::Beworben, string $firma = 'Muster GmbH'): Sichtung
    {
        $am = new \DateTimeImmutable($beworbenAm);
        $seit = Bewerbungsstand::Neu === $stand ? $am : new \DateTimeImmutable('2026-11-01 08:00:00');
        $stelle = new Stelle($firma, $titel, $seit);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(6)), $seit);
        $sichtung = new Sichtung($jobsuchender, $stelle, $seit);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([$this->standardSuchprofilId($jobsuchender)], []), $seit);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln(Bewerbungsstand::Beworben, $am);
        }
        if (Bewerbungsstand::Neu !== $stand && Bewerbungsstand::Beworben !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function termin(Sichtung $sichtung, string $datum, TerminArt $art = TerminArt::Gespraech): void
    {
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable($datum);
        $this->em()->persist(new Termin($sichtung, $angaben, new \DateTimeImmutable('2026-12-20 10:00:00')));
        $this->em()->flush();
    }

    private function gemeldetAm(Sichtung $sichtung): ?string
    {
        $wert = $this->em()->getConnection()->fetchOne('SELECT funkstille_gemeldet_am FROM sichtung WHERE id = ?', [$sichtung->getId()]);
        \assert(null === $wert || \is_string($wert));

        return $wert;
    }

    private function durchlaufen(Jobsuchender $jobsuchender): void
    {
        self::getContainer()->get(Tagesmailversand::class)->durchlaufen((int) $jobsuchender->getId());
        // Die Sichtungen neu lesen: funkstille_gemeldet_am setzt der Versand per SQL
        foreach ($this->em()->getRepository(Sichtung::class)->findAll() as $sichtung) {
            $this->em()->refresh($sichtung);
        }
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

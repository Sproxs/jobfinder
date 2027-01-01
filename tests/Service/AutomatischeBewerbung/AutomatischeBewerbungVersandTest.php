<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Command\BewerbungenVerschickenCommand;
use App\Entity\Anschreiben;
use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Bewerbungsanhang;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\AutomatischeBewerbung\Versandausgang;
use App\Service\AutomatischeBewerbung\Zufall;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Mappe\Qpdf;
use App\Service\Postfach\BewerbungsmailGescheitert;
use App\Service\Postfach\Bewerbungsmailversand;
use App\Service\Postfach\PostfachFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\Namensaufloesung;
use App\Tests\BewerbungsmailversandAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\NamensaufloesungAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\Webseitenfund;
use App\Tests\ZufallAttrappe;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Process\Process;

/**
 * Bewerbungen verschicken (Konzept § 4.12, #303): Probelauf an die eigene Adresse, echt an die Bewerbungsadresse mit
 * „Beworben“ und festgehaltener Mappe, Nachholen nach dem Umschalten, letzte Prüfung direkt vor dem Versand
 * (Festlegung 5), nie doppelt (Festlegung 4) und Anhang (Festlegung 7). Der Mailserver ist eine Attrappe, ohne Netz.
 */
final class AutomatischeBewerbungVersandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-29 14:00:00';
    private const string POSTFACH = 'anna@example.org';
    private const string FIRMA_ADRESSE = 'jobs@muster-gmbh.example';
    private const string BESCHREIBUNG = "Wir suchen eine PHP-Entwicklerin.\nBitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.";
    private const string MAILTEXT = "Sehr geehrte Damen und Herren,\n\nich bewerbe mich als PHP-Entwicklerin.\n\nMit freundlichen Grüßen\nErika Musterfrau";

    private BewerbungsmailversandAttrappe $mailserver;
    private ZufallAttrappe $zufall;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->mailserver = new BewerbungsmailversandAttrappe();
        self::getContainer()->set(Bewerbungsmailversand::class, $this->mailserver);
        // Ohne festgelegte Werte: Beginn 7:01, Abstand 3 Minuten (jeweils das Minimum)
        $this->zufall = new ZufallAttrappe();
        self::getContainer()->set(Zufall::class, $this->zufall);
        self::getContainer()->set(Namensaufloesung::class, new NamensaufloesungAttrappe(['smtp.example.org' => '93.184.216.34']));
    }

    public function testBeiVersandAusGehtNichtsRaus(): void
    {
        $anna = $this->konto(Versandmodus::Aus);
        $bewerbung = $this->bereiteBewerbung($anna);

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertSame([], $this->mailserver->mails);
        self::assertSame(0, $zahlen[Versandausgang::ProbelaufVerschickt->value] + $zahlen[Versandausgang::Verschickt->value]);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());
    }

    public function testProbelaufSchicktSamtAnhangAnDieEigeneAdresseMitHinweisUndLaesstStandUnberuehrt(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf Erika');
        $this->dokument($anna, DokumentArt::Zeugnis, 'Arbeitszeugnis');
        $this->dokument($anna, DokumentArt::Sonstiges, 'Zertifikat');
        $this->dokument($anna, DokumentArt::Zeugnis, 'Altes Zeugnis', standard: false);
        $bewerbung = $this->bereiteBewerbung($anna);

        self::assertSame(Versandausgang::ProbelaufVerschickt, $this->versand()->verschicken($bewerbung));

        self::assertCount(1, $this->mailserver->mails);
        $gesendet = $this->mailserver->mails[0];
        self::assertSame(self::POSTFACH, $gesendet['absender']);
        self::assertSame('geheimes-app-passwort', $gesendet['passwort']);
        self::assertSame('93.184.216.34', $gesendet['ip']);
        $mail = $gesendet['mail'];
        self::assertSame([self::POSTFACH], self::empfaenger($mail), 'im Probelauf nie an die Firma');
        self::assertSame(self::POSTFACH, $mail->getFrom()[0]->getAddress());
        self::assertSame('[Probelauf] Bewerbung als PHP-Entwickler (m/w/d)', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('Diese Bewerbung wäre an '.self::FIRMA_ADRESSE.' gegangen', $text);
        self::assertStringContainsString(self::MAILTEXT, $text);
        self::assertSame([Bewerbungsanhang::DATEI_LEBENSLAUF, Bewerbungsanhang::DATEI_ZEUGNISSE], self::anhaenge($mail));
        $seitenJeDokument = self::seiten($this->pdf());
        self::assertGreaterThan(0, $seitenJeDokument);
        $dateien = $mail->getAttachments();
        self::assertSame($seitenJeDokument, self::seiten($dateien[0]->getBody()), 'Lebenslauf.pdf enthält nur den Lebenslauf');
        self::assertSame(2 * $seitenJeDokument, self::seiten($dateien[1]->getBody()), 'Zeugnisse.pdf enthält Zeugnis und Sonstiges, nicht das Zeugnis ohne Standard');

        $bewerbung = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $bewerbung->getZustand());
        self::assertTrue($bewerbung->istProbelauf());
        self::assertCount(1, $bewerbung->getVerschickteMails());
        $festgehalten = $bewerbung->getVerschickteMails()[0];
        self::assertTrue($festgehalten->istProbelauf());
        self::assertSame(self::FIRMA_ADRESSE, $this->entschluesselt($festgehalten->getEmpfaenger()), 'festgehalten ist, an wen sie gegangen wäre');
        self::assertSame(['Lebenslauf Erika', 'Arbeitszeugnis', 'Zertifikat'], array_map(fn (array $eintrag): string => (string) $this->entschluesselt($eintrag['name']), $festgehalten->getDokumente()));
        $sichtung = $bewerbung->getSichtung();
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand(), 'Bewerbungsstand bleibt im Probelauf');
        self::assertSame(0, $this->beworbenWechsel(), 'kein Verlaufseintrag „Beworben“');

        // Im Probelauf geht dieselbe Bewerbung nicht noch einmal an die eigene Adresse
        $this->versand()->offeneVerschicken();
        self::assertCount(1, $this->mailserver->mails);
    }

    public function testImProbelaufBleibtDie90TageRegelUnberuehrt(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $erste = $this->bereiteBewerbung($anna);
        $zweite = $this->bereiteBewerbung($anna, titel: 'Backend-Entwickler (m/w/d)');

        $zahlen = $this->allesVerschicken();

        self::assertSame(2, $zahlen[Versandausgang::ProbelaufVerschickt->value], 'eine Bewerbung im Probelauf zählt nicht für die 90 Tage');
        self::assertSame([[self::POSTFACH], [self::POSTFACH]], array_map(static fn (array $m): array => self::empfaenger($m['mail']), $this->mailserver->mails));
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($erste)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($zweite)->getZustand());
    }

    public function testEchtSchicktAnDieBewerbungsadresseSetztBeworbenUndHaeltFest(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf Erika');
        $bewerbung = $this->bereiteBewerbung($anna, stand: Bewerbungsstand::Interessant, bewerben: true);

        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($bewerbung));

        $mail = $this->mailserver->mails[0]['mail'];
        self::assertSame([self::FIRMA_ADRESSE], self::empfaenger($mail));
        self::assertSame(self::POSTFACH, $mail->getFrom()[0]->getAddress());
        self::assertSame('Bewerbung als PHP-Entwickler (m/w/d)', $mail->getSubject());
        self::assertSame(self::MAILTEXT."\n", $mail->getTextBody());
        self::assertSame([Bewerbungsanhang::DATEI_LEBENSLAUF], self::anhaenge($mail), 'ohne Zeugnisse nur der Lebenslauf');

        $bewerbung = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $bewerbung->getZustand());
        self::assertFalse($bewerbung->istProbelauf());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $bewerbung->getVersandVermerktAm());
        self::assertCount(1, $bewerbung->getVerschickteMails());
        $festgehalten = $bewerbung->getVerschickteMails()[0];
        self::assertFalse($festgehalten->istProbelauf());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $festgehalten->getVerschicktAm());
        self::assertSame(self::FIRMA_ADRESSE, $this->entschluesselt($festgehalten->getEmpfaenger()));
        self::assertFalse($festgehalten->istFreemail());
        self::assertSame(self::MAILTEXT, $this->entschluesselt($festgehalten->getText()));
        self::assertCount(1, $festgehalten->getDokumente());
        self::assertSame('lebenslauf', $festgehalten->getDokumente()[0]['art']);
        self::assertSame(Bewerbungsstand::Beworben, $bewerbung->getSichtung()->getBewerbungsstand());
        self::assertSame(1, $this->beworbenWechsel(), 'der Wechsel auf „Beworben“ steht im Verlauf');
        self::assertStringNotContainsString(self::FIRMA_ADRESSE, (string) json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT empfaenger, text FROM verschickte_mail')), 'nur verschlüsselt');
    }

    public function testNachDemUmschaltenWerdenBewerbungenAusDemProbelaufNachgeholtVerworfeneNicht(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bleibt = $this->bereiteBewerbung($anna);
        $verworfen = $this->bereiteBewerbung($anna, firma: 'Andere AG', titel: 'PHP-Entwickler', beschreibung: 'Bitte senden Sie Ihre Bewerbung an karriere@andere-ag.example.');
        $this->allesVerschicken();
        self::assertCount(2, $this->mailserver->mails);
        self::assertSame(2, $this->versand()->nachzuholende($this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail()));

        // Im Probelauf verworfen: zählt nicht mehr und wird nicht nachgeholt
        $sichtung = $this->neu($verworfen)->getSichtung();
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::JETZT), 'passt doch nicht');
        $this->em()->flush();
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(1, $this->versand()->nachzuholende($konto));

        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $zahlen = $this->allesVerschicken();

        self::assertSame(1, $zahlen[Versandausgang::Verschickt->value]);
        self::assertCount(3, $this->mailserver->mails);
        self::assertSame([self::FIRMA_ADRESSE], self::empfaenger($this->mailserver->mails[2]['mail']));
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($bleibt)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($verworfen)->getZustand());
        self::assertSame(Bewerbungsstand::Verworfen, $this->neu($verworfen)->getSichtung()->getBewerbungsstand());

        // Ein zweiter Lauf schickt nichts doppelt
        $this->allesVerschicken();
        self::assertCount(3, $this->mailserver->mails);
    }

    public function testLetztePruefungStelleNichtMehrAusgeschriebenOderStandNichtMehrOffenGehtNichtsRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $ausgelaufen = $this->bereiteBewerbung($anna);
        $ausgelaufen->getSichtung()->getStelle()->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-12-28'));
        $gespraech = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', stand: Bewerbungsstand::Gespraech);
        $this->em()->flush();

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertSame([], $this->mailserver->mails);
        self::assertSame(2, $zahlen[Versandausgang::Uebersprungen->value]);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($ausgelaufen)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($gespraech)->getZustand());
    }

    public function testLetztePruefungTagesgrenzeWunschBewerbenZuerst(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $neue = [];
        for ($i = 1; $i <= AutomatischeBewerbungVersand::TAGESGRENZE; ++$i) {
            $neue[] = $this->bereiteBewerbung($anna, firma: 'Firma '.$i, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@firma%d.example.', $i));
        }
        $interessant = $this->bereiteBewerbung($anna, firma: 'Wunschfirma', stand: Bewerbungsstand::Interessant, bewerben: true, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@wunschfirma.example.');

        $zahlen = $this->allesVerschicken();

        self::assertSame(AutomatischeBewerbungVersand::TAGESGRENZE, $zahlen[Versandausgang::Verschickt->value]);
        self::assertCount(AutomatischeBewerbungVersand::TAGESGRENZE, $this->mailserver->mails);
        self::assertSame(['jobs@wunschfirma.example'], self::empfaenger($this->mailserver->mails[0]['mail']), 'Treffer mit Wunsch „Bewerben“ gehen vor');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($interessant)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($neue[AutomatischeBewerbungVersand::TAGESGRENZE - 1])->getZustand(), 'die sechste wartet auf morgen');

        // Am nächsten Tag geht sie raus
        self::mockTime(new \DateTimeImmutable('2026-12-30 08:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->allesVerschicken();
        self::assertCount(AutomatischeBewerbungVersand::TAGESGRENZE + 1, $this->mailserver->mails);
    }

    /**
     * #344, E4: Der Vorrang hängt am Wunsch „Bewerben“, nicht am Stand. Ein neuer Treffer mit Wunsch geht vor gemerkten
     * Treffern ohne Wunsch, auch wenn diese früher versandfertig waren.
     */
    public function testNeuerTrefferMitWunschGehtVorGemerktenOhneWunsch(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $gemerkt = [];
        for ($i = 1; $i <= AutomatischeBewerbungVersand::TAGESGRENZE; ++$i) {
            $gemerkt[] = $this->bereiteBewerbung($anna, firma: 'Firma '.$i, stand: Bewerbungsstand::Interessant, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@firma%d.example.', $i));
        }
        $wunsch = $this->bereiteBewerbung($anna, firma: 'Wunschfirma', bewerben: true, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@wunschfirma.example.');

        $this->allesVerschicken();

        self::assertCount(AutomatischeBewerbungVersand::TAGESGRENZE, $this->mailserver->mails);
        self::assertSame(['jobs@wunschfirma.example'], self::empfaenger($this->mailserver->mails[0]['mail']), '„Bewerben“ geht vor „Gemerkt“ ohne Wunsch');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($wunsch)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($gemerkt[AutomatischeBewerbungVersand::TAGESGRENZE - 1])->getZustand(), 'der letzte gemerkte wartet auf morgen');
    }

    /**
     * #344, E9: Ist die Tagesgrenze erreicht, geht ein neuer Treffer mit Wunsch „Bewerben“ am nächsten Tag als Erster
     * raus, vor gemerkten Treffern ohne Wunsch, die schon länger warten.
     */
    public function testNachDerTagesgrenzeGehtDerWunschAmNaechstenTagVorGemerktenOhneWunsch(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        for ($i = 1; $i <= AutomatischeBewerbungVersand::TAGESGRENZE + 2; ++$i) {
            $this->bereiteBewerbung($anna, firma: 'Firma '.$i, stand: Bewerbungsstand::Interessant, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@firma%d.example.', $i));
        }
        $this->allesVerschicken();
        self::assertCount(AutomatischeBewerbungVersand::TAGESGRENZE, $this->mailserver->mails);

        $wunsch = $this->bereiteBewerbung($anna, firma: 'Wunschfirma', bewerben: true, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@wunschfirma.example.', versandfertigAm: '2026-12-29 14:00:00');
        $this->allesVerschicken();
        self::assertCount(AutomatischeBewerbungVersand::TAGESGRENZE, $this->mailserver->mails, 'die Tagesgrenze gilt auch für „Bewerben“');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($wunsch)->getZustand());

        self::mockTime(new \DateTimeImmutable('2026-12-30 08:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->allesVerschicken();

        self::assertGreaterThan(AutomatischeBewerbungVersand::TAGESGRENZE, \count($this->mailserver->mails));
        self::assertSame(['jobs@wunschfirma.example'], self::empfaenger($this->mailserver->mails[AutomatischeBewerbungVersand::TAGESGRENZE]['mail']), 'am nächsten Tag geht der Wunsch als Erster raus');
    }

    public function testLetztePruefungEineBewerbungJeFirmaIn90TagenAuchVonHand(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        // Vor 30 Tagen von Hand beworben, der Treffer steht heute auf „Absage“
        $frueher = $this->treffer($anna, 'Muster GmbH', 'Frontend-Entwickler', self::BESCHREIBUNG);
        $frueher->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-11-29 10:00:00'));
        $frueher->standWechseln(Bewerbungsstand::Absage, new \DateTimeImmutable('2026-12-10 10:00:00'));
        $this->em()->flush();
        $bewerbung = $this->bereiteBewerbung($anna);

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($bewerbung));

        self::assertSame([], $this->mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neu($bewerbung)->getZustand());
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $this->neu($bewerbung)->getGruende());
    }

    /**
     * #344, Regel 7 (E10): Hat der Jobsuchende die Rückfrage zur früheren Bewerbung bestätigt, geht die Bewerbung im
     * Versand trotzdem raus; kommt nach dem Ja noch eine Bewerbung an dieselbe Firma dazu, wartet sie wie bisher.
     */
    public function testNachDemJaZurFrueherenBewerbungGehtSieRausEineSpaetereLaesstSieWarten(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $frueher = $this->treffer($anna, 'Muster GmbH', 'Frontend-Entwickler', self::BESCHREIBUNG);
        $frueher->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-11-29 10:00:00'));
        $this->em()->flush();
        $bestaetigt = $this->bereiteBewerbung($anna);
        $bestaetigt->getSichtung()->bewerbenWuenschen(new \DateTimeImmutable('2026-12-20 09:00:00'), true);
        $this->em()->flush();

        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($bestaetigt), 'nach dem Ja trotz der früheren');

        $spaeter = $this->bereiteBewerbung($anna, titel: 'Backend-Entwickler (m/w/d)');
        $spaeter->getSichtung()->bewerbenWuenschen(new \DateTimeImmutable('2026-12-20 09:00:00'), true);
        $this->em()->flush();

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($spaeter), 'die erste ging nach dem Ja raus');
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $this->neu($spaeter)->getGruende());
        self::assertCount(1, $this->mailserver->mails);
    }

    public function testNach91TagenGehtSieWiederRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $frueher = $this->treffer($anna, 'Muster GmbH', 'Frontend-Entwickler', self::BESCHREIBUNG);
        $frueher->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-09-29 10:00:00'));
        $this->em()->flush();

        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($this->bereiteBewerbung($anna)));
    }

    public function testEinEigenesBeworbenAmAendertDie90TageRegelNicht(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        // Vor 30 Tagen beworben, das eigene Datum (#330) liegt mehr als 90 Tage zurück: Die Regel rechnet mit dem Wechsel
        $frueher = $this->treffer($anna, 'Muster GmbH', 'Frontend-Entwickler', self::BESCHREIBUNG);
        $frueher->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-11-29 10:00:00'));
        $frueher->beworbenAmAendern(new \DateTimeImmutable('2026-08-01'));
        $this->em()->flush();
        $bewerbung = $this->bereiteBewerbung($anna);

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($bewerbung));
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $this->neu($bewerbung)->getGruende());
    }

    public function testEinEigenesBeworbenAmInnerhalbVon90TagenSperrtDieFirmaNicht(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        // Vor über 90 Tagen beworben, das eigene Datum (#330) ist gestern: Die Regel rechnet mit dem Wechsel
        $alt = $this->treffer($anna, 'Muster GmbH', 'Frontend-Entwickler', self::BESCHREIBUNG);
        $alt->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-09-29 10:00:00'));
        $alt->beworbenAmAendern(new \DateTimeImmutable('2026-12-28'));
        $this->em()->flush();

        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($this->bereiteBewerbung($anna)));
    }

    public function testOhneBewerbungsadresseOderNachEntfernenWartetSie(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $ohne = $this->bereiteBewerbung($anna, beschreibung: 'Bewerben Sie sich über unser Portal.');
        $entfernt = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH');
        $entfernt->getSichtung()->bewerbungsadresseSetzen(null, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $this->versand()->offeneVerschicken();

        self::assertSame([], $this->mailserver->mails);
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($ohne)->getGruende());
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($entfernt)->getGruende());
    }

    public function testKommtZurWartendenOhneBewerbungsadresseEineErkannteOderEigeneDazuGehtSieOhneNeuesSchreibenRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $erkannt = $this->bereiteBewerbung($anna, beschreibung: 'Wir suchen eine PHP-Entwicklerin.');
        $eigene = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bewerben Sie sich gern bei uns.');
        $this->allesVerschicken();
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($erkannt)->getGruende());
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($eigene)->getGruende());

        // Die Anzeige nennt inzwischen eine Adresse; beim anderen Treffer trägt der Jobsuchende eine ein
        $this->neu($erkannt)->getSichtung()->getStelle()->setBeschreibung(self::BESCHREIBUNG);
        $this->em()->flush();
        $this->neu($eigene)->getSichtung()->bewerbungsadresseSetzen($this->verschluesselung()->verschluesseln('chefin@zweite.example'), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $zahlen = $this->allesVerschicken();

        self::assertSame(2, $zahlen[Versandausgang::Verschickt->value]);
        $empfaenger = array_map(static fn (array $m): array => self::empfaenger($m['mail']), $this->mailserver->mails);
        sort($empfaenger);
        self::assertSame([['chefin@zweite.example'], [self::FIRMA_ADRESSE]], $empfaenger);
        self::assertSame(self::MAILTEXT, $this->entschluesselt($this->neu($erkannt)->getVerschickteMails()[0]->getText()), 'der geprüfte Text, ohne neues Schreiben');
        self::assertSame(1, $this->neu($erkannt)->getSchreibversuche(), 'nicht neu geschrieben');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($eigene)->getZustand());
    }

    /**
     * #326: Solange die KI den Anzeigentext noch liest, ist die Bewerbung vorbereitet, geht aber nicht raus, auch nicht bei
     * der Prüfung jede Minute (#333, verschickenWasDranIst()); hat sie die Adresse gewählt, macht der Lauf alle 15 Minuten
     * die Bewerbung wieder versandfertig (adresseNachgetragen()), und sie geht ohne neues Schreiben raus.
     */
    public function testWaehrendDieKiDenTextLiestWartetSieDanachGehtSieAnDieGewaehlteAdresse(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $text = "Ihre Bewerbung richten Sie bitte an:\n\nMuster GmbH\nPersonalabteilung\nMusterstr. 1\n00000 Musterstadt\n\npersonal@muster-gmbh.example";
        $bewerbung = $this->bereiteBewerbung($anna, beschreibung: $text);
        $stelle = $bewerbung->getSichtung()->getStelle();
        $anzeige = new Anzeige($stelle, 'ba', 'ba-326', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->persist($anzeige);
        $ablage = self::getContainer()->get(Textlesungsablage::class);
        $ablage->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), Adressauswahl::offen((int) $bewerbung->getSichtung()->getId(), new \DateTimeImmutable(self::JETZT))));
        $this->em()->flush();
        $this->em()->clear();

        $this->versand()->verschickenWasDranIst();

        self::assertCount(0, $this->mailserver->mails, 'die KI liest noch: nichts verschickt');
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($bewerbung)->getGruende());

        self::assertSame(0, $this->versand()->adresseNachgetragen(), 'die KI liest noch: nicht wieder versandfertig');
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($bewerbung)->getGruende());

        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        $ablage->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), Adressauswahl::gewaehlt('personal@muster-gmbh.example', 'Bewerbungen an die Personalabteilung.', fundstelle: 'personal@muster-gmbh.example')));
        $this->em()->flush();
        $this->em()->clear();
        $this->versand()->verschickenWasDranIst();
        self::assertCount(0, $this->mailserver->mails, 'die Prüfung jede Minute trägt keine Adresse nach');

        self::assertSame(1, $this->versand()->adresseNachgetragen());
        $this->versand()->verschickenWasDranIst();

        self::assertCount(1, $this->mailserver->mails);
        self::assertSame(['personal@muster-gmbh.example'], self::empfaenger($this->mailserver->mails[0]['mail']));
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($bewerbung)->getZustand());
    }

    /**
     * #327: Eine Adresse, die die KI auf der Webseite der Firma gewählt hat, gilt wie eine erkannte: Eine Bewerbung, die
     * ohne Adresse wartete, wird beim Lauf alle 15 Minuten wieder versandfertig (adresseNachgetragen()) und geht
     * automatisch an sie raus, im Probelauf an die eigene Adresse mit dem Hinweis, an wen sie gegangen wäre.
     */
    #[TestWith([Versandmodus::Echt])]
    #[TestWith([Versandmodus::Probelauf])]
    public function testEineAdresseVonDerWebseiteDerFirmaGiltWieEineErkannte(Versandmodus $modus): void
    {
        $anna = $this->konto($modus);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna, beschreibung: 'Wir suchen eine PHP-Entwicklerin. Fragen an personal@muster-gmbh.example.');
        $anzeige = new Anzeige($bewerbung->getSichtung()->getStelle(), 'ba', 'ba-327', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->persist($anzeige);
        $this->em()->flush();
        $this->em()->clear();

        $this->versand()->verschickenWasDranIst();
        self::assertCount(0, $this->mailserver->mails, 'ohne Adresse geht nichts raus');
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($bewerbung)->getGruende());

        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        self::getContainer()->get(Webseitenablage::class)->speichern($anzeige, Webseitenfund::gewaehlt('bewerbung@muster-gmbh.example'));
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame(1, $this->versand()->adresseNachgetragen());
        $this->versand()->verschickenWasDranIst();

        self::assertCount(1, $this->mailserver->mails, $modus->value);
        $mail = $this->mailserver->mails[0]['mail'];
        if (Versandmodus::Echt === $modus) {
            self::assertSame(['bewerbung@muster-gmbh.example'], self::empfaenger($mail));
            self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($bewerbung)->getZustand());
        } else {
            self::assertSame([self::POSTFACH], self::empfaenger($mail), 'im Probelauf an die eigene Adresse');
            self::assertStringContainsString('bewerbung@muster-gmbh.example', (string) $mail->getTextBody());
            self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($bewerbung)->getZustand());
        }
    }

    /**
     * #326, F1: Eine Adresse aus einer früher abgerufenen Originalanzeige gilt erst, wenn die KI den Anzeigentext gelesen
     * und nichts gefunden hat. Solange ihre Antwort aussteht oder sie für den passenden Treffer noch gar nicht begonnen
     * hat, geht nichts raus.
     */
    public function testDieAdresseAusDerOriginalanzeigeWartetAufDasLesenDesTexts(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $text = "Ihre Bewerbung richten Sie bitte an:\n\nMuster GmbH\nPersonalabteilung\nMusterstr. 1\n00000 Musterstadt\n\npersonal@muster-gmbh.example";
        $bewerbung = $this->bereiteBewerbung($anna, beschreibung: $text, stand: Bewerbungsstand::Interessant, bewerben: true);
        $anzeige = new Anzeige($bewerbung->getSichtung()->getStelle(), 'ba', 'ba-326', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->persist($anzeige);
        $originalanzeige = (new Bewerbungsadresssuche())->imText('Bewerbungen bitte an jobs@muster-gmbh.example senden.')->ausOriginalanzeige(null);
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($anzeige, new Originalanzeige('https://muster-gmbh.example/jobs/1', new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, $originalanzeige));
        $this->em()->flush();
        $this->em()->clear();

        $this->versand()->offeneVerschicken();
        self::assertCount(0, $this->mailserver->mails, 'die KI hat den Text noch nicht gelesen');
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($bewerbung)->getGruende());

        $ablage = self::getContainer()->get(Textlesungsablage::class);
        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        $ablage->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), Adressauswahl::offen((int) $bewerbung->getSichtung()->getId(), new \DateTimeImmutable(self::JETZT))));
        $this->em()->flush();
        $this->em()->clear();
        $this->versand()->adresseNachgetragen();
        $this->versand()->offeneVerschicken();
        self::assertCount(0, $this->mailserver->mails, 'die KI liest noch');

        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        $ablage->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), Adressauswahl::gewaehlt(null, 'Keine eindeutige Adresse.')));
        $this->em()->flush();
        $this->em()->clear();
        $this->versand()->adresseNachgetragen();
        $this->versand()->offeneVerschicken();

        self::assertCount(1, $this->mailserver->mails, 'die KI fand nichts: dann gilt die Originalanzeige');
        self::assertSame(['jobs@muster-gmbh.example'], self::empfaenger($this->mailserver->mails[0]['mail']));
    }

    /**
     * #326: Für einen Treffer, der nicht passt (hier neu ohne Score), liest die KI nicht; dann wartet auch nichts auf sie,
     * und die Adresse aus der früher abgerufenen Originalanzeige gilt für eine schon vorbereitete Bewerbung.
     */
    public function testOhneLesenFuerEinenNichtPassendenTrefferGiltDieOriginalanzeige(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $text = "Ihre Bewerbung richten Sie bitte an:\n\nMuster GmbH\nPersonalabteilung\nMusterstr. 1\n00000 Musterstadt\n\npersonal@muster-gmbh.example";
        $bewerbung = $this->bereiteBewerbung($anna, beschreibung: $text);
        $anzeige = new Anzeige($bewerbung->getSichtung()->getStelle(), 'ba', 'ba-326-np', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->persist($anzeige);
        $originalanzeige = (new Bewerbungsadresssuche())->imText('Bewerbungen bitte an jobs@muster-gmbh.example senden.')->ausOriginalanzeige(null);
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($anzeige, new Originalanzeige('https://muster-gmbh.example/jobs/1', new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, $originalanzeige));
        $this->em()->flush();
        $this->em()->clear();

        $this->versand()->offeneVerschicken();

        self::assertCount(1, $this->mailserver->mails);
        self::assertSame(['jobs@muster-gmbh.example'], self::empfaenger($this->mailserver->mails[0]['mail']));
    }

    public function testSchonWartendeOhneBewerbungsadresseWerdenBeimNaechstenLaufVersandfertigAuchAusserhalbDerVersandzeit(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        // Wie beim Deploy vorgefunden: wartet nur wegen der fehlenden Adresse, die der Treffer inzwischen hat
        $bewerbung = $this->bereiteBewerbung($anna);
        $bewerbung->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-21 10:00:00'));
        $this->em()->flush();

        self::mockTime(new \DateTimeImmutable('2026-12-30 06:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->allesVerschicken();

        $danach = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $danach->getZustand());
        self::assertSame([], $danach->getGruende());
        self::assertCount(0, $this->mailserver->mails, 'vor 7 Uhr geht trotzdem nichts raus');

        // Ab dem Beginn des Tages, spätestens 7:15 (#333)
        self::mockTime(new \DateTimeImmutable('2026-12-30 07:15:00', new \DateTimeZone('Europe/Berlin')));
        $this->allesVerschicken();
        self::assertCount(1, $this->mailserver->mails);
        self::assertSame([self::POSTFACH], self::empfaenger($this->mailserver->mails[0]['mail']), 'im Probelauf an die eigene Adresse');
    }

    /**
     * #333: Die Prüfung jede Minute (BewerbungenVerschicken) trägt keine Adressen nach; das macht weiter der Lauf alle
     * 15 Minuten (AutomatischBewerben), damit nicht jede Minute alle wartenden Bewerbungen durchgesehen werden.
     */
    public function testDiePruefungJedeMinuteMachtNurAufDieAdresseWartendeNichtVersandfertig(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $bewerbung->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-21 10:00:00'));
        $this->em()->flush();

        $this->versand()->verschickenWasDranIst();

        self::assertSame([], $this->mailserver->mails);
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($bewerbung)->getGruende(), 'die Prüfung jede Minute sieht wartende nicht durch');

        self::assertSame(1, $this->versand()->adresseNachgetragen());
        $this->em()->clear();
        $this->versand()->verschickenWasDranIst();
        self::assertCount(1, $this->mailserver->mails, 'nach dem Nachtragen geht sie bei der nächsten Prüfung raus');
    }

    public function testKommtEineAdresseDazuAberDerTextIstGeaendertWartetSieWeiter(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna, beschreibung: 'Wir suchen eine PHP-Entwicklerin.');
        $this->versand()->offeneVerschicken();
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($bewerbung)->getGruende());

        $sichtung = $this->neu($bewerbung)->getSichtung();
        $sichtung->bewerbungsadresseSetzen($this->verschluesselung()->verschluesseln('chefin@muster-gmbh.example'), new \DateTimeImmutable(self::JETZT));
        $anschreiben = $this->em()->getRepository(Anschreiben::class)->findOneBy(['sichtung' => $sichtung]) ?? self::fail();
        $anschreiben->textAendern($this->verschluesselung()->verschluesseln(self::MAILTEXT.' Nachtrag'), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->versand()->offeneVerschicken();

        self::assertSame([], $this->mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neu($bewerbung)->getZustand());
        self::assertSame([Wartegrund::EigenesAnschreiben], $this->neu($bewerbung)->getGruende(), 'der geänderte Text geht nicht ungeprüft raus');
    }

    public function testNachDerAdresseGeltenDieUebrigenPruefungenUnveraendert(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $verworfen = $this->bereiteBewerbung($anna, firma: 'Verworfen GmbH');
        $weg = $this->bereiteBewerbung($anna, firma: 'Weg GmbH');
        $firma = $this->bereiteBewerbung($anna, firma: 'Dritte GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@dritte.example.');
        $frueher = $this->bereiteBewerbung($anna, firma: 'Dritte GmbH', titel: 'Backend-Entwickler (m/w/d)', stand: Bewerbungsstand::Beworben);
        foreach ([$verworfen, $weg, $firma] as $bewerbung) {
            $bewerbung->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-21 10:00:00'));
        }
        $verworfen->getSichtung()->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::JETZT), 'passt nicht');
        $weg->getSichtung()->getStelle()->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        self::assertNotNull($frueher->getId());

        $this->versand()->offeneVerschicken();

        self::assertSame([], $this->mailserver->mails, 'Stand, Stelle und 90-Tage-Regel halten sie weiter auf');
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $this->neu($firma)->getGruende());
        foreach ([$verworfen, $weg] as $bewerbung) {
            $danach = $this->neu($bewerbung);
            self::assertSame(AutomatischeBewerbungZustand::Wartet, $danach->getZustand(), 'verworfene und nicht mehr ausgeschriebene werden nicht versandfertig');
            self::assertSame([Wartegrund::KeineBewerbungsadresse], $danach->getGruende());
        }
    }

    public function testRuhendeUndAusgeschalteteKontenBleibenBeimNachtragenUnberuehrt(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $bewerbung->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-21 10:00:00'));
        $anna->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::assertSame(0, $this->versand()->adresseNachgetragen(), 'ruhendes Konto');
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($bewerbung)->getGruende());

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->loeschungAbbrechen();
        $konto->versandSchalten(Versandmodus::Aus, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::assertSame(0, $this->versand()->adresseNachgetragen(), 'Versand aus');
        $danach = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $danach->getZustand());
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $danach->getGruende());
    }

    public function testEinUnbekannterAlterGrundZaehltNichtAlsWiederVersandfertig(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $bewerbung->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, new \DateTimeImmutable('2026-12-21 10:00:00'));
        $this->em()->flush();
        $this->em()->getConnection()->executeStatement('UPDATE automatische_bewerbung SET gruende = ? WHERE id = ?', ['["keine_bewerbungsadresse","alter_grund"]', $bewerbung->getId()]);
        $this->em()->clear();

        self::assertSame(0, $this->versand()->adresseNachgetragen(), 'die Entität ändert nichts, also zählt sie nicht');
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neu($bewerbung)->getZustand());
    }

    public function testBewerbungenMitAnderenGruendenBleibenUnberuehrt(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $faelle = [
            [Wartegrund::PruefungNichtBestanden],
            [Wartegrund::KeineBewerbungsadresse, Wartegrund::GehaltswunschFehlt],
            [Wartegrund::BewerbungsadresseUngueltig],
            [Wartegrund::FirmaInNeunzigTagen],
            [Wartegrund::VersandUnklar],
        ];
        $bewerbungen = [];
        foreach ($faelle as $i => $gruende) {
            $bewerbung = $this->bereiteBewerbung($anna, firma: 'Firma '.$i, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@firma'.$i.'.example.');
            $bewerbung->abschliessen($gruende, null, new \DateTimeImmutable('2026-12-21 10:00:00'));
            $bewerbungen[$i] = $bewerbung;
        }
        $this->em()->flush();

        $this->versand()->offeneVerschicken();

        self::assertSame([], $this->mailserver->mails);
        foreach ($faelle as $i => $gruende) {
            $danach = $this->neu($bewerbungen[$i]);
            self::assertSame(AutomatischeBewerbungZustand::Wartet, $danach->getZustand());
            self::assertSame($gruende, $danach->getGruende());
        }
    }

    public function testAnEineGeaenderteOderSelbstEingetrageneBewerbungsadresseGehtSieAuch(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $geaendert = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH');
        $geaendert->getSichtung()->bewerbungsadresseSetzen($this->verschluesselung()->verschluesseln('chefin@zweite.example'), new \DateTimeImmutable(self::JETZT));
        $eingetragen = $this->bereiteBewerbung($anna, firma: 'Dritte KG', beschreibung: 'Bewerben Sie sich gern bei uns.');
        $eingetragen->getSichtung()->bewerbungsadresseSetzen($this->verschluesselung()->verschluesseln('muster.jobs@gmx.de'), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $zahlen = $this->allesVerschicken();

        self::assertSame(2, $zahlen[Versandausgang::Verschickt->value]);
        $empfaenger = array_map(static fn (array $m): array => self::empfaenger($m['mail']), $this->mailserver->mails);
        sort($empfaenger);
        self::assertSame([['chefin@zweite.example'], ['muster.jobs@gmx.de']], $empfaenger, 'die Angabe des Jobsuchenden geht vor');
        $festgehalten = $this->neu($eingetragen)->getVerschickteMails()[0];
        self::assertSame('muster.jobs@gmx.de', $this->entschluesselt($festgehalten->getEmpfaenger()));
        self::assertTrue($festgehalten->istFreemail(), 'auch eine selbst eingetragene Freemail-Adresse ist kenntlich');
        self::assertSame(Bewerbungsstand::Beworben, $this->neu($geaendert)->getSichtung()->getBewerbungsstand());
    }

    public function testImProbelaufGeaenderteBewerbungsadresseWirdNachgeholtAnDieNeueAdresse(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->allesVerschicken();
        self::assertStringContainsString('wäre an '.self::FIRMA_ADRESSE.' gegangen', (string) $this->mailserver->mails[0]['mail']->getTextBody());

        $sichtung = $this->neu($bewerbung)->getSichtung();
        $sichtung->bewerbungsadresseSetzen($this->verschluesselung()->verschluesseln('chefin@muster-gmbh.example'), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(1, $this->versand()->nachzuholende($konto), 'eine geänderte Adresse hält das Nachholen nicht auf');
        self::assertSame(0, $this->versand()->imProbelaufBearbeitete($konto));

        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->allesVerschicken();

        self::assertCount(2, $this->mailserver->mails);
        self::assertSame(['chefin@muster-gmbh.example'], self::empfaenger($this->mailserver->mails[1]['mail']));
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($bewerbung)->getZustand());
    }

    public function testGeaenderterTextGehtNichtAutomatischRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $anschreiben = $this->em()->getRepository(Anschreiben::class)->findOneBy(['sichtung' => $bewerbung->getSichtung()]) ?? self::fail();
        $anschreiben->textAendern($this->verschluesselung()->verschluesseln(self::MAILTEXT.' Nachtrag'), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($bewerbung));
        self::assertSame([Wartegrund::EigenesAnschreiben], $this->neu($bewerbung)->getGruende());
        self::assertSame([], $this->mailserver->mails);
    }

    public function testAnhangOhneLebenslaufGehtNichtsRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Zeugnis, 'Zeugnis');
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf, nicht Standard', standard: false);
        $bewerbung = $this->bereiteBewerbung($anna);

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($bewerbung));

        self::assertSame([], $this->mailserver->mails);
        self::assertSame([Wartegrund::LebenslaufFehlt], $this->neu($bewerbung)->getGruende());
        self::assertSame(Bewerbungsstand::Neu, $this->neu($bewerbung)->getSichtung()->getBewerbungsstand());
    }

    public function testAnhangUeber10MbGehtNichtsRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        // Zwei Dateien zu je knapp 6 MB: jede für sich erlaubt (10 MB je Datei), zusammen über 10 MB
        $gross = $this->pdf()."\n%".str_repeat('x', 6 * 1024 * 1024);
        $ablage = self::getContainer()->get(Dokumentenablage::class);
        $ablage->hochladen($this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail(), $gross, 'z1.pdf', DokumentArt::Zeugnis, 'Zeugnis 1', true);
        $ablage->hochladen($this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail(), $gross, 'z2.pdf', DokumentArt::Zeugnis, 'Zeugnis 2', true);
        $bewerbung = $this->bereiteBewerbung($anna);

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($bewerbung));
        self::assertSame([Wartegrund::AnhangZuGross], $this->neu($bewerbung)->getGruende());
        self::assertSame([], $this->mailserver->mails);
    }

    public function testNieDoppeltAbbruchZwischenVersandUndVermerkWirdUnklarUndNieWiederholt(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->mailserver->danachAbbruch = new \RuntimeException('Prozess bricht ab');

        try {
            $this->versand()->verschicken($bewerbung);
            self::fail('Der Abbruch muss durchschlagen.');
        } catch (\RuntimeException $e) {
            self::assertSame('Prozess bricht ab', $e->getMessage());
        }
        self::assertCount(1, $this->mailserver->mails, 'die Mail ging raus');
        $this->em()->clear();
        $gespeichert = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::WirdVerschickt, $gespeichert->getZustand(), 'vor dem Versand vermerkt');
        self::assertNotNull($gespeichert->getVersandVermerktAm());
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getSichtung()->getBewerbungsstand());

        $this->mailserver->danachAbbruch = null;
        // Gleich danach läuft der Versand erneut: nichts geht doppelt raus
        $this->versand()->offeneVerschicken();
        self::assertCount(1, $this->mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::WirdVerschickt, $this->neu($bewerbung)->getZustand());

        // Nach 15 Minuten gilt der Versand als abgebrochen: Er wartet mit Hinweis und wird nie wiederholt
        self::mockTime(new \DateTimeImmutable('2026-12-29 14:16:00', new \DateTimeZone('Europe/Berlin')));
        $this->versand()->offeneVerschicken();
        self::assertCount(1, $this->mailserver->mails);
        $gespeichert = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $gespeichert->getZustand());
        self::assertSame([Wartegrund::VersandUnklar], $gespeichert->getGruende());
        self::assertTrue($gespeichert->istVersandAbgeschlossenOderUnklar());
        self::assertSame(Bewerbungsvorbereitung::VERSCHICKT, self::getContainer()->get(Bewerbungsvorbereitung::class)->sperrgrund($gespeichert->getSichtung()), 'auch neu vorbereiten geht nicht');

        self::mockTime(new \DateTimeImmutable('2026-12-31 10:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->versand()->offeneVerschicken();
        self::assertCount(1, $this->mailserver->mails);
    }

    public function testBrichtDieUebergabeAbWirdSieEinmalWiederholt(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::MailAbgelehnt, true);
        $this->mailserver->scheitertNurSoOft = 1;

        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($bewerbung));

        self::assertSame(2, $this->mailserver->versuche, 'einmal wiederholt');
        self::assertCount(1, $this->mailserver->mails);
        $gespeichert = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $gespeichert->getZustand());
        self::assertCount(1, $gespeichert->getVerschickteMails());
        self::assertSame(Bewerbungsstand::Beworben, $gespeichert->getSichtung()->getBewerbungsstand());
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(1, $this->repository()->vermerkteSeit($konto, new \DateTimeImmutable('2026-12-29 00:00:00'), false), 'die Wiederholung zählt nicht extra für die Tagesgrenze');
    }

    public function testScheitertAuchDieWiederholungIstUnklarUndWirdNichtMehrWiederholt(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::MailAbgelehnt, true);

        self::assertSame(Versandausgang::Unklar, $this->versand()->verschicken($bewerbung));
        self::assertSame(2, $this->mailserver->versuche, 'ein Versuch und genau eine Wiederholung');
        self::assertSame([Wartegrund::VersandUnklar], $this->neu($bewerbung)->getGruende());

        $this->mailserver->scheitertMit = null;
        $this->versand()->offeneVerschicken();
        self::assertSame(2, $this->mailserver->versuche);
        self::assertSame([], $this->mailserver->mails);
        self::assertSame(Bewerbungsstand::Neu, $this->neu($bewerbung)->getSichtung()->getBewerbungsstand());
    }

    public function testScheitertDieWiederholungSchonBeimVerbindenIstSieTrotzdemUnklar(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::MailAbgelehnt, true);
        $this->mailserver->danachScheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::NichtErreichbar, false);

        self::assertSame(Versandausgang::Unklar, $this->versand()->verschicken($bewerbung), 'der erste Versuch kann angekommen sein');
        self::assertSame(2, $this->mailserver->versuche);
        self::assertSame([Wartegrund::VersandUnklar], $this->neu($bewerbung)->getGruende());
    }

    public function testNichtErreichbarGehtZurueckUndBeimNaechstenLaufRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::NichtErreichbar, false);

        self::assertSame(Versandausgang::NichtBegonnen, $this->versand()->verschicken($bewerbung));
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());
        self::assertSame(AutomatischeBewerbungVersand::HINWEIS_NICHT_ERREICHBAR, $this->neu($bewerbung)->getHinweis());

        $this->mailserver->scheitertMit = null;
        // Der nächste Versuch frühestens nach 15 Minuten (#333)
        self::mockTime(self::berlin('2026-12-29 14:15:00'));
        $this->versand()->offeneVerschicken();
        self::assertCount(1, $this->mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($bewerbung)->getZustand());
    }

    public function testAbgelehnteAnmeldungPausiertDenVersandBisZurNeuenTestmail(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $erste = $this->bereiteBewerbung($anna);
        $zweite = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.');
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::AnmeldungAbgelehnt, false);

        $zahlen = $this->allesVerschicken();

        self::assertSame(1, $zahlen[Versandausgang::NichtBegonnen->value], 'nach der ersten Ablehnung pausiert der Versand');
        self::assertSame(1, $zahlen[Versandausgang::Uebersprungen->value]);
        $postfach = $this->em()->getRepository(Postfach::class)->findOneBy([]) ?? self::fail();
        self::assertTrue($postfach->istVersandPausiert());
        self::assertSame(AutomatischeBewerbungVersand::HINWEIS_PAUSIERT, $this->neu($erste)->getHinweis());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($erste)->getZustand());

        // Neue Testmail (Postfach ersetzt): weiter geht's
        $this->mailserver->scheitertMit = null;
        $postfach = $this->em()->getRepository(Postfach::class)->findOneBy([]) ?? self::fail();
        $postfach->ersetzen(self::POSTFACH, $this->verschluesselung()->verschluesseln('neues-app-passwort'), 'smtp.example.org', 465, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        // Die erste versucht der Versand frühestens nach 15 Minuten erneut (#333)
        self::mockTime(self::berlin('2026-12-29 14:15:00'));
        $this->allesVerschicken();
        self::assertCount(2, $this->mailserver->mails);
        self::assertSame('neues-app-passwort', $this->mailserver->mails[0]['passwort']);
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($zweite)->getZustand());
    }

    public function testRuhendeUndNichtFreigegebeneKontenVerschickenNichts(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($this->neu($bewerbung)));
        self::assertSame([], $this->mailserver->mails);
    }

    public function testBefehlVerschicktUndNenntNurZahlen(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna);

        $tester = new CommandTester(new BewerbungenVerschickenCommand($this->versand()));
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertCount(1, $this->mailserver->mails);
        $ausgabe = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('im Probelauf an die eigene Adresse verschickt 1', $ausgabe);
        self::assertStringNotContainsString(self::FIRMA_ADRESSE, $ausgabe);
        self::assertStringNotContainsString(self::POSTFACH, $ausgabe);
    }

    public function testEinGeloeschtesDokumentBleibtImFestgehaltenenLesbar(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf Erika');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->versand()->verschicken($bewerbung);
        $dokumentId = $this->neu($bewerbung)->getVerschickteMails()[0]->getDokumente()[0]['dokument_id'];
        self::assertNotNull($dokumentId);

        self::assertTrue(self::getContainer()->get(Dokumentenablage::class)->loeschen($this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail(), $dokumentId));

        $eintrag = $this->neu($bewerbung)->getVerschickteMails()[0]->getDokumente()[0];
        self::assertNull($eintrag['dokument_id']);
        self::assertSame('Lebenslauf Erika', $this->entschluesselt($eintrag['name']));
    }

    public function testAusschaltenWaehrendDesLaufsStopptDieRestlichenMails(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $erste = $this->bereiteBewerbung($anna);
        $zweite = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.');
        // Während die erste Mail rausgeht, schaltet der Jobsuchende in einer anderen Anfrage auf „Aus“
        $this->mailserver->nachJederMail = function () use ($anna): void {
            $this->em()->getConnection()->executeStatement("UPDATE jobsuchender SET versand = 'aus' WHERE id = ?", [$anna->getId()]);
        };

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertCount(1, $this->mailserver->mails, '„Aus“ wirkt sofort, auch mitten im Lauf');
        self::assertSame(1, $zahlen[Versandausgang::Verschickt->value]);
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($erste)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($zweite)->getZustand());
        self::assertNull($this->neu($zweite)->getVersandVermerktAm());
    }

    public function testUmschaltenVonEchtAufProbelaufWaehrendDesLaufsSchicktNieAnEineFirma(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        // Beide heute mit Wunsch „Bewerben“ versandfertig: Sie warten keinen Abstand ab und kämen im selben Lauf dran (#333)
        $this->bereiteBewerbung($anna, stand: Bewerbungsstand::Interessant, bewerben: true, versandfertigAm: '2026-12-29 13:00:00');
        $zweite = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.', stand: Bewerbungsstand::Interessant, bewerben: true, versandfertigAm: '2026-12-29 13:00:00');
        $this->mailserver->nachJederMail = function () use ($anna): void {
            $this->em()->getConnection()->executeStatement("UPDATE jobsuchender SET versand = 'probelauf' WHERE id = ?", [$anna->getId()]);
        };

        $this->versand()->offeneVerschicken();

        self::assertSame([[self::FIRMA_ADRESSE]], array_map(static fn (array $m): array => self::empfaenger($m['mail']), $this->mailserver->mails), 'nach dem Umschalten geht keine Mail mehr an eine Firma');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($zweite)->getZustand());
        self::assertSame(Bewerbungsstand::Interessant, $this->neu($zweite)->getSichtung()->getBewerbungsstand());

        // Der nächste Lauf schickt sie im Probelauf an die eigene Adresse
        $this->mailserver->nachJederMail = null;
        $this->versand()->offeneVerschicken();
        self::assertSame([self::POSTFACH], self::empfaenger($this->mailserver->mails[1]['mail']));
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($zweite)->getZustand());
    }

    public function testVerwerfenWaehrendDesLaufsHaeltDieBewerbungZurueck(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna);
        $zweite = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.');
        $sichtungId = $zweite->getSichtung()->getId();
        $this->mailserver->nachJederMail = function () use ($sichtungId): void {
            $this->em()->getConnection()->executeStatement("UPDATE sichtung SET bewerbungsstand = 'verworfen' WHERE id = ?", [$sichtungId]);
        };

        $this->versand()->offeneVerschicken();

        self::assertCount(1, $this->mailserver->mails, 'ein mitten im Lauf verworfener Treffer geht nicht mehr raus');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($zweite)->getZustand());
        self::assertSame(Bewerbungsstand::Verworfen, $this->neu($zweite)->getSichtung()->getBewerbungsstand());
        self::assertSame(1, $this->beworbenWechsel(), 'nur die erste steht auf „Beworben“');
    }

    public function testDerVermerkSperrtDasKontoSodassGleichzeitigeLaeufeDieTagesgrenzeNichtUeberschreiten(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $verbindung = $this->em()->getConnection();
        // Ein zweiter Lauf hält gerade das Konto, um zu zählen und zu vermerken
        $parameter = $verbindung->getParams();
        $wert = static fn (string $name): string => \is_scalar($parameter[$name] ?? null) ? (string) $parameter[$name] : '';
        $zweiterLauf = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => $wert('host'), 'port' => (int) $wert('port'), 'user' => $wert('user'), 'password' => $wert('password'), 'dbname' => $wert('dbname')]);
        $zweiterLauf->beginTransaction();
        $zweiterLauf->executeQuery('SELECT id FROM jobsuchender WHERE id = ? FOR UPDATE', [$anna->getId()]);
        $verbindung->executeStatement("SET lock_timeout = '300ms'");

        try {
            $this->versand()->verschicken($bewerbung);
            self::fail('Der Vermerk muss auf die Sperre des Kontos warten.');
        } catch (DriverException $e) {
            // erwartet: gezählt und vermerkt wird erst, wenn der andere Lauf fertig ist
            self::assertSame('55P03', $e->getSQLState(), 'Lock-Timeout');
        } finally {
            $verbindung->executeStatement('RESET lock_timeout');
            $zweiterLauf->rollBack();
            $zweiterLauf->close();
        }

        self::assertSame([], $this->mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());
        self::assertFalse($verbindung->isTransactionActive());

        // Ist das Konto wieder frei, geht sie raus
        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($this->neu($bewerbung)));
    }

    public function testNichtBegonneneVersaendeZaehlenNichtFuerDieTagesgrenze(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        for ($i = 1; $i <= AutomatischeBewerbungVersand::TAGESGRENZE + 1; ++$i) {
            $this->bereiteBewerbung($anna, firma: 'Firma '.$i, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@firma%d.example.', $i));
        }
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::NichtErreichbar, false);

        $zahlen = $this->allesVerschicken();

        self::assertSame(AutomatischeBewerbungVersand::TAGESGRENZE + 1, $zahlen[Versandausgang::NichtBegonnen->value], 'jede wird versucht, keine verbraucht die Tagesgrenze');
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(0, $this->repository()->vermerkteSeit($konto, new \DateTimeImmutable('2026-12-29 00:00:00'), false));

        $this->mailserver->scheitertMit = null;
        // Erneut versucht wird frühestens nach 15 Minuten (#333)
        self::mockTime(self::berlin('2026-12-29 14:15:00'));
        $zahlen = $this->allesVerschicken();
        self::assertSame(AutomatischeBewerbungVersand::TAGESGRENZE, $zahlen[Versandausgang::Verschickt->value]);
    }

    public function testNichtBegonnenesNachholenZaehltWeiterAlsProbelaufNichtAlsEchterVersand(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->allesVerschicken();
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::AnmeldungAbgelehnt, false);

        self::assertSame(Versandausgang::NichtBegonnen, $this->versand()->verschicken($this->neu($bewerbung)));

        $gespeichert = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $gespeichert->getZustand());
        self::assertTrue($gespeichert->istProbelauf());
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $heute = new \DateTimeImmutable('2026-12-29 00:00:00');
        self::assertSame(0, $this->repository()->vermerkteSeit($konto, $heute, false), 'echt ging nichts raus');
        self::assertSame(1, $this->repository()->vermerkteSeit($konto, $heute, true), 'die Mail im Probelauf ging raus');
    }

    public function testNeuVorbereiteteBewerbungAusDemProbelaufZaehltNichtAlsEchterVersand(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->versand()->offeneVerschicken();
        self::assertCount(1, $this->mailserver->mails);

        // Der Jobsuchende bereitet sie am selben Tag neu vor
        $gespeichert = $this->neu($bewerbung);
        $gespeichert->neuAnstossen(new \DateTimeImmutable(self::JETZT));
        $gespeichert->geschrieben(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), 4, 'Bewerbung als PHP-Entwickler (m/w/d)', false, false, new \DateTimeImmutable(self::JETZT));
        $gespeichert->abschliessen([], null, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $heute = new \DateTimeImmutable('2026-12-29 00:00:00');
        self::assertSame(0, $this->repository()->vermerkteSeit($konto, $heute, false), 'zählt nicht als echter Versand');
        self::assertSame(1, $this->repository()->vermerkteSeit($konto, $heute, true));
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());
        self::assertCount(1, $this->neu($bewerbung)->getVerschickteMails(), 'die Mail aus dem Probelauf bleibt festgehalten');
    }

    public function testJedeVerschickteMailBleibtFestgehaltenAuchDieAusDemProbelauf(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->allesVerschicken();

        // Erneut vorbereiten mit neuem Text, danach auf „Echt“ und nachholen
        $neuerText = self::MAILTEXT."\n\nPS: Ich freue mich auf Ihre Antwort.";
        $anschreiben = $this->em()->getRepository(Anschreiben::class)->findOneBy(['sichtung' => $this->neu($bewerbung)->getSichtung()]) ?? self::fail();
        $anschreiben->textAendern($this->verschluesselung()->verschluesseln($neuerText), new \DateTimeImmutable(self::JETZT));
        $gespeichert = $this->em()->find(AutomatischeBewerbung::class, $bewerbung->getId()) ?? self::fail();
        $gespeichert->neuAnstossen(new \DateTimeImmutable(self::JETZT));
        $gespeichert->geschrieben(Bewerbungsvorbereitung::pruefsumme($neuerText), 4, 'Bewerbung als PHP-Entwickler (m/w/d)', false, false, new \DateTimeImmutable(self::JETZT));
        $gespeichert->abschliessen([], null, new \DateTimeImmutable(self::JETZT));
        $gespeichert->getSichtung()->getJobsuchender()->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        self::assertCount(1, $this->neu($bewerbung)->getVerschickteMails(), 'neu vorbereiten löscht nichts');

        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($this->neu($bewerbung)));

        $mails = $this->neu($bewerbung)->getVerschickteMails();
        self::assertCount(2, $mails, 'der echte Versand überschreibt die Mail aus dem Probelauf nicht');
        self::assertTrue($mails[0]->istProbelauf());
        self::assertSame(self::MAILTEXT, $this->entschluesselt($mails[0]->getText()));
        self::assertSame(self::FIRMA_ADRESSE, $this->entschluesselt($mails[0]->getEmpfaenger()));
        self::assertFalse($mails[1]->istProbelauf());
        self::assertSame($neuerText, $this->entschluesselt($mails[1]->getText()));
        self::assertSame(self::FIRMA_ADRESSE, $this->entschluesselt($mails[1]->getEmpfaenger()));
    }

    public function testImProbelaufBearbeiteteBewerbungZaehltNichtZuDenNachzuholendenUndWartet(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bleibt = $this->bereiteBewerbung($anna);
        $bearbeitet = $this->bereiteBewerbung($anna, firma: 'Andere AG', titel: 'PHP-Entwickler', beschreibung: 'Bitte senden Sie Ihre Bewerbung an karriere@andere-ag.example.');
        $this->allesVerschicken();
        self::assertCount(2, $this->mailserver->mails);

        // Im Probelauf bearbeitet der Jobsuchende das Anschreiben
        $anschreiben = $this->em()->getRepository(Anschreiben::class)->findOneBy(['sichtung' => $this->neu($bearbeitet)->getSichtung()]) ?? self::fail();
        $anschreiben->textAendern($this->verschluesselung()->verschluesseln(self::MAILTEXT."\n\nPS: Ich freue mich auf Ihre Antwort."), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(1, $this->versand()->nachzuholende($konto), 'die bearbeitete wird nicht nachgeholt');
        self::assertSame(1, $this->versand()->imProbelaufBearbeitete($konto));

        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $zahlen = $this->allesVerschicken();

        self::assertSame(1, $zahlen[Versandausgang::Verschickt->value]);
        self::assertSame(1, $zahlen[Versandausgang::Wartet->value]);
        self::assertCount(3, $this->mailserver->mails);
        self::assertSame([self::FIRMA_ADRESSE], self::empfaenger($this->mailserver->mails[2]['mail']));
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($bleibt)->getZustand());
        self::assertSame([Wartegrund::EigenesAnschreiben], $this->neu($bearbeitet)->getGruende());
        self::assertSame(Bewerbungsstand::Neu, $this->neu($bearbeitet)->getSichtung()->getBewerbungsstand());
    }

    public function testEinUnklarerEchterVersandSperrtDieFirmaFuer90Tage(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $unklar = $this->bereiteBewerbung($anna);
        $zweite = $this->bereiteBewerbung($anna, titel: 'Backend-Entwickler (m/w/d)');
        // Die erste scheitert beim Übergeben: Ob sie ankam, ist unklar, der Treffer bleibt auf „Neu“
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::MailAbgelehnt, true);

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertSame(1, $zahlen[Versandausgang::Unklar->value]);
        self::assertSame(1, $zahlen[Versandausgang::Wartet->value], 'die zweite an dieselbe Firma geht nicht raus');
        self::assertSame([Wartegrund::VersandUnklar], $this->neu($unklar)->getGruende());
        self::assertSame(Bewerbungsstand::Neu, $this->neu($unklar)->getSichtung()->getBewerbungsstand());
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $this->neu($zweite)->getGruende());

        // Auch im nächsten Lauf nicht, wenn der Mailserver wieder annimmt
        $this->mailserver->scheitertMit = null;
        $this->versand()->offeneVerschicken();
        self::assertSame([], $this->mailserver->mails);
    }

    public function testEinLaufenderEchterVersandSperrtDieFirma(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $laeuft = $this->bereiteBewerbung($anna);
        $zweite = $this->bereiteBewerbung($anna, titel: 'Backend-Entwickler (m/w/d)');
        // Ein anderer Lauf hat die erste gerade vermerkt und schickt sie
        self::assertTrue($this->repository()->versandVermerken($laeuft, AutomatischeBewerbungZustand::Bereit, false, new \DateTimeImmutable(self::JETZT)));

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($this->neu($zweite)));

        self::assertSame([], $this->mailserver->mails);
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $this->neu($zweite)->getGruende());
    }

    public function testDieLetztePruefungUnterDerSperrePrueftDieFirmaErneut(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $andere = $this->bereiteBewerbung($anna);
        $bewerbung = $this->bereiteBewerbung($anna, titel: 'Backend-Entwickler (m/w/d)');
        $andereId = $andere->getId();
        // Nach der ersten Prüfung, aber vor dem Vermerk, vermerkt ein gleichzeitiger Lauf die andere an dieselbe Firma
        $aufloesung = self::getContainer()->get(Namensaufloesung::class);
        self::assertInstanceOf(NamensaufloesungAttrappe::class, $aufloesung);
        $aufloesung->beiAufloesung = function () use ($andereId): void {
            $this->em()->getConnection()->executeStatement(
                "UPDATE automatische_bewerbung SET zustand = 'wird_verschickt', versand_vermerkt_am = ?, probelauf = false WHERE id = ?",
                [self::JETZT, $andereId],
            );
        };

        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($bewerbung));

        self::assertSame([], $this->mailserver->mails, 'zwei gleichzeitige Läufe schicken nicht zweimal an dieselbe Firma');
        self::assertNull($this->neu($bewerbung)->getVersandVermerktAm());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());
    }

    public function testEineUngueltigeBewerbungsadresseWartetUndHaeltDenLaufNichtAuf(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        // Das Muster der Adresssuche erkennt sie, als Empfänger einer Mail ist sie aber nicht gültig (RFC 5322)
        $ungueltig = $this->bereiteBewerbung($anna, firma: 'Erste GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an max..muster@erste.example.');
        $gueltig = $this->bereiteBewerbung($anna);

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertSame(1, $zahlen[Versandausgang::Wartet->value]);
        self::assertSame(1, $zahlen[Versandausgang::Verschickt->value]);
        self::assertSame([Wartegrund::BewerbungsadresseUngueltig], $this->neu($ungueltig)->getGruende());
        self::assertNull($this->neu($ungueltig)->getVersandVermerktAm(), 'vor dem Vermerk erkannt');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($gueltig)->getZustand());
        self::assertSame([[self::FIRMA_ADRESSE]], array_map(static fn (array $m): array => self::empfaenger($m['mail']), $this->mailserver->mails));
    }

    public function testImProbelaufWartetEineUngueltigeBewerbungsadresseEbenso(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $ungueltig = $this->bereiteBewerbung($anna, beschreibung: 'Bitte senden Sie Ihre Bewerbung an .max@muster-gmbh.example.');

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($ungueltig));
        self::assertSame([Wartegrund::BewerbungsadresseUngueltig], $this->neu($ungueltig)->getGruende());
        self::assertSame([], $this->mailserver->mails);
    }

    public function testLehntDerMailserverDieAdresseVorDemVersandAbWartetSieOhneUnklar(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->mailserver->adresseAbgelehnt = true;

        self::assertSame(Versandausgang::Wartet, $this->versand()->verschicken($bewerbung));

        $gespeichert = $this->neu($bewerbung);
        self::assertSame([Wartegrund::BewerbungsadresseUngueltig], $gespeichert->getGruende());
        self::assertNull($gespeichert->getVersandVermerktAm(), 'es ging sicher nichts raus, der Vermerk zählt nicht');
        self::assertFalse($gespeichert->istVersandAbgeschlossenOderUnklar());
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getSichtung()->getBewerbungsstand());
    }

    public function testEinFehlerBeiEinerBewerbungBeendetDenLaufNicht(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $erste = $this->bereiteBewerbung($anna, firma: 'Erste GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@erste.example.');
        $zweite = $this->bereiteBewerbung($anna);
        $aufloesung = self::getContainer()->get(Namensaufloesung::class);
        self::assertInstanceOf(NamensaufloesungAttrappe::class, $aufloesung);
        $aufrufe = 0;
        $aufloesung->beiAufloesung = static function () use (&$aufrufe): void {
            if (1 === ++$aufrufe) {
                throw new \RuntimeException('unerwartet');
            }
        };

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertSame(1, $zahlen[Versandausgang::Fehler->value]);
        self::assertSame(1, $zahlen[Versandausgang::Verschickt->value], 'die nächste Bewerbung geht trotzdem raus');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($erste)->getZustand(), 'vor dem Vermerk: der nächste Lauf versucht sie erneut');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($zweite)->getZustand());
    }

    public function testBefehlMeldetFehlerMitExitCode(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna);
        $aufloesung = self::getContainer()->get(Namensaufloesung::class);
        self::assertInstanceOf(NamensaufloesungAttrappe::class, $aufloesung);
        $aufloesung->beiAufloesung = static function (): void {
            throw new \RuntimeException('unerwartet');
        };

        $tester = new CommandTester(new BewerbungenVerschickenCommand($this->versand()));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Fehler', $tester->getDisplay());
    }

    public function testNachzuholendeZaehltJeFirmaHoechstensEine(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna);
        $this->bereiteBewerbung($anna, titel: 'Backend-Entwickler (m/w/d)');
        $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.');
        $this->bereiteBewerbung($anna, firma: 'Dritte GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@dritte.example.');
        $this->allesVerschicken();
        self::assertCount(4, $this->mailserver->mails);
        // Nach dem Probelauf bewirbt sich der Jobsuchende von Hand bei der Dritten GmbH
        $frueher = $this->treffer($anna, 'Dritte GmbH', 'Frontend-Entwickler', self::BESCHREIBUNG);
        $frueher->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(2, $this->versand()->nachzuholende($konto), 'je Firma eine, keine an eine Firma aus den letzten 90 Tagen');

        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $zahlen = $this->allesVerschicken();
        self::assertSame(2, $zahlen[Versandausgang::Verschickt->value], 'so viele, wie die Rückfrage nennt');
    }

    public function testDieTagesgrenzeGiltJeKalendertagInBerlinEgalInWelcherZeitzonePhpLaeuft(): void
    {
        $vorher = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            // 07:30 in Berlin ist 06:30 UTC; Vermerke von 00:30 in Berlin (23:30 UTC am Vortag) zählen für heute
            $anna = $this->konto(Versandmodus::Echt);
            $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
            $kurzNachMitternacht = (new \DateTimeImmutable('2026-12-30 00:30:00', new \DateTimeZone('Europe/Berlin')))->setTimezone(new \DateTimeZone('UTC'));
            for ($i = 1; $i <= 2; ++$i) {
                $frueher = $this->bereiteBewerbung($anna, firma: 'Frueher '.$i, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@frueher%d.example.', $i));
                self::assertTrue($this->repository()->versandVermerken($frueher, AutomatischeBewerbungZustand::Bereit, false, $kurzNachMitternacht));
            }
            for ($i = 1; $i <= AutomatischeBewerbungVersand::TAGESGRENZE; ++$i) {
                $this->bereiteBewerbung($anna, firma: 'Firma '.$i, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@firma%d.example.', $i));
            }
            self::mockTime((new \DateTimeImmutable('2026-12-30 07:30:00', new \DateTimeZone('Europe/Berlin')))->setTimezone(new \DateTimeZone('UTC')));

            $zahlen = $this->allesVerschicken();

            self::assertSame(AutomatischeBewerbungVersand::TAGESGRENZE - 2, $zahlen[Versandausgang::Verschickt->value]);
            self::assertCount(AutomatischeBewerbungVersand::TAGESGRENZE - 2, $this->mailserver->mails);
        } finally {
            date_default_timezone_set($vorher);
        }
    }

    public function testDieTagesgrenzeStelltDerJobsuchendeEin(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $anna->bewerbungsgrenzenAendern(75, 2);
        $this->em()->flush();
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        for ($i = 1; $i <= 3; ++$i) {
            $this->bereiteBewerbung($anna, firma: 'Firma '.$i, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@firma%d.example.', $i));
        }

        $zahlen = $this->allesVerschicken();

        self::assertSame(2, $zahlen[Versandausgang::Verschickt->value]);
        self::assertCount(2, $this->mailserver->mails);
    }

    public function testAusDemProbelaufWirdImRahmenDerEingestelltenTagesgrenzeNachgeholt(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $anna->bewerbungsgrenzenAendern(75, 3);
        $this->em()->flush();
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        for ($i = 1; $i <= 3; ++$i) {
            $this->bereiteBewerbung($anna, firma: 'Firma '.$i, beschreibung: \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@firma%d.example.', $i));
        }
        $this->allesVerschicken();
        self::assertCount(3, $this->mailserver->mails, 'alle drei im Probelauf');

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->bewerbungsgrenzenAendern(75, 2);
        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::assertSame(2, $this->allesVerschicken()[Versandausgang::Verschickt->value]);
        self::assertSame(0, $this->allesVerschicken()[Versandausgang::Verschickt->value], 'der dritte folgt erst am nächsten Tag');
        self::assertCount(5, $this->mailserver->mails);
    }

    public function testVerschicktWirdNurVon7Bis22UhrInBerlin(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $zweite = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.');
        $berlin = new \DateTimeZone('Europe/Berlin');

        self::mockTime(new \DateTimeImmutable('2026-12-30 06:59:59', $berlin));
        $this->allesVerschicken();
        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($this->neu($bewerbung)), 'auch einzeln nicht vor 7 Uhr');
        self::assertSame([], $this->mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());

        // Die erste Mail des Tages frühestens ab dem Beginn zwischen 7:01 und 7:15 (#333)
        self::mockTime(new \DateTimeImmutable('2026-12-30 07:00:00', $berlin));
        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($this->neu($bewerbung)), 'der Beginn ist hier 7:01');
        self::mockTime(new \DateTimeImmutable('2026-12-30 07:01:00', $berlin));
        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($this->neu($bewerbung)));

        self::mockTime(new \DateTimeImmutable('2026-12-30 22:00:00', $berlin));
        $this->allesVerschicken();
        self::assertCount(1, $this->mailserver->mails, 'ab 22 Uhr nicht mehr');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($zweite)->getZustand());

        self::mockTime(new \DateTimeImmutable('2026-12-30 21:59:59', $berlin));
        $this->allesVerschicken();
        self::assertCount(2, $this->mailserver->mails);
    }

    public function testDieRueckfrageNenntVersandfertigeDieNochNichtImProbelaufGingenGesondert(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna);
        $this->allesVerschicken();
        self::assertCount(1, $this->mailserver->mails);
        // Danach vorbereitet, aber noch nicht an die eigene Adresse verschickt
        $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.');
        $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', titel: 'Backend-Entwickler (m/w/d)', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@zweite.example.');
        $this->bereiteBewerbung($anna, firma: 'Muster GmbH', titel: 'Backend-Entwickler (m/w/d)');
        $this->bereiteBewerbung($anna, firma: 'Dritte GmbH', beschreibung: 'Wir suchen eine PHP-Entwicklerin.');
        $verworfen = $this->bereiteBewerbung($anna, firma: 'Vierte GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@vierte.example.');
        $this->neu($verworfen)->getSichtung()->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::JETZT), 'passt nicht');
        $this->em()->flush();

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(1, $this->versand()->nachzuholende($konto));
        self::assertSame(1, $this->versand()->versandfertigeNieImProbelauf($konto), 'je Firma eine, keine an eine Firma, die schon nachgeholt wird, keine ohne erkannte Adresse, keine verworfene');

        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $zahlen = $this->allesVerschicken();
        self::assertSame(2, $zahlen[Versandausgang::Verschickt->value], 'so viele, wie die Rückfrage zusammen nennt');
    }

    /**
     * #333, Regeln 1, 2 und 4: Über Nacht Fertiges geht einzeln raus, die erste zwischen 7:01 und 7:15, jede weitere 3
     * bis 12 Minuten nach der vorigen (plus höchstens eine Minute bis zur nächsten Prüfung), auch nach „Bewerben“.
     */
    public function testFuenfUeberNachtVersandfertigeGehenEinzelnMitAbstandRausAuchNachBewerben(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbungen = [];
        foreach (['Erste', 'Zweite', 'Dritte', 'Vierte', 'Fünfte'] as $i => $name) {
            $bewerbungen[] = $this->bereiteBewerbung($anna, firma: $name.' GmbH', stand: Bewerbungsstand::Interessant, bewerben: true, versandfertigAm: \sprintf('2026-12-30 22:%d0:00', $i + 1));
        }
        // Beginn 7:07:30, dann 3:00, 12:00, 5:10 und 7:00 Minuten Abstand
        $this->zufall->werte = [7 * 60 + 30, 3 * 60, 12 * 60, 5 * 60 + 10, 7 * 60];

        $gesendet = $this->jedeMinutePruefen('2026-12-31 06:58:00', '2026-12-31 08:00:00');

        self::assertSame(['07:08', '07:11', '07:23', '07:29', '07:36'], array_map(static fn (\DateTimeImmutable $am): string => $am->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('H:i'), $gesendet));
        self::assertGreaterThanOrEqual(self::berlin('2026-12-31 07:01:00'), $gesendet[0]);
        self::assertLessThanOrEqual(self::berlin('2026-12-31 07:16:00'), $gesendet[0]);
        for ($i = 1; $i < \count($gesendet); ++$i) {
            $abstand = $gesendet[$i]->getTimestamp() - $gesendet[$i - 1]->getTimestamp();
            self::assertGreaterThanOrEqual(3 * 60, $abstand);
            self::assertLessThanOrEqual(13 * 60, $abstand, 'höchstens 12 Minuten plus eine bis zur nächsten Prüfung');
        }
        foreach ($bewerbungen as $bewerbung) {
            self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($bewerbung)->getZustand());
        }
    }

    /**
     * #333: Der Beginn steht je Konto und Tag einmal fest und wird nicht bei jeder Prüfung neu gewürfelt; am nächsten Tag
     * gilt ein neuer.
     */
    public function testDerBeginnWirdJeKontoUndTagEinmalFestgelegt(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna, versandfertigAm: '2026-12-30 21:00:00');
        $this->zufall->werte = [14 * 60, 3 * 60, 60];

        $this->jedeMinutePruefen('2026-12-31 07:00:00', '2026-12-31 07:13:00');

        self::assertSame([], $this->mailserver->mails, 'vor dem Beginn um 7:14 geht nichts raus');
        self::assertCount(1, $this->zufall->aufrufe, 'einmal gewürfelt, nicht bei jeder Prüfung');
        self::assertEquals(self::berlin('2026-12-31 07:14:00'), $this->kontoNeu($anna)->getVersandbeginn());

        $this->jedeMinutePruefen('2026-12-31 07:14:00', '2026-12-31 07:14:00');
        self::assertCount(1, $this->mailserver->mails);

        $this->bereiteBewerbung($anna, firma: 'Andere AG', versandfertigAm: '2026-12-31 23:00:00');
        $this->jedeMinutePruefen('2027-01-01 07:00:00', '2027-01-01 07:01:00');
        self::assertEquals(self::berlin('2027-01-01 07:01:00'), $this->kontoNeu($anna)->getVersandbeginn(), 'am nächsten Tag neu gewürfelt');
        self::assertCount(2, $this->mailserver->mails);
    }

    /**
     * #333, Regel 3 (E2): Wird ein Treffer mit Wunsch „Bewerben“ (#344; bis dahin „Interessant“) tagsüber versandfertig, geht er bei der nächsten Prüfung raus,
     * auch wenn der Abstand noch läuft; eine neue Bewerbung ohne eigenes Zutun wartet ihn ab.
     */
    public function testBewerbenTagsueberGehtTrotzLaufendemAbstandRausNeueOhneZutunWartet(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna, firma: 'Erste GmbH', versandfertigAm: '2026-12-31 09:00:00');
        $this->zufall->werte = [60, 12 * 60, 12 * 60, 12 * 60];
        $this->jedeMinutePruefen('2026-12-31 10:00:00', '2026-12-31 10:00:00');
        self::assertCount(1, $this->mailserver->mails);
        self::assertEquals(self::berlin('2026-12-31 10:12:00'), $this->kontoNeu($anna)->getNaechsterVersandAb());

        $neu = $this->bereiteBewerbung($anna, firma: 'Neue GmbH', versandfertigAm: '2026-12-31 10:01:00');
        $interessant = $this->bereiteBewerbung($anna, firma: 'Interessante GmbH', stand: Bewerbungsstand::Interessant, bewerben: true, versandfertigAm: '2026-12-31 10:01:00');
        $gesendet = $this->jedeMinutePruefen('2026-12-31 10:02:00', '2026-12-31 10:11:00');

        self::assertCount(1, $gesendet, 'nur „Bewerben“ geht vor Ablauf des Abstands raus');
        self::assertEquals(self::berlin('2026-12-31 10:02:00'), $gesendet[0]);
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($interessant)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($neu)->getZustand(), 'die neue wartet den Abstand ab');

        // Auch „Bewerben“ setzt den Abstand neu: 10:02 + 12 Minuten
        $gesendet = $this->jedeMinutePruefen('2026-12-31 10:12:00', '2026-12-31 10:20:00');
        self::assertEquals([self::berlin('2026-12-31 10:14:00')], $gesendet);
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($neu)->getZustand());
    }

    /**
     * #333, Regel 3 (E2): Mehrere selbst angestoßene gehen dicht hintereinander raus, im selben Durchgang.
     */
    public function testMehrereMitWunschGehenDichtHintereinanderRaus(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna, firma: 'Erste GmbH', stand: Bewerbungsstand::Interessant, bewerben: true, versandfertigAm: '2026-12-29 13:50:00');
        $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', stand: Bewerbungsstand::Interessant, bewerben: true, versandfertigAm: '2026-12-29 13:55:00');

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertSame(2, $zahlen[Versandausgang::ProbelaufVerschickt->value]);
    }

    /**
     * #333, Regel 3 (E2): Eine mit „Abschicken“ freigegebene Bewerbung geht bei der nächsten Prüfung raus, auch wenn der
     * Abstand noch läuft. Außerhalb der Versandzeiten freigegeben, geht sie am Morgen mit Abstand.
     */
    public function testAbschickenGehtTrotzLaufendemAbstandRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna, firma: 'Erste GmbH', versandfertigAm: '2026-12-31 09:00:00');
        $this->zufall->werte = [60, 12 * 60];
        $this->jedeMinutePruefen('2026-12-31 10:00:00', '2026-12-31 10:00:00');
        self::assertCount(1, $this->mailserver->mails);

        $wartend = $this->bereiteBewerbung($anna, firma: 'Zweite GmbH', versandfertigAm: '2026-12-31 10:01:00');
        $wartend = $this->neu($wartend);
        $wartend->vorDemVersandWarten(Wartegrund::PruefungNichtBestanden, self::berlin('2026-12-31 10:01:00'));
        $wartend->freigeben(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), self::berlin('2026-12-31 10:02:30'));
        $this->em()->flush();

        $gesendet = $this->jedeMinutePruefen('2026-12-31 10:03:00', '2026-12-31 10:03:00');

        self::assertEquals([self::berlin('2026-12-31 10:03:00')], $gesendet);
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($wartend)->getZustand());
    }

    public function testNachtsFreigegebenGehtMorgensMitAbstand(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->bereiteBewerbung($anna, firma: 'Erste GmbH', versandfertigAm: '2026-12-30 23:00:00');
        $freigegeben = $this->neu($this->bereiteBewerbung($anna, firma: 'Zweite GmbH', stand: Bewerbungsstand::Interessant, bewerben: true, versandfertigAm: '2026-12-30 23:00:00'));
        $freigegeben->vorDemVersandWarten(Wartegrund::PruefungNichtBestanden, self::berlin('2026-12-30 23:00:00'));
        $freigegeben->freigeben(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), self::berlin('2026-12-31 06:30:00'));
        $this->em()->flush();
        $this->zufall->werte = [60, 5 * 60];

        $gesendet = $this->jedeMinutePruefen('2026-12-31 07:00:00', '2026-12-31 07:10:00');

        self::assertEquals([self::berlin('2026-12-31 07:01:00'), self::berlin('2026-12-31 07:06:00')], $gesendet, 'vor 7 Uhr freigegeben: mit Abstand wie Liegengebliebenes');
    }

    /**
     * #333: Der Abstand wird unter der Sperre in vermerken() geprüft. Vermerkt ein gleichzeitiger Lauf nach der ersten
     * Prüfung eine Mail und setzt den Abstand, geht diese nicht mehr raus.
     */
    public function testZweiGleichzeitigeLaeufeUmgehenDenAbstandNicht(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $annaId = $anna->getId();
        $aufloesung = self::getContainer()->get(Namensaufloesung::class);
        self::assertInstanceOf(NamensaufloesungAttrappe::class, $aufloesung);
        $aufloesung->beiAufloesung = function () use ($annaId): void {
            $this->em()->getConnection()->executeStatement('UPDATE jobsuchender SET naechster_versand_ab = ? WHERE id = ?', ['2026-12-29 14:05:00', $annaId]);
        };

        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($bewerbung));

        self::assertSame([], $this->mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());
        self::assertNull($this->neu($bewerbung)->getVersandVermerktAm());
    }

    public function testDerVermerkSetztDenAbstandAmKonto(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $this->zufall->werte = [60, 7 * 60 + 11];

        self::assertSame(Versandausgang::ProbelaufVerschickt, $this->versand()->verschicken($this->bereiteBewerbung($anna)));

        self::assertEquals(self::berlin('2026-12-29 14:07:11'), $this->kontoNeu($anna)->getNaechsterVersandAb());
        self::assertEquals(self::berlin('2026-12-29 07:01:00'), $this->kontoNeu($anna)->getVersandbeginn());
    }

    /**
     * #333: Muss die erste in der Reihe warten, kommt im selben Durchgang die nächste dran; Warten verbraucht keinen
     * Abstand.
     */
    public function testWartetDieErsteKommtImSelbenDurchgangDieNaechsteDran(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $ohneAdresse = $this->bereiteBewerbung($anna, firma: 'Ohne GmbH', stand: Bewerbungsstand::Interessant, bewerben: true, beschreibung: 'Bewirb dich über unser Portal.');
        // Schon eine Bewerbung an die Firma in 90 Tagen
        $beworben = $this->treffer($anna, 'Neunzig GmbH', 'Früher', self::BESCHREIBUNG);
        $beworben->standWechseln(Bewerbungsstand::Beworben, self::berlin('2026-12-01 10:00:00'));
        $this->em()->flush();
        $firmaSchon = $this->bereiteBewerbung($anna, firma: 'Neunzig GmbH', stand: Bewerbungsstand::Interessant, bewerben: true);
        $naechste = $this->bereiteBewerbung($anna, firma: 'Dritte GmbH');
        $danach = $this->bereiteBewerbung($anna, firma: 'Vierte GmbH');

        $zahlen = $this->versand()->offeneVerschicken();

        self::assertSame(2, $zahlen[Versandausgang::Wartet->value]);
        self::assertSame(1, $zahlen[Versandausgang::Verschickt->value]);
        self::assertSame([Wartegrund::KeineBewerbungsadresse], $this->neu($ohneAdresse)->getGruende());
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $this->neu($firmaSchon)->getGruende());
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($naechste)->getZustand(), 'kein Abstand nach den wartenden');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($danach)->getZustand(), 'nach der verschickten wartet die nächste den Abstand ab');
    }

    /**
     * #333: Ist der Mailserver nicht erreichbar, versucht der Versand dieselbe Bewerbung frühestens nach 15 Minuten
     * erneut, nicht bei jeder Prüfung.
     */
    public function testNichtErreichbarerMailserverWirdFruehestensNach15MinutenErneutVersucht(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::NichtErreichbar, false);
        $this->mailserver->scheitertNurSoOft = 1;

        $this->jedeMinutePruefen('2026-12-29 14:00:00', '2026-12-29 14:14:00');
        self::assertSame(1, $this->mailserver->versuche, 'kein neuer Versuch jede Minute');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());

        $this->jedeMinutePruefen('2026-12-29 14:15:00', '2026-12-29 14:15:00');
        self::assertSame(2, $this->mailserver->versuche);
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($bewerbung)->getZustand());
    }

    /**
     * #333, Kriterium 7: Lässt sich der Anhang gerade nicht bilden (qpdf gestört), versucht der Versand dieselbe
     * Bewerbung frühestens nach 15 Minuten erneut, nicht bei jeder Prüfung.
     */
    public function testGestoertesQpdfWirdFruehestensNach15MinutenErneutVersucht(): void
    {
        $verzeichnis = sys_get_temp_dir().'/qpdf-ersatz-'.bin2hex(random_bytes(6));
        mkdir($verzeichnis);
        $aufrufe = $verzeichnis.'/aufrufe';
        $programm = $verzeichnis.'/qpdf';
        // Beim ersten Aufruf „nicht ausführbar“ (QpdfGescheitert), danach das echte qpdf
        file_put_contents($programm, \sprintf("#!/bin/sh\necho x >> %1\$s\nif [ \"$(wc -l < %1\$s)\" -eq 1 ]; then exit 127; fi\nexec qpdf \"\$@\"\n", escapeshellarg($aufrufe)));
        chmod($programm, 0o700);
        self::getContainer()->set(Qpdf::class, new Qpdf($programm));
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);

        try {
            self::assertSame([], $this->jedeMinutePruefen('2026-12-29 14:00:00', '2026-12-29 14:14:00'));
            self::assertSame(1, \count((array) file($aufrufe)), 'kein neuer Versuch jede Minute');
            self::assertSame(0, $this->mailserver->versuche);
            self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($bewerbung)->getZustand());
            self::assertEquals(self::berlin('2026-12-29 14:15:00'), $this->neu($bewerbung)->getNaechsterVersuchAb());
            self::assertStringContainsString('Der Anhang ließ sich gerade nicht bilden', (string) $this->neu($bewerbung)->getHinweis());

            self::assertEquals([self::berlin('2026-12-29 14:15:00')], $this->jedeMinutePruefen('2026-12-29 14:15:00', '2026-12-29 14:15:00'));
            self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $this->neu($bewerbung)->getZustand());
        } finally {
            (new Filesystem())->remove($verzeichnis);
        }
    }

    /**
     * #333: Ging nichts raus (Mailserver nicht erreichbar), verbraucht das keinen Abstand: Der Abstand von vor dem
     * Vermerk gilt wieder.
     */
    public function testNichtBegonnenerVersandNimmtDenAbstandZurueck(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->em()->getConnection()->executeStatement('UPDATE jobsuchender SET naechster_versand_ab = ? WHERE id = ?', [self::berlin('2026-12-29 13:50:00')->format('Y-m-d H:i:s'), $anna->getId()]);
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::NichtErreichbar, false);

        self::assertSame(Versandausgang::NichtBegonnen, $this->versand()->verschicken($this->neu($bewerbung)));

        self::assertSame(1, $this->mailserver->versuche);
        self::assertEquals(self::berlin('2026-12-29 13:50:00'), $this->kontoNeu($anna)->getNaechsterVersandAb());
    }

    /**
     * #333: Hat ein gleichzeitiger Lauf seit dem Vermerk eine Mail verschickt und den Abstand neu gesetzt, bleibt dessen
     * Abstand, auch wenn dieser Versand nicht begann.
     */
    public function testNichtBegonnenerVersandLaesstDenAbstandEinesGleichzeitigenLaufs(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $annaId = $anna->getId();
        $this->mailserver->scheitertMit = new BewerbungsmailGescheitert(PostfachFehlergrund::NichtErreichbar, false);
        $this->mailserver->vorJedemVersuch = function () use ($annaId): void {
            $this->em()->getConnection()->executeStatement('UPDATE jobsuchender SET naechster_versand_ab = ? WHERE id = ?', [self::berlin('2026-12-29 14:09:00')->format('Y-m-d H:i:s'), $annaId]);
        };

        self::assertSame(Versandausgang::NichtBegonnen, $this->versand()->verschicken($this->neu($bewerbung)));

        self::assertEquals(self::berlin('2026-12-29 14:09:00'), $this->kontoNeu($anna)->getNaechsterVersandAb());
    }

    public function testOhneOeffentlicheIpDesMailserversFruehestensNach15MinutenErneut(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->dokument($anna, DokumentArt::Lebenslauf, 'Lebenslauf');
        $bewerbung = $this->bereiteBewerbung($anna);
        $this->em()->getConnection()->executeStatement("UPDATE postfach SET server = 'unbekannt.example.org'");

        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($this->neu($bewerbung)));
        self::assertEquals(self::berlin('2026-12-29 14:15:00'), $this->neu($bewerbung)->getNaechsterVersuchAb());
        self::assertSame(AutomatischeBewerbungVersand::HINWEIS_NICHT_ERREICHBAR, $this->neu($bewerbung)->getHinweis());
    }

    /**
     * Verschickt alles, was dran ist, ohne den Abstand zwischen zwei Mails abzuwarten (#333): wie mehrere Prüfungen
     * hintereinander, zwischen denen der Abstand jeweils abgelaufen ist. Für Tests, in denen es um anderes geht; Beginn
     * und Abstand prüfen eigene Tests. Gezählt wird wie bei einem Lauf; übersprungen sind die, die am Ende noch übrig
     * sind.
     *
     * @return array<string, int>
     */
    private function allesVerschicken(): array
    {
        $summe = null;
        do {
            $this->em()->getConnection()->executeStatement('UPDATE jobsuchender SET naechster_versand_ab = NULL');
            $this->em()->clear();
            $zahlen = $this->versand()->offeneVerschicken();
            $vermerkt = $zahlen[Versandausgang::Verschickt->value] + $zahlen[Versandausgang::ProbelaufVerschickt->value] + $zahlen[Versandausgang::Unklar->value];
            if (null === $summe) {
                $summe = $zahlen;
            } else {
                foreach ($zahlen as $ausgang => $anzahl) {
                    $summe[$ausgang] = Versandausgang::Uebersprungen->value === $ausgang ? $anzahl : $summe[$ausgang] + $anzahl;
                }
            }
        } while ($vermerkt > 0);

        return $summe;
    }

    /**
     * Prüft jede volle Minute von $von bis $bis (Europe/Berlin), wie die Message `BewerbungenVerschicken`, und gibt die
     * Zeitpunkte der neu vermerkten Versände zurück.
     *
     * @return list<\DateTimeImmutable>
     */
    private function jedeMinutePruefen(string $von, string $bis): array
    {
        $gesendet = [];
        for ($jetzt = self::berlin($von); $jetzt <= self::berlin($bis); $jetzt = $jetzt->modify('+1 minute')) {
            self::mockTime($jetzt);
            $vorher = $this->mailserver->mails;
            $this->versand()->verschickenWasDranIst();
            $this->em()->clear();
            foreach (\array_slice($this->mailserver->mails, \count($vorher)) as $mail) {
                $gesendet[] = $jetzt;
            }
        }

        return $gesendet;
    }

    private function kontoNeu(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();

        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
    }

    private static function berlin(string $zeit): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private function versand(): AutomatischeBewerbungVersand
    {
        return self::getContainer()->get(AutomatischeBewerbungVersand::class);
    }

    private function konto(Versandmodus $versand): Jobsuchender
    {
        $anna = $this->jobsuchendenAnlegen(self::POSTFACH);
        $anna->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-28 10:00:00'));
        $anna->versandSchalten($versand, new \DateTimeImmutable('2026-12-28 10:00:00'));
        $this->em()->persist(new Postfach($anna, self::POSTFACH, $this->verschluesselung()->verschluesseln('geheimes-app-passwort'), 'smtp.example.org', 465, new \DateTimeImmutable('2026-12-28 10:00:00')));
        $this->em()->flush();

        return $anna;
    }

    private function treffer(Jobsuchender $jobsuchender, string $firma, string $titel, string $beschreibung): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle($firma, $titel, $am);
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($konto, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * Eine geprüfte, versandfertige Bewerbung wie nach der Vorbereitung (#302): Text im Anschreiben, Prüfsumme passt.
     */
    private function bereiteBewerbung(
        Jobsuchender $jobsuchender,
        string $firma = 'Muster GmbH',
        string $titel = 'PHP-Entwickler (m/w/d)',
        string $beschreibung = self::BESCHREIBUNG,
        Bewerbungsstand $stand = Bewerbungsstand::Neu,
        string $versandfertigAm = '2026-12-20 10:00:00',
        bool $bewerben = false,
    ): AutomatischeBewerbung {
        $sichtung = $this->treffer($jobsuchender, $firma, $titel, $beschreibung);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable('2026-12-02 10:00:00'));
        }
        if ($bewerben) {
            $sichtung->bewerbenWuenschen(new \DateTimeImmutable('2026-12-02 10:00:00'));
        }
        $am = new \DateTimeImmutable('2026-12-20 10:00:00');
        $anschreiben = new Anschreiben($sichtung, $am);
        $anschreiben->textAendern($this->verschluesselung()->verschluesseln(self::MAILTEXT), $am);
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        $bewerbung->geschrieben(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), 4, 'Bewerbung als '.$titel, false, false, $am);
        $bewerbung->abschliessen([], null, self::berlin($versandfertigAm));
        $this->em()->persist($anschreiben);
        $this->em()->persist($bewerbung);
        $this->em()->flush();

        return $bewerbung;
    }

    private function dokument(Jobsuchender $jobsuchender, DokumentArt $art, string $titel, bool $standard = true): void
    {
        self::getContainer()->get(Dokumentenablage::class)->hochladen(
            $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail(),
            $this->pdf(),
            $titel.'.pdf',
            $art,
            $titel,
            $standard,
        );
    }

    private function pdf(): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/mappe/lebenslauf-1.7.pdf');
    }

    private function neu(AutomatischeBewerbung $bewerbung): AutomatischeBewerbung
    {
        $this->em()->clear();

        return self::getContainer()->get(AutomatischeBewerbungRepository::class)->find($bewerbung->getId()) ?? self::fail();
    }

    private function repository(): AutomatischeBewerbungRepository
    {
        return self::getContainer()->get(AutomatischeBewerbungRepository::class);
    }

    private function beworbenWechsel(): int
    {
        return \count($this->em()->getRepository(StandVerlauf::class)->findBy(['nach' => Bewerbungsstand::Beworben]));
    }

    private function entschluesselt(?string $verschluesselt): ?string
    {
        return null === $verschluesselt ? null : $this->verschluesselung()->entschluesseln($verschluesselt);
    }

    /**
     * @return list<string>
     */
    private static function empfaenger(Email $mail): array
    {
        return array_values(array_map(static fn ($adresse): string => $adresse->getAddress(), [...$mail->getTo(), ...$mail->getCc(), ...$mail->getBcc()]));
    }

    /**
     * @return list<string>
     */
    private static function anhaenge(Email $mail): array
    {
        return array_values(array_map(static fn (DataPart $teil): string => (string) $teil->getFilename(), $mail->getAttachments()));
    }

    /**
     * Seitenzahl einer PDF: Seite für Seite mit qpdf herausgelöst wie in QpdfTest, bis es keine weitere gibt.
     */
    private static function seiten(string $pdf): int
    {
        $verzeichnis = sys_get_temp_dir().'/anhang-test-'.bin2hex(random_bytes(4));
        mkdir($verzeichnis);
        try {
            file_put_contents($verzeichnis.'/anhang.pdf', $pdf);
            $seiten = 0;
            while ($seiten < 20) {
                $qpdf = new Process(['qpdf', '--empty', '--pages', $verzeichnis.'/anhang.pdf', (string) ($seiten + 1), '--', $verzeichnis.'/seite.pdf']);
                $qpdf->run();
                // Exit 3: fertig, aber mit Warnungen
                if (!\in_array($qpdf->getExitCode(), [0, 3], true)) {
                    break;
                }
                ++$seiten;
            }

            return $seiten;
        } finally {
            array_map(unlink(...), glob($verzeichnis.'/*') ?: []);
            rmdir($verzeichnis);
        }
    }

    private function verschluesselung(): ApiKeyVerschluesselung
    {
        return self::getContainer()->get(ApiKeyVerschluesselung::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Entity\Anschreiben;
use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Service\AutomatischeBewerbung\AutomatischBewerbenUebersicht;
use App\Service\AutomatischeBewerbung\AutomatischBewerbenZeile;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Bewerbungsfreigabe;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\AutomatischeBewerbung\Versandausgang;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Postfach\Bewerbungsmailversand;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\Namensaufloesung;
use App\Tests\BewerbungsmailversandAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\NamensaufloesungAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * „Abschicken“ an einer wartenden Bewerbung (Konzept § 4.12, „Abschicken von Hand“, #304): eine Freigabe im Einzelfall,
 * nur an der erkannten Bewerbungsadresse und nur, wenn die Bewerbung aus einem Grund wartet, der den Text betrifft. Danach
 * geht sie den Weg einer automatischen Bewerbung, mit allen übrigen Regeln.
 */
final class BewerbungsfreigabeTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 14:00:00';
    private const string POSTFACH = 'anna@example.org';
    private const string FIRMA_ADRESSE = 'jobs@muster-gmbh.example';
    private const string BESCHREIBUNG = "Wir suchen eine PHP-Entwicklerin.\nBitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.";
    private const string MAILTEXT = "Sehr geehrte Damen und Herren,\n\nich bewerbe mich als PHP-Entwicklerin.\n\nMit freundlichen Grüßen\nErika Musterfrau";
    private const string EIGENER_TEXT = "Sehr geehrte Damen und Herren,\n\nhiermit bewerbe ich mich, mein Gehaltswunsch liegt bei 60.000 Euro.\n\nViele Grüße\nErika Musterfrau";

    private BewerbungsmailversandAttrappe $mailserver;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->mailserver = new BewerbungsmailversandAttrappe();
        self::getContainer()->set(Bewerbungsmailversand::class, $this->mailserver);
        self::getContainer()->set(Namensaufloesung::class, new NamensaufloesungAttrappe(['smtp.example.org' => '93.184.216.34']));
    }

    public function testNachDerFreigabeGehtDieBewerbungMitDemEigenenTextDenWegEinerAutomatischen(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $bewerbung = $this->wartendeBewerbung($anna, [Wartegrund::EigenesAnschreiben, Wartegrund::PruefungNichtBestanden], self::EIGENER_TEXT);

        self::assertNull($this->freigabe()->sperrgrund($bewerbung));
        self::assertTrue($this->freigabe()->freigeben($bewerbung, Bewerbungsvorbereitung::pruefsumme(self::EIGENER_TEXT)));

        $bewerbung = $this->neu($bewerbung);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());
        self::assertSame([], $bewerbung->getGruende());
        self::assertTrue($bewerbung->istMailtextUebernommen(), 'sein Text bleibt seiner und wird nie überschrieben');

        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($bewerbung));
        $mail = $this->mailserver->mails[0]['mail'];
        self::assertSame(self::EIGENER_TEXT."\n", $mail->getTextBody(), 'sein Text ist der Mailtext');
        self::assertSame(self::FIRMA_ADRESSE, $mail->getTo()[0]->getAddress());
        self::assertSame(Bewerbungsstand::Beworben, $this->neu($bewerbung)->getSichtung()->getBewerbungsstand());
    }

    public function testImProbelaufGehtAuchEineFreigegebeneNurAnDieEigeneAdresseUndWirdNachgeholt(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $bewerbung = $this->wartendeBewerbung($anna, [Wartegrund::GehaltswunschFehlt], self::MAILTEXT);
        self::assertTrue($this->freigabe()->freigeben($bewerbung, Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT)));
        self::assertFalse($this->neu($bewerbung)->istMailtextUebernommen(), 'der Text der Vorbereitung bleibt ihrer');

        self::assertSame(Versandausgang::ProbelaufVerschickt, $this->versand()->verschicken($this->neu($bewerbung)));
        self::assertSame(self::POSTFACH, $this->mailserver->mails[0]['mail']->getTo()[0]->getAddress());
        self::assertSame(Bewerbungsstand::Neu, $this->neu($bewerbung)->getSichtung()->getBewerbungsstand());

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(1, $this->versand()->nachzuholende($konto));
        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        // Nachgeholt wird aus dem Probelauf mit Abstand, höchstens 12 Minuten nach der vorigen Mail (#333)
        self::mockTime((new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')))->modify('+12 minutes'));
        self::assertSame(Versandausgang::Verschickt, $this->versand()->verschicken($this->neu($bewerbung)));
        self::assertSame(self::FIRMA_ADRESSE, $this->mailserver->mails[1]['mail']->getTo()[0]->getAddress());
    }

    public function testDieUebrigenRegelnGeltenWeiterTagesgrenzeUndVersandzeit(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $anna->bewerbungsgrenzenAendern(75, 1);
        $this->em()->flush();
        $andere = $this->wartendeBewerbung($anna, [Wartegrund::PruefungNichtBestanden], self::MAILTEXT, firma: 'Andere GmbH', beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@andere.example.');
        $this->freigabe()->freigeben($andere, Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT));
        $bewerbung = $this->wartendeBewerbung($anna, [Wartegrund::PruefungNichtBestanden], self::MAILTEXT);
        $this->freigabe()->freigeben($bewerbung, Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT));

        self::mockTime(new \DateTimeImmutable('2026-12-30 22:30:00', new \DateTimeZone('Europe/Berlin')));
        $this->versand()->offeneVerschicken();
        self::assertSame([], $this->mailserver->mails, 'nicht außerhalb der Versandzeit');

        // Ab dem Beginn des Tages, spätestens 7:15 (#333)
        self::mockTime(new \DateTimeImmutable('2026-12-31 07:15:00', new \DateTimeZone('Europe/Berlin')));
        $this->versand()->offeneVerschicken();
        self::assertCount(1, $this->mailserver->mails, 'die Tagesgrenze zählt die freigegebenen mit');
    }

    public function testKeinAbschickenAnEinerGeaendertenOderSelbstEingetragenenAdresse(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $bewerbung = $this->wartendeBewerbung($anna, [Wartegrund::PruefungNichtBestanden], self::MAILTEXT);
        self::getContainer()->get(Bewerbungsadressen::class)->aendern($bewerbung->getSichtung(), 'eigene@muster-gmbh.example');
        $this->em()->flush();

        self::assertNotNull($this->freigabe()->sperrgrund($this->neu($bewerbung)));
        self::assertFalse($this->freigabe()->freigeben($this->neu($bewerbung), Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT)));
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neu($bewerbung)->getZustand());
    }

    /**
     * #326, F1: Solange die KI den Anzeigentext noch lesen wird, gilt eine Adresse aus einer früher abgerufenen
     * Originalanzeige auch in der Anzeige nicht: kein „Abschicken“, kein Empfänger in der Übersicht und in der Rückfrage.
     * Gelesen wird nur für einen passenden Treffer (hier „Interessant“).
     */
    public function testVorDemLesenDesTextsZeigtNichtsDieAdresseAusDerOriginalanzeige(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $text = "Wir suchen eine PHP-Entwicklerin.\nBewerbungen über unsere Karriereseite oder per Mail.";
        $bewerbung = $this->wartendeBewerbung($anna, [Wartegrund::PruefungNichtBestanden], self::MAILTEXT, beschreibung: $text, stand: Bewerbungsstand::Interessant);
        $anzeige = new Anzeige($bewerbung->getSichtung()->getStelle(), 'ba', 'ba-326-freigabe', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->persist($anzeige);
        $gefunden = (new Bewerbungsadresssuche())->imText('Bewerbungen bitte an jobs@muster-gmbh.example senden.')->ausOriginalanzeige(null);
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($anzeige, new Originalanzeige('https://muster-gmbh.example/jobs/1', new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, $gefunden));
        $this->em()->flush();

        self::assertNotNull($this->freigabe()->sperrgrund($this->neu($bewerbung)), 'die KI hat den Text noch nicht gelesen');
        self::assertNull($this->freigabe()->empfaenger($this->neu($bewerbung)));
        self::assertNull($this->zeile($anna)->empfaenger);

        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), Adressauswahl::gewaehlt(null, 'Keine eindeutige Adresse.')));
        $this->em()->flush();

        self::assertNull($this->freigabe()->sperrgrund($this->neu($bewerbung)), 'die KI fand nichts: dann gilt die Originalanzeige');
        self::assertSame(self::FIRMA_ADRESSE, $this->freigabe()->empfaenger($this->neu($bewerbung)));
        self::assertSame(self::FIRMA_ADRESSE, $this->zeile($anna)->empfaenger);
    }

    public function testKeinAbschickenBeiGruendenDieNichtDenTextBetreffen(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        foreach ([Wartegrund::KeineBewerbungsadresse, Wartegrund::FirmaInNeunzigTagen, Wartegrund::VersandUnklar, Wartegrund::LebenslaufFehlt, Wartegrund::AnhangZuGross, Wartegrund::AnhangNichtLesbar, Wartegrund::BewerbungsadresseUngueltig] as $i => $grund) {
            $bewerbung = $this->wartendeBewerbung($anna, [$grund], self::MAILTEXT, firma: 'Firma '.$i);
            self::assertNotNull($this->freigabe()->sperrgrund($bewerbung), $grund->value);
            self::assertFalse($this->freigabe()->freigeben($bewerbung, Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT)), $grund->value);
        }
        $gemischt = $this->wartendeBewerbung($anna, [Wartegrund::PruefungNichtBestanden, Wartegrund::FirmaInNeunzigTagen], self::MAILTEXT, firma: 'Gemischt GmbH');
        self::assertNotNull($this->freigabe()->sperrgrund($gemischt), 'ein Grund, der nicht den Text betrifft, genügt');
    }

    public function testKeinAbschickenBeiAusgeschaltetemVersandRuhendemKontoOderAnderemStand(): void
    {
        $anna = $this->konto(Versandmodus::Aus);
        $bewerbung = $this->wartendeBewerbung($anna, [Wartegrund::PruefungNichtBestanden], self::MAILTEXT);
        self::assertNotNull($this->freigabe()->sperrgrund($bewerbung), 'bei „Aus“ kein Knopf');

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        self::assertNull($this->freigabe()->sperrgrund($this->neu($bewerbung)));

        $this->neu($bewerbung)->getSichtung()->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        self::assertNotNull($this->freigabe()->sperrgrund($this->neu($bewerbung)));

        $zweite = $this->wartendeBewerbung($anna, [Wartegrund::PruefungNichtBestanden], self::MAILTEXT, firma: 'Zweite GmbH');
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        self::assertNotNull($this->freigabe()->sperrgrund($this->neu($zweite)));
    }

    public function testHatSichDerTextSeitDerRueckfrageGeaendertGehtNichtsRaus(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $bewerbung = $this->wartendeBewerbung($anna, [Wartegrund::EigenesAnschreiben], self::EIGENER_TEXT);

        self::assertFalse($this->freigabe()->freigeben($bewerbung, Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT)));
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neu($bewerbung)->getZustand());
    }

    private function zeile(Jobsuchender $jobsuchender): AutomatischBewerbenZeile
    {
        $this->em()->clear();
        $wartend = self::getContainer()->get(AutomatischBewerbenUebersicht::class)->fuer($this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail())->wartend;
        self::assertCount(1, $wartend);

        return $wartend[0];
    }

    private function freigabe(): Bewerbungsfreigabe
    {
        return self::getContainer()->get(Bewerbungsfreigabe::class);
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
        $this->lebenslauf($anna);

        return $anna;
    }

    /**
     * Eine wartende Bewerbung wie nach der Vorbereitung (#302): Die Prüfsumme ist die des Texts der Vorbereitung
     * (MAILTEXT); ein anderer Text im Anschreiben ist ein eigenes Anschreiben.
     *
     * @param list<Wartegrund> $gruende
     */
    private function wartendeBewerbung(Jobsuchender $jobsuchender, array $gruende, string $text, string $firma = 'Muster GmbH', string $beschreibung = self::BESCHREIBUNG, ?Bewerbungsstand $stand = null): AutomatischeBewerbung
    {
        $am = new \DateTimeImmutable('2026-12-20 10:00:00');
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle($firma, 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($konto, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (null !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        // „Gemerkt“ allein zählt seit #344 nur ab der Schwelle; Vorrang und kein Mindest-Score gelten mit dem Wunsch „Bewerben“
        if (Bewerbungsstand::Interessant === $stand) {
            $sichtung->bewerbenWuenschen($am);
        }
        $anschreiben = new Anschreiben($sichtung, $am);
        $anschreiben->textAendern($this->verschluesselung()->verschluesseln($text), $am);
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        $bewerbung->geschrieben(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), 4, 'Bewerbung als PHP-Entwickler (m/w/d)', false, false, $am);
        $bewerbung->abschliessen($gruende, null, $am);
        foreach ([$stelle, $sichtung, $anschreiben, $bewerbung] as $entitaet) {
            $this->em()->persist($entitaet);
        }
        $this->em()->flush();

        return $bewerbung;
    }

    private function lebenslauf(Jobsuchender $jobsuchender): void
    {
        self::getContainer()->get(Dokumentenablage::class)->hochladen(
            $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail(),
            (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/mappe/lebenslauf-1.7.pdf'),
            'Lebenslauf.pdf',
            DokumentArt::Lebenslauf,
            'Lebenslauf',
            true,
        );
    }

    private function neu(AutomatischeBewerbung $bewerbung): AutomatischeBewerbung
    {
        $this->em()->clear();

        return $this->em()->find(AutomatischeBewerbung::class, $bewerbung->getId()) ?? self::fail();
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

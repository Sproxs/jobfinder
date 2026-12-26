<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Repository\AnzeigeRepository;
use App\Repository\SichtungRepository;
use App\Repository\UnverarbeiteteMailRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\NichtErkannteMails;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Testlauf;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\Fixtures\AlertMailFixturesTest;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Stellen aus LinkedIn-Mails (Konzept § 4.3, § 4.5, #251): Der Lauf über das Alert-Postfach liest Titel, Firma, Ort und
 * Link jeder Stelle, legt je Stelle eine private Anzeige des Empfängers an (Quelle „linkedin“, externe ID
 * `<Empfänger>:<Stelle>`), geocodiert den Ort in Deutschland und sichtet die Stelle für den Empfänger mit
 * Keyword-Ausnahme. Gegen echte, anonymisierte Mails aus tests/Fixtures/linkedin/.
 */
final class LinkedinAnzeigenTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-25 10:30:00';

    /** Wohnort Augsburg; München liegt 59 km entfernt */
    private const array AUGSBURG = [48.3705449, 10.8979522];
    private const array MUENCHEN = [48.137154, 11.576124];

    private AlertPostfachAttrappe $postfach;
    private GeocoderAttrappe $geocoder;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->postfach = new AlertPostfachAttrappe();
        $this->geocoder = new GeocoderAttrappe(Geocodierung::keinTreffer(), ['München' => Geocodierung::gefunden(...self::MUENCHEN)]);
        self::getContainer()->set(AlertPostfach::class, $this->postfach);
        self::getContainer()->set(Geocoder::class, $this->geocoder);
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testStellenAusDerMailWerdenPrivateAnzeigenDesEmpfaengers(): void
    {
        $uid = $this->einliefern($this->anna, 'empfehlung-eine-firma');

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(0, \count(self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll()));
        self::assertSame(3, $lauf->getNeu());
        self::assertSame(0, $lauf->getAktualisiert());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $this->frisch($this->anna)->getAlertMailZuletztAm());

        $anzeigen = $this->anzeigen();
        self::assertCount(3, $anzeigen);
        $annaId = (int) $this->anna->getId();
        self::assertSame([$annaId.':4000000008', $annaId.':4000000009', $annaId.':4000000010'], array_map(static fn (Anzeige $a): string => $a->getExterneId(), $anzeigen));
        $erste = $anzeigen[0];
        self::assertSame(Anzeige::QUELLE_LINKEDIN, $erste->getQuelle());
        self::assertTrue($erste->istPrivat());
        self::assertSame($annaId, $erste->getHinzugefuegtVon()?->getId());
        self::assertSame('https://www.linkedin.com/jobs/view/4000000008/', $erste->getUrl());
        self::assertSame('(Staff) Software Engineer – Rental Software (m/f/d)', $erste->getTitel());
        self::assertSame('Mustermobil', $erste->getFirma());
        self::assertNull($erste->getBeschreibung());
        // Gespeichert werden nur Titel, Firma, Ort und der gekürzte Link, kein Ausschnitt aus der Mail
        self::assertSame([
            'titel' => '(Staff) Software Engineer – Rental Software (m/f/d)',
            'firma' => 'Mustermobil',
            'ort' => 'München',
            'link' => 'https://www.linkedin.com/jobs/view/4000000008/',
        ], $erste->getRohdaten());

        $stelle = $erste->getStelle();
        $ansicht = $stelle->fuer($this->frisch($this->anna));
        self::assertSame('Mustermobil', $ansicht->getFirma());
        self::assertSame(['München'], array_map(static fn ($ort): string => $ort->getLabel(), $ansicht->getOrte()));
        self::assertSame([self::MUENCHEN], array_map(static fn ($ort): array => [$ort->getLat(), $ort->getLon()], $ansicht->getOrte()));
        self::assertTrue($ansicht->istAusgeschrieben());
        // Für alle anderen gibt es die Stelle nicht: keine Anzeige, kein Ort, nicht ausgeschrieben
        self::assertSame([], $stelle->getAnzeigen());
        self::assertSame([], $stelle->getOrte());
        self::assertNotNull($stelle->getNichtMehrAusgeschriebenSeit());
    }

    public function testLinksTragenKeinePersoenlichenKennungen(): void
    {
        $this->einliefern($this->anna, 'empfehlung-passend-zum-profil');

        $this->lesen();

        $roh = (string) json_encode($this->db()->fetchAllAssociative('SELECT url, rohdaten, externe_id FROM anzeige'));
        foreach (['trackingId', 'midToken', 'otpToken', 'anonym', 'comm'] as $kennung) {
            self::assertStringNotContainsString($kennung, $roh);
        }
    }

    public function testZweiJobsuchendeMitDerselbenStelleHabenJeEineEigeneAnzeige(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->einliefern($this->anna, 'empfehlung-eine-firma');
        $this->einliefern($ben, 'empfehlung-eine-firma');

        $this->lesen();

        $anzeigen = $this->anzeigen();
        self::assertCount(6, $anzeigen);
        $stellen = array_unique(array_map(static fn (Anzeige $a): int => (int) $a->getStelle()->getId(), $anzeigen));
        self::assertCount(3, $stellen, 'Dieselbe Stelle (Firma + Titel) bekommt beide Anzeigen.');

        $ben = $this->frisch($ben);
        $stelle = $this->em()->find(Stelle::class, $stellen[0]) ?? self::fail();
        $sichtbar = $stelle->fuer($ben)->getAnzeigen();
        self::assertCount(1, $sichtbar);
        self::assertSame($ben->getId(), $sichtbar[0]->getHinzugefuegtVon()?->getId());
        foreach ($stelle->fuer($ben)->getOrte() as $ort) {
            self::assertTrue($ort->darfSehen($ben));
        }
        foreach ($anzeigen as $anzeige) {
            self::assertSame($anzeige->getHinzugefuegtVon()?->getId() === $ben->getId(), $anzeige->darfSehen($ben));
        }
    }

    public function testEineSpaetereMailMitDerselbenStelleAktualisiertDieAnzeige(): void
    {
        $this->einliefern($this->anna, 'empfehlung-eine-firma');
        $this->lesen();
        self::mockTime(new \DateTimeImmutable('2026-12-26 08:00:00'));
        $this->einliefern($this->anna, 'empfehlung-eine-firma');

        $lauf = $this->lesen();

        self::assertSame(0, $lauf->getNeu());
        self::assertSame(3, $lauf->getAktualisiert());
        $anzeigen = $this->anzeigen();
        self::assertCount(3, $anzeigen);
        self::assertEquals(new \DateTimeImmutable('2026-12-26 08:00:00'), $anzeigen[0]->getZuletztGesehen());
    }

    /**
     * Mängelliste zu `245153b`, Mangel 2: Jede Mail sichtet ihre Stellen für den Empfänger neu, auch schon bekannte
     * (vom PO am 25.12.2026 entschieden). Hat er sein Suchprofil seitdem geändert, gilt bei der nächsten Mail das neue.
     */
    public function testEineZweiteMailMitDerselbenStelleSichtetSieNeu(): void
    {
        $this->wohnortSetzen($this->anna, 'Augsburg', ...self::AUGSBURG);
        $this->suchprofil($this->anna, ['Python'], 60);
        $this->einliefern($this->anna, 'empfehlung-eine-firma');
        $this->lesen();
        $titel = '(Staff) Software Engineer – Rental Software (m/f/d)';
        $stelle = $this->anzeigeMitTitel($titel)->getStelle();
        $sichtung = $this->sichtung($this->anna, $stelle);
        self::assertTrue($sichtung->istTreffer());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $sichtung->getGesichtetAm());

        // Suchprofil ändern, ohne neu zu sichten; erst die nächste Mail mit derselben Stelle sichtet sie neu
        $suchprofil = $this->em()->getRepository(Suchprofil::class)->findOneBy(['jobsuchender' => $this->anna->getId()]) ?? self::fail();
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->ausschlussKeywords = ['Rental'];
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        self::assertTrue($this->sichtung($this->anna, $stelle)->istTreffer());
        self::mockTime(new \DateTimeImmutable('2026-12-26 08:00:00'));
        $this->einliefern($this->anna, 'empfehlung-eine-firma');

        $lauf = $this->lesen();

        self::assertSame(0, $lauf->getNeu());
        $sichtung = $this->sichtung($this->anna, $this->anzeigeMitTitel($titel)->getStelle());
        self::assertEquals(new \DateTimeImmutable('2026-12-26 08:00:00'), $sichtung->getGesichtetAm());
        self::assertFalse($sichtung->istTreffer());
    }

    public function testOrteWerdenInDeutschlandGeocodiertAuchEineReinePlz(): void
    {
        $this->geocoder->nachOrt['80339'] = Geocodierung::gefunden(48.1374, 11.5372);
        $this->einliefern($this->anna, 'empfehlung-passend-zum-profil');

        $this->lesen();

        self::assertContains('80339', $this->geocoder->anfragen);
        self::assertSame([], $this->geocoder->weltweit);
        $anzeige = $this->anzeigeMitStelle('4000000002');
        $orte = $anzeige->getStelle()->fuer($this->frisch($this->anna))->getOrte();
        self::assertSame([['80339', null, 48.1374, 11.5372]], array_map(static fn ($ort): array => [$ort->getLabel(), $ort->getPlz(), $ort->getLat(), $ort->getLon()], $orte));
    }

    /**
     * Nennt die Mail als Ort nur „Deutschland“, ist der Ort unbekannt: nicht geocodiert, und die Stelle gilt als im
     * Umkreis (vom PO am 25.12.2026 entschieden).
     */
    public function testNurDeutschlandIstEinUnbekannterOrtUndGiltAlsImUmkreis(): void
    {
        $this->wohnortSetzen($this->anna, 'Augsburg', ...self::AUGSBURG);
        $this->suchprofil($this->anna, ['Python'], 30);
        $this->einliefern($this->anna, 'aehnliche-jobs');

        $this->lesen();

        self::assertNotContains('Deutschland', $this->geocoder->anfragen);
        $anzeige = $this->anzeigeMitTitel('PHP Fullstack Entwickler (m/w/d)');
        $orte = $anzeige->getStelle()->fuer($this->frisch($this->anna))->getOrte();
        self::assertSame([['Deutschland', null, null]], array_map(static fn ($ort): array => [$ort->getLabel(), $ort->getLat(), $ort->getLon()], $orte));
        $sichtung = $this->sichtung($this->anna, $anzeige->getStelle());
        self::assertTrue($sichtung->istTreffer());
        self::assertNull($sichtung->getEntfernungKm());
    }

    /**
     * Beim Sichten zählt für den Empfänger kein Keyword, Ort und Ausschlüsse wirken weiter; Trefferliste (Sichtung)
     * und Testlauf rechnen gleich. Für andere ändert sich nichts: Sie bekommen für die Stelle keine Sichtung.
     */
    public function testDerEmpfaengerSichtetOhneKeywordAndereGarNicht(): void
    {
        $this->wohnortSetzen($this->anna, 'Augsburg', ...self::AUGSBURG);
        $this->suchprofil($this->anna, ['Python'], 60, ['Senior']);
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofil($ben, ['Engineer'], 30);
        $this->einliefern($this->anna, 'empfehlung-eine-firma');

        $this->lesen();

        $treffer = [];
        foreach ($this->anzeigen() as $anzeige) {
            $treffer[$anzeige->getTitel() ?? ''] = $this->sichtung($this->anna, $anzeige->getStelle())->istTreffer();
            self::assertNull(self::getContainer()->get(SichtungRepository::class)->vonJobsuchendemZuStellen($this->frisch($ben), [(int) $anzeige->getStelle()->getId()])[(int) $anzeige->getStelle()->getId()] ?? null);
        }
        self::assertSame([
            '(Staff) Software Engineer – Rental Software (m/f/d)' => true,
            'Senior Full Stack Engineer — Fleet Management (m/f/d)' => false,
            '(Senior) Backend Engineer (m/f/d)' => false,
        ], $treffer);

        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Test';
        $angaben->keywords = ['Python'];
        $angaben->ausschlussKeywords = ['Senior'];
        $angaben->umkreisKm = 60;
        $testlauf = self::getContainer()->get(Testlauf::class)->durchfuehren($this->frisch($this->anna), $angaben);
        self::assertSame(3, $testlauf->geprueft);
        self::assertSame(1, $testlauf->durchkommend);
        self::assertSame('(Staff) Software Engineer – Rental Software (m/f/d)', $testlauf->durchkommende[0]->titel);
    }

    public function testMailOhneStelleLandetUnterNichtErkannt(): void
    {
        $uid = $this->einliefern($this->anna, 'ohne-stelle');

        $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame([], $this->anzeigen());
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame(AlertPostfachLauf::HINWEIS_KEINE_STELLE, $mails[0]->fehler);
    }

    public function testEineAndereMailVonLinkedinOhneStellenblockLandetUnterNichtErkannt(): void
    {
        $roh = 'X-Original-To: '.$this->adresse($this->anna)."\r\nFrom: LinkedIn <jobs-noreply@linkedin.com>\r\nSubject: Neue Jobs\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nPHP-Entwickler\r\nBeispiel GmbH\r\nJobangebot ansehen: https://example.org/jobs/view/1/\r\n";
        $this->postfach->einliefern($roh);

        $this->lesen();

        self::assertSame([], $this->anzeigen());
        self::assertSame(1, \count(self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll()));
    }

    /**
     * Ein Ort über 255 Zeichen passt nicht in `StellenOrt.label`. Der Block fällt weg, statt das Speichern scheitern zu
     * lassen; sonst bliebe die Mail im Postfach und scheiterte alle 30 Minuten erneut. Seit #292 steht die Mail dann
     * zusätzlich als teilweise gelesen unter „nicht erkannt“.
     */
    public function testEinZuLangerOrtVerwirftNurDieseStelleUndBlockiertDenLaufNicht(): void
    {
        $langerOrt = str_repeat('Lang', 64).'stadt';
        $uid = $this->postfach->einliefern($this->linkedinMail(
            "PHP-Entwickler\r\nBeispiel GmbH\r\nMünchen\r\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/11/\r\n\r\n"
            ."Java-Entwickler\r\nMuster AG\r\n".$langerOrt."\r\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/12/\r\n",
        ));

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(1, $lauf->getNeu());
        self::assertSame([$this->anna->getId().':11'], array_map(static fn (Anzeige $a): string => $a->getExterneId(), $this->anzeigen()));
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame('1 von 2 Stellen nicht gelesen, die übrige ist übernommen.', $mails[0]->fehler);
    }

    public function testNurStellenMitZuLangemOrtLandenUnterNichtErkannt(): void
    {
        $uid = $this->postfach->einliefern($this->linkedinMail(
            "Java-Entwickler\r\nMuster AG\r\n".str_repeat('Lang', 64)."stadt\r\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/12/\r\n",
        ));

        $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame([], $this->anzeigen());
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame(AlertPostfachLauf::HINWEIS_KEINE_STELLE, $mails[0]->fehler);
    }

    /**
     * Echte Alert-Mails (#292): Alle sechs Stellen je Mail kommen an, auch die erste (nach Anrede und Einleitung) und
     * die mit „Dieses Unternehmen ist aktiv auf Personalsuche.“; keine landet unter „nicht erkannt“.
     */
    public function testAusEchtenAlertMailsKommenAlleStellenAn(): void
    {
        $this->einliefern($this->anna, 'alert');
        $this->einliefern($this->anna, 'alert-2');

        $lauf = $this->lesen();

        self::assertSame(12, $lauf->getNeu());
        $titel = array_map(static fn (Anzeige $a): ?string => $a->getTitel(), $this->anzeigen());
        self::assertContains('Frontend Developer', $titel);
        self::assertContains('Webentwickler (m/w/d)', $titel);
        self::assertContains('(Junior) PHP Fullstack Entwickler (m/w/d) Mietwagen International', $titel);
        self::assertSame([], self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll());
    }

    public function testEineTeilweiseGeleseneMailStehtZusaetzlichUnterNichtErkannt(): void
    {
        $roh = AlertMailFixturesTest::mitGeaendertemText('linkedin', 'alert', "Good in Cart\nMünster\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/4000000029/", "Good in Cart\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/4000000029/");
        $uid = $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $this->adresse($this->anna), $roh));

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(5, $lauf->getNeu());
        self::assertCount(5, $this->anzeigen());
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame('1 von 6 Stellen nicht gelesen, die übrigen sind übernommen.', $mails[0]->fehler);
        self::assertTrue($mails[0]->teilweiseGelesen);
        self::assertStringContainsString('Junior Web Developer', (string) $mails[0]->text);
    }

    /**
     * Ohne gültigen LLM_KEY_SCHLUESSEL lässt sich eine teilweise gelesene Mail nicht aufheben. Dann wird auch keine
     * ihrer Stellen übernommen: Die Mail bleibt im Postfach wie jede andere, die sich nicht aufheben lässt, und der
     * nächste Lauf übernimmt und sichtet ihre Stellen nicht erneut als „aktualisiert“.
     */
    public function testOhneServerSchluesselWirdEineTeilweiseGeleseneMailGarNichtUebernommen(): void
    {
        $container = self::getContainer();
        $container->set(NichtErkannteMails::class, new NichtErkannteMails(
            $container->get(UnverarbeiteteMailRepository::class),
            new ApiKeyVerschluesselung(''),
            $container->get(EntityManagerInterface::class),
            $container->get(ClockInterface::class),
        ));
        $roh = AlertMailFixturesTest::mitGeaendertemText('linkedin', 'alert', "Good in Cart\nMünster\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/4000000029/", "Good in Cart\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/4000000029/");
        $uid = $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $this->adresse($this->anna), $roh));

        foreach ([1, 2] as $_) {
            $lauf = $container->get(AlertPostfachLauf::class)->lesen();
            self::assertInstanceOf(QuellenLauf::class, $lauf);
            self::assertSame('1 von 1 Mails nicht verarbeitet, sie bleiben im Postfach.', $lauf->getFehler());
            self::assertSame(0, $lauf->getNeu());
            self::assertSame(0, $lauf->getAktualisiert());
        }

        self::assertSame([], $this->postfach->geloescht);
        self::assertArrayHasKey($uid, $this->postfach->mails);
        self::assertSame([], $this->anzeigen());
        self::assertSame([], $container->get(UnverarbeiteteMailRepository::class)->findAll());
        self::assertNull($this->frisch($this->anna)->getAlertMailZuletztAm());
    }

    /**
     * Scheitert das Übernehmen einer teilweise gelesenen Mail (hier beim Geocodieren der dritten Stelle), rollt der Lauf
     * auch das Aufheben zurück: Die Mail bleibt im Postfach, ohne Eintrag unter „nicht erkannt“ und ohne Anzeigen der
     * schon übernommenen Stellen. Scheitert es dauerhaft, entsteht deshalb auch nach mehreren Läufen kein Eintrag.
     */
    public function testScheitertDasUebernehmenRolltDerLaufAuchDasAufhebenZurueck(): void
    {
        $container = self::getContainer();
        $this->geocoder->scheitertAbAnfrage = 3;
        $roh = AlertMailFixturesTest::mitGeaendertemText('linkedin', 'alert', "Good in Cart\nMünster\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/4000000029/", "Good in Cart\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/4000000029/");
        $uid = $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $this->adresse($this->anna), $roh));
        $gut = $this->postfach->einliefern($this->linkedinMail(
            "PHP-Entwickler\r\nBeispiel GmbH\r\nDeutschland\r\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/11/\r\n",
        ));

        foreach ([2, 1, 1] as $mails) {
            $lauf = $container->get(AlertPostfachLauf::class)->lesen();
            self::assertInstanceOf(QuellenLauf::class, $lauf);
            self::assertSame("1 von {$mails} Mails nicht verarbeitet, sie bleiben im Postfach.", $lauf->getFehler());
        }

        self::assertSame([$gut], $this->postfach->geloescht);
        self::assertArrayHasKey($uid, $this->postfach->mails);
        self::assertSame([], $container->get(UnverarbeiteteMailRepository::class)->findAll());
        self::assertSame([$this->anna->getId().':11'], array_map(static fn (Anzeige $a): string => $a->getExterneId(), $this->anzeigen()));
    }

    private function linkedinMail(string $text): string
    {
        return 'X-Original-To: '.$this->adresse($this->anna)."\r\nFrom: LinkedIn <jobs-noreply@linkedin.com>\r\nSubject: Neue Jobs\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n".$text;
    }

    private function einliefern(Jobsuchender $empfaenger, string $datei): int
    {
        $roh = str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $this->adresse($empfaenger), AlertMailFixturesTest::roh('linkedin', $datei));

        return $this->postfach->einliefern($roh);
    }

    private function adresse(Jobsuchender $jobsuchender): string
    {
        return self::getContainer()->get(AlertAdressen::class)->adresseVon($jobsuchender);
    }

    private function lesen(): QuellenLauf
    {
        $lauf = self::getContainer()->get(AlertPostfachLauf::class)->lesen();
        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertNull($lauf->getFehler());

        return $lauf;
    }

    /**
     * @param list<string> $keywords
     * @param list<string> $ausschluss
     */
    private function suchprofil(Jobsuchender $jobsuchender, array $keywords, ?int $umkreisKm, array $ausschluss = []): void
    {
        $suchprofil = $this->suchprofilDirektAnlegen($jobsuchender);
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
        $angaben->ausschlussKeywords = $ausschluss;
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
    }

    /**
     * @return list<Anzeige>
     */
    private function anzeigen(): array
    {
        $this->em()->clear();

        return self::getContainer()->get(AnzeigeRepository::class)->findBy(['quelle' => Anzeige::QUELLE_LINKEDIN], ['id' => 'ASC']);
    }

    private function anzeigeMitStelle(string $linkedinId): Anzeige
    {
        foreach ($this->anzeigen() as $anzeige) {
            if (str_ends_with($anzeige->getExterneId(), ':'.$linkedinId)) {
                return $anzeige;
            }
        }
        self::fail('Keine Anzeige zur Stelle '.$linkedinId);
    }

    private function anzeigeMitTitel(string $titel): Anzeige
    {
        foreach ($this->anzeigen() as $anzeige) {
            if ($titel === $anzeige->getTitel()) {
                return $anzeige;
            }
        }
        self::fail('Keine Anzeige mit Titel '.$titel);
    }

    private function sichtung(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $id = (int) $stelle->getId();

        return self::getContainer()->get(SichtungRepository::class)->vonJobsuchendemZuStellen($this->frisch($jobsuchender), [$id])[$id] ?? self::fail('Keine Sichtung');
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function db(): \Doctrine\DBAL\Connection
    {
        return self::getContainer()->get(\Doctrine\DBAL\Connection::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Adzuna;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Repository\StelleRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Adzuna\AdzunaAbfrage;
use App\Service\Adzuna\AdzunaAntwort;
use App\Service\Adzuna\AdzunaMessung;
use App\Service\Adzuna\AdzunaZugangMaskierer;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AdzunaSucheAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class AdzunaMessungTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-19 10:00:00';
    private const string APP_ID = '1a2b3c4d';
    private const string APP_KEY = '0123456789abcdef0123456789abcdef';
    private const string NETZWERKFEHLER_MIT_URL = 'Could not resolve host: api.adzuna.com for "https://api.adzuna.com/v1/api/jobs/de/search/1?app_id='.self::APP_ID.'&app_key='.self::APP_KEY.'&what=PHP".';

    public function testFragtAlleAktivenSuchprofileAbOhneKontenInDerLoeschfristUndWartendeKonten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $clara = $this->jobsuchendenAnlegen('clara@example.org');
        $dora = $this->jobsuchendenAnlegen('dora@example.org', zugelassen: false);
        $this->wohnortSetzen($anna, 'München', 48.137, 11.575);
        $this->wohnortSetzen($ben, 'Berlin', 52.52, 13.405);
        $this->suchprofilAnlegen($anna, ['PHP', 'Symfony'], 25);
        $this->suchprofilAnlegen($anna, ['Java'], 10, aktiv: false);
        $this->suchprofilAnlegen($ben, ['Go'], null, RemoteModus::NurRemote);
        $this->suchprofilAnlegen($clara, ['Rust'], 30);
        $this->suchprofilAnlegen($dora, ['Kotlin'], 30);
        $clara->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $suche = new AdzunaSucheAttrappe();
        $ergebnis = $this->messung($suche)->messen(25);

        self::assertEqualsCanonicalizing([
            new AdzunaAbfrage('PHP', 'München', 25),
            new AdzunaAbfrage('Symfony', 'München', 25),
            new AdzunaAbfrage('Go', null, null),
        ], $suche->abfragen);
        self::assertSame(3, $ergebnis->abfragenGesamt);
        self::assertSame(3, $ergebnis->calls);
    }

    public function testZaehltJeAbfrageVorhandeneNeueUndGeschaetzteGehaelter(): void
    {
        $this->suchprofilMitWohnort(['PHP']);
        // Gleicher Fingerprint wie die erste Anzeige der Fixture, vor 10 Tagen gesehen → vorhanden
        $this->stelleAnlegen('Muster Software', 'PHP Entwickler (w/m/d)', '2026-12-09 10:00:00');
        // Gleicher Fingerprint wie die dritte, aber vor über 90 Tagen zuletzt gesehen → wäre eine neue Stelle
        $this->stelleAnlegen('Agentur Beispiel', 'Webentwickler PHP & JavaScript', '2026-09-01 10:00:00');

        $ergebnis = $this->messung(new AdzunaSucheAttrappe(['php' => AdzunaSucheAttrappe::fixture('suche-php-muenchen.json')]))->messen(25);

        self::assertCount(1, $ergebnis->zeilen);
        $zeile = $ergebnis->zeilen[0];
        self::assertSame('„PHP“ in München (40 km)', $zeile->bezeichnung);
        self::assertNull($zeile->fehler);
        self::assertSame(137, $zeile->trefferzahl);
        self::assertSame(3, $zeile->gelesen);
        self::assertSame(1, $zeile->vorhanden);
        self::assertSame(2, $zeile->neu);
        self::assertSame(1, $zeile->gehaltGeschaetzt);
    }

    public function testGesamtZaehltJedeAnzeigeNurEinmal(): void
    {
        $this->suchprofilMitWohnort(['PHP', 'Symfony']);
        $fixture = AdzunaSucheAttrappe::fixture('suche-php-muenchen.json');

        $ergebnis = $this->messung(new AdzunaSucheAttrappe(['php' => $fixture, 'symfony' => $fixture]))->messen(25);

        self::assertCount(2, $ergebnis->zeilen);
        self::assertSame(274, $ergebnis->trefferzahlSumme);
        self::assertSame(3, $ergebnis->gelesen);
        self::assertSame(0, $ergebnis->vorhanden);
        self::assertSame(3, $ergebnis->neu);
        self::assertSame(1, $ergebnis->gehaltGeschaetzt);
        self::assertSame(2, $ergebnis->calls);
    }

    public function testStelltHoechstensMaxCallsAbfragen(): void
    {
        $this->suchprofilMitWohnort(['PHP', 'Symfony', 'Laravel']);
        $suche = new AdzunaSucheAttrappe();

        $ergebnis = $this->messung($suche)->messen(2);

        self::assertCount(2, $suche->abfragen);
        self::assertSame(2, $ergebnis->calls);
        self::assertSame(3, $ergebnis->abfragenGesamt);
        self::assertCount(2, $ergebnis->zeilen);
    }

    public function testSpeichertKeineAnzeigenUndKeineStellen(): void
    {
        $this->suchprofilMitWohnort(['PHP']);
        $this->stelleAnlegen('Muster Software', 'PHP Entwickler', '2026-12-09 10:00:00');
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $this->messung(new AdzunaSucheAttrappe(['php' => AdzunaSucheAttrappe::fixture('suche-php-muenchen.json')]))->messen(25);
        $em->clear();

        self::assertSame(1, $em->getRepository(Stelle::class)->count([]));
        self::assertSame(0, $em->getRepository(Anzeige::class)->count([]));
        self::assertEquals(0, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM quellen_lauf'));
    }

    public function testUngueltigeAntwortZaehltAlsCallUndDieMessungGehtWeiter(): void
    {
        $this->suchprofilMitWohnort(['PHP', 'Symfony']);

        $ergebnis = $this->messung(new AdzunaSucheAttrappe([
            'php' => new AdzunaAntwort(500, 'Internal Server Error'),
            'symfony' => AdzunaSucheAttrappe::fixture('suche-php-muenchen.json'),
        ]))->messen(25);

        self::assertSame('HTTP 500', $ergebnis->zeilen[0]->fehler);
        self::assertSame(0, $ergebnis->zeilen[0]->gelesen);
        self::assertSame(3, $ergebnis->zeilen[1]->gelesen);
        self::assertSame(2, $ergebnis->calls);
        self::assertFalse($ergebnis->abgebrochen);
    }

    public function testNetzwerkfehlerZaehltAlsGescheiterteAbfrage(): void
    {
        $this->suchprofilMitWohnort(['PHP', 'Symfony']);
        $suche = new AdzunaSucheAttrappe(nichtErreichbar: ['php']);

        $ergebnis = $this->messung($suche)->messen(25);

        self::assertStringStartsWith('nicht erreichbar', $ergebnis->zeilen[0]->fehler ?? '');
        self::assertNull($ergebnis->zeilen[1]->fehler);
        self::assertSame(2, $ergebnis->calls);
    }

    /**
     * Die TransportException des HTTP-Clients nennt die volle URL samt app_id und app_key (z. B. CurlResponse:
     * `… for "<URL>"`). In die Tabelle des Befehls darf davon nichts gelangen.
     */
    public function testNetzwerkfehlerNenntKeineZugangsdaten(): void
    {
        $this->suchprofilMitWohnort(['PHP']);
        $suche = new AdzunaSucheAttrappe(nichtErreichbar: ['php'], netzwerkfehler: self::NETZWERKFEHLER_MIT_URL);

        $ergebnis = $this->messung($suche)->messen(25);

        $fehler = $ergebnis->zeilen[0]->fehler ?? '';
        self::assertStringNotContainsString(self::APP_ID, $fehler);
        self::assertStringNotContainsString(self::APP_KEY, $fehler);
        self::assertSame('nicht erreichbar: Could not resolve host: api.adzuna.com for "https://api.adzuna.com/v1/api/jobs/de/search/1?app_id=***&app_key=***&what=PHP".', $fehler);
    }

    public function testAbgelehnterZugangBrichtAb(): void
    {
        $this->suchprofilMitWohnort(['PHP', 'Symfony']);
        $suche = new AdzunaSucheAttrappe(['php' => AdzunaSucheAttrappe::fixture('fehler-auth.json', 401)]);

        $ergebnis = $this->messung($suche)->messen(25);

        self::assertCount(1, $suche->abfragen);
        self::assertTrue($ergebnis->abgebrochen);
        self::assertSame('HTTP 401', $ergebnis->zeilen[0]->fehler);
        self::assertSame(1, $ergebnis->calls);
    }

    private function messung(AdzunaSucheAttrappe $suche): AdzunaMessung
    {
        $container = self::getContainer();

        return new AdzunaMessung(
            $suche,
            $container->get(SuchprofilRepository::class),
            $container->get(StelleRepository::class),
            new MockClock(self::JETZT),
            new AdzunaZugangMaskierer(self::APP_ID, self::APP_KEY),
        );
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilMitWohnort(array $keywords): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($jobsuchender, 'München', 48.137, 11.575);
        $this->suchprofilAnlegen($jobsuchender, $keywords, 40);
    }

    private function stelleAnlegen(string $firma, string $titel, string $zuletztGesehen): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new Stelle($firma, $titel, new \DateTimeImmutable($zuletztGesehen)));
        $em->flush();
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords, ?int $umkreisKm, RemoteModus $remoteModus = RemoteModus::Egal, bool $aktiv = true): void
    {
        $am = new \DateTimeImmutable('2026-11-25 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
        $angaben->remoteModus = $remoteModus;

        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }
}

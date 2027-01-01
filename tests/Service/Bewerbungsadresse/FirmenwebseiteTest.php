<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Firmenwebseite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regeln für die Webseite der Firma (#327, Konzept § 4.12): gesperrte Jobportale und Verzeichnisse, Hinweise aus der
 * Anzeige, weitere Seiten derselben Domain und der Vergleich des Firmennamens wie bei „dieselbe Firma“.
 */
final class FirmenwebseiteTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function gesperrteLinks(): iterable
    {
        foreach (['https://www.linkedin.com/company/muster', 'https://de.indeed.com/cmp/muster', 'https://www.stepstone.de/cmp/de/muster', 'https://www.arbeitnow.com/companies/muster',
            'https://www.arbeitsagentur.de/jobsuche/', 'https://jobs.ams.at/public/emps/jobs/1', 'https://www.jobvector.de/job/1', 'https://www.finest-jobs.com/Job/1',
            'https://www.get-in-it.de/jobsuche/p1', 'https://www.joblocal.de/stellenangebote/1', 'https://www.yourfirm.de/stellenangebote/1', 'https://www.stellenanzeigen.de/job/1',
            'https://www.heyjobs.co/de-de/jobs/1', 'https://germantechjobs.de/jobs/1', 'https://www.xing.com/pages/muster', 'https://www.kununu.com/de/muster',
            'https://www.gelbeseiten.de/gsbiz/1', 'https://www.northdata.de/Muster', 'https://de.wikipedia.org/wiki/Muster', 'https://www.facebook.com/muster'] as $url) {
            yield $url => [$url];
        }
    }

    #[DataProvider('gesperrteLinks')]
    public function testJobportaleUndVerzeichnisseWerdenNieAbgerufen(string $url): void
    {
        self::assertFalse(Firmenwebseite::istErlaubt($url));
    }

    public function testDieSeiteDerFirmaDarfEr(): void
    {
        self::assertTrue(Firmenwebseite::istErlaubt('https://www.muster-gmbh.example/karriere'));
        self::assertTrue(Firmenwebseite::istErlaubt('https://karriere.muster-gmbh.example/'));
        self::assertFalse(Firmenwebseite::istErlaubt('https://www.muster-gmbh.example/stelle.pdf'), 'keine Dateien');
        self::assertFalse(Firmenwebseite::istErlaubt('ftp://muster-gmbh.example/'), 'nur http und https');
    }

    public function testMaildomainsOhneFreemailUndOhneGesperrte(): void
    {
        $regeln = (new Bewerbungsadresssuche())->imText("Fragen an personal@muster-gmbh.example.\nOder an erika.muster@gmail.com.\nOder an info@stepstone.de.");

        self::assertSame(['muster-gmbh.example'], Firmenwebseite::maildomainsAusAnzeige($regeln));
    }

    public function testWeitereLinksNurDerselbenDomainMitKarriereJobsOderKontakt(): void
    {
        $html = '<a href="/karriere">Karriere</a> <a href="kontakt.html">Kontakt</a> <a href="https://www.muster-gmbh.example/impressum">Impressum</a>'
            .' <a href="https://andere.example/jobs">Jobs bei anderen</a> <a href="https://jobs.muster-gmbh.example/offene-stellen">Offene Stellen</a>'
            .' <a href="mailto:jobs@muster-gmbh.example">Mail</a> <a href="#jobs">Anker</a> <a href="https://www.stepstone.de/cmp/muster/jobs">Jobs bei StepStone</a>';

        self::assertSame(
            // #364: Kontakt und offene Stellen vor der Karriereseite selbst
            ['https://www.muster-gmbh.example/ueber/kontakt.html', 'https://jobs.muster-gmbh.example/offene-stellen', 'https://www.muster-gmbh.example/karriere'],
            Firmenwebseite::weitereLinks($html, 'utf-8', 'https://www.muster-gmbh.example/ueber/start'),
        );
    }

    /**
     * #364, Regel 1: Die Seite der passenden Stelle zuerst, dann Bewerbung, offene Stellen und Kontakt, zuletzt die
     * Karriereseite selbst; erkennbare Seiten anderer Stellen und „Unser Paket für Mitarbeitende“ gar nicht.
     */
    public function testWeitereLinksDieSeiteDerStelleZuerstUndKeineAndereStelle(): void
    {
        $html = '<a href="/karriere/benefits">Unser Paket für Mitarbeitende</a>'
            .' <a href="/karriere/stellen/lagerist">Lagerist (m/w/d)</a>'
            .' <a href="/karriere/stellen/buchhalterin-kreditoren">Buchhalter:in Kreditoren (m/w/d)</a>'
            .' <a href="/karriere/stellen/buchhalter-lohn">Buchhalter Lohn (m/w/d)</a>'
            .' <a href="/karriere/stellen/4711">Werkstudent Marketing (w/m/d)</a>'
            .' <a href="/kontakt">Kontakt</a> <a href="/karriere/so-bewirbst-du-dich">So bewirbst du dich</a>'
            .' <a href="/karriere">Karriere</a> <a href="/produkte">Produkte</a>';

        self::assertSame(
            [
                'https://www.muster-gmbh.example/karriere/stellen/buchhalterin-kreditoren',
                'https://www.muster-gmbh.example/kontakt',
                'https://www.muster-gmbh.example/karriere/so-bewirbst-du-dich',
                'https://www.muster-gmbh.example/karriere',
            ],
            Firmenwebseite::weitereLinks($html, 'utf-8', 'https://www.muster-gmbh.example/karriere/stellen', 'Buchhalter (m/w/d) Kreditoren'),
        );
    }

    /**
     * #364, Regel 1 und Abnahmekriterium 1: Übrige Karriereseiten (hier „Unser Team“) kommen zuletzt, nach der
     * Karriereseite selbst, auch wenn ihr Link „Arbeiten bei uns“ heißt. Seiten wie „Unser Paket für Mitarbeitende“,
     * Benefits oder eine Unterseite „Arbeiten bei uns“ innerhalb der Karriere sind gezielt ausgeschlossen.
     */
    public function testUebrigeKarriereseitenZuletztSeitenWieBenefitsNie(): void
    {
        $html = '<a href="/karriere/benefits">Unser Paket für Mitarbeitende</a>'
            .' <a href="/careers/team">Unser Team</a>'
            .' <a href="/karriere/arbeiten-bei-uns">Arbeiten bei uns</a>'
            .' <a href="/karriere/vorteile">Deine Vorteile</a>'
            .' <a href="/karriere/was-wir-bieten">Was wir bieten</a>'
            .' <a href="/karriere/">Arbeiten bei uns</a>'
            .' <a href="https://karriere.muster-gmbh.example/de/career.html">Karriere</a>'
            .' <a href="/unternehmen/arbeiten-bei-der-muster-gmbh">Karriere</a>'
            .' <a href="/karriere/standorte">Standorte</a>';

        self::assertSame(
            [
                'https://www.muster-gmbh.example/karriere/',
                'https://karriere.muster-gmbh.example/de/career.html',
                'https://www.muster-gmbh.example/unternehmen/arbeiten-bei-der-muster-gmbh',
                'https://www.muster-gmbh.example/careers/team',
                'https://www.muster-gmbh.example/karriere/standorte',
            ],
            Firmenwebseite::weitereLinks($html, 'utf-8', 'https://www.muster-gmbh.example/', 'Buchhalter Kreditoren (m/w/d)'),
        );
        $kandidaten = Firmenwebseite::weitereKandidaten($html, 'utf-8', 'https://www.muster-gmbh.example/', 'Buchhalter Kreditoren (m/w/d)');
        self::assertSame(Firmenwebseite::RANG_UEBRIGE_KARRIERE, $kandidaten['https://www.muster-gmbh.example/careers/team']);
        self::assertGreaterThan(Firmenwebseite::RANG_KARRIERE, Firmenwebseite::RANG_UEBRIGE_KARRIERE);
    }

    /**
     * #364, Abnahmekriterium 1: Heißt die Übersicht „Arbeiten bei uns“, ist sie die Karriereseite selbst und kommt dran.
     */
    public function testDieUebersichtAuchAlsArbeitenBeiUns(): void
    {
        $html = '<a href="/arbeiten-bei-uns">Arbeiten bei uns</a> <a href="/ueber-uns/arbeiten-bei-uns.html">Jobs &amp; mehr</a> <a href="/produkte">Produkte</a>';

        self::assertSame(
            [
                'https://www.muster-gmbh.example/ueber-uns/arbeiten-bei-uns.html',
                'https://www.muster-gmbh.example/arbeiten-bei-uns',
            ],
            Firmenwebseite::weitereLinks($html, 'utf-8', 'https://www.muster-gmbh.example/', 'Buchhalter Kreditoren (m/w/d)'),
        );
        $kandidaten = Firmenwebseite::weitereKandidaten($html, 'utf-8', 'https://www.muster-gmbh.example/');
        self::assertSame(Firmenwebseite::RANG_KARRIERE, $kandidaten['https://www.muster-gmbh.example/arbeiten-bei-uns']);
    }

    public function testDieSeiteDerStelleAuchOhneHinweisAufKarriereImLink(): void
    {
        $html = '<a href="/de/buchhaltung-kreditoren-vollzeit">Buchhaltung Kreditoren</a> <a href="/de/software">Software</a>';

        self::assertSame(
            ['https://www.muster-gmbh.example/de/buchhaltung-kreditoren-vollzeit'],
            Firmenwebseite::weitereLinks($html, 'utf-8', 'https://www.muster-gmbh.example/', 'Buchhaltung Kreditoren in Vollzeit'),
        );
    }

    public function testOhneTitelKeineSeiteEinerStelle(): void
    {
        $html = '<a href="/jobs/lagerist">Lagerist (m/w/d)</a> <a href="/jobs">Alle Jobs</a>';

        self::assertSame(['https://www.muster-gmbh.example/jobs'], Firmenwebseite::weitereLinks($html, 'utf-8', 'https://www.muster-gmbh.example/'));
    }

    public function testDerFirmennameZaehltWieBeiDerselbenFirma(): void
    {
        self::assertTrue(Firmenwebseite::nenntFirma('Willkommen bei der MUSTER GmbH & Co. KG in Musterstadt!', 'Muster GmbH'));
        self::assertTrue(Firmenwebseite::nenntFirma('© 2026 Muster-Technik AG', 'Muster Technik'));
        self::assertFalse(Firmenwebseite::nenntFirma('Willkommen bei Mustermann & Söhne', 'Muster GmbH'), 'nur ganze Wörter');
        self::assertFalse(Firmenwebseite::nenntFirma('Ein ganz anderes Unternehmen', 'Muster GmbH'));
        self::assertFalse(Firmenwebseite::nenntFirma('Mail an bewerbung@muster-gmbh.example, siehe https://www.muster-gmbh.example/', 'Muster GmbH'), 'Mailadressen und Links zählen nicht');
    }

    /**
     * #363, K4: Endet der Firmenname der Anzeige auf den Ort der Stelle, genügt auf der Seite der Name ohne Ort, aber nur
     * mit Rechtsform.
     */
    public function testDerOrtAmEndeDesFirmennamensDarfFehlenWennDieRechtsformDasteht(): void
    {
        $orte = ['München'];

        self::assertTrue(Firmenwebseite::nenntFirma('© 2027 Muster GmbH', 'Muster GmbH München', $orte));
        self::assertTrue(Firmenwebseite::nenntFirma('Willkommen bei der MUSTER GMBH & Co. KG', 'Muster GmbH München', $orte));
        self::assertTrue(Firmenwebseite::nenntFirma('Muster GmbH München', 'Muster GmbH München', $orte), 'mit Ort wie bisher');
        self::assertTrue(Firmenwebseite::nenntFirma('Muster AG', 'Muster AG - München', $orte));
        self::assertFalse(Firmenwebseite::nenntFirma('Willkommen bei Muster', 'Muster GmbH München', $orte), 'ohne Rechtsform nicht');
        self::assertFalse(Firmenwebseite::nenntFirma('Arbeiten nach diesem Muster', 'Muster GmbH München', $orte));
        self::assertFalse(Firmenwebseite::nenntFirma('Die Muster Consulting GmbH', 'Muster GmbH München', $orte), 'eine andere Firma');
        self::assertFalse(Firmenwebseite::nenntFirma('© 2027 Muster GmbH', 'Muster GmbH München', ['Berlin']), 'nur der Ort der Stelle');
        self::assertFalse(Firmenwebseite::nenntFirma('© 2027 Muster GmbH', 'Muster GmbH München'), 'ohne Ort wie bisher');
        self::assertFalse(Firmenwebseite::nenntFirma('Willkommen bei Muster', 'Muster München', $orte), 'ohne Rechtsform in der Anzeige genügt der Name ohne Ort nie');
    }
}

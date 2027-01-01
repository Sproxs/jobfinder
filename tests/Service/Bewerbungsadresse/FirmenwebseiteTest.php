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
            ['https://www.muster-gmbh.example/karriere', 'https://www.muster-gmbh.example/ueber/kontakt.html', 'https://jobs.muster-gmbh.example/offene-stellen'],
            Firmenwebseite::weitereLinks($html, 'utf-8', 'https://www.muster-gmbh.example/ueber/start'),
        );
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

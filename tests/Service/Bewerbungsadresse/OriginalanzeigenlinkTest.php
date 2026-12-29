<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Originalanzeigenlink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Welcher Link als Originalanzeige der Firma abgerufen wird (#300, Konzept § 4.12): nur der Link der Anzeige selbst
 * (die externe URL der BA oder der Link einer manuellen Anzeige) oder ein Link im Anzeigentext, und nur aus Anzeigen,
 * die der Jobsuchende sehen darf. LinkedIn, StepStone, Indeed und Arbeitnow werden nie abgerufen, die Jobbörse der BA
 * auch nicht.
 */
final class OriginalanzeigenlinkTest extends TestCase
{
    public function testExterneUrlDerBa(): void
    {
        $stelle = self::stelle('Wir freuen uns auf dich.');
        $ba = self::ba($stelle, 'https://karriere.firma.example/jobs/4711');

        $link = Originalanzeigenlink::fuer($stelle->fuerAlle());

        self::assertNotNull($link);
        self::assertSame($ba, $link->anzeige);
        self::assertSame('https://karriere.firma.example/jobs/4711', $link->url);
    }

    public function testOhneExterneUrlEinLinkImText(): void
    {
        $stelle = self::stelle("Mehr über uns: https://www.firma.example/ueber-uns\n\nJetzt bewerben: https://karriere.firma.example/stelle/4711.");
        $ba = self::ba($stelle, 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1');

        $link = Originalanzeigenlink::fuer($stelle->fuerAlle());

        self::assertNotNull($link);
        self::assertSame($ba, $link->anzeige);
        // Ein Link mit Bezug auf Bewerbung oder Stelle geht vor; der Punkt am Satzende gehört nicht dazu.
        self::assertSame('https://karriere.firma.example/stelle/4711', $link->url);
    }

    public function testSonstDerErsteLinkImText(): void
    {
        $stelle = self::stelle('Wer wir sind: [Firma](https://www.firma.example/), dazu https://www.firma.example/team');
        self::ba($stelle, null);

        self::assertSame('https://www.firma.example/', Originalanzeigenlink::fuer($stelle->fuerAlle())?->url);
    }

    public function testOhneLinkNichts(): void
    {
        $stelle = self::stelle('Bewerbung über die Jobbörse.');
        self::ba($stelle, 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1');

        self::assertNull(Originalanzeigenlink::fuer($stelle->fuerAlle()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function gesperrt(): iterable
    {
        yield 'LinkedIn' => ['https://www.linkedin.com/jobs/view/4711/'];
        yield 'LinkedIn-Kurzlink' => ['https://lnkd.in/abc'];
        yield 'StepStone' => ['https://www.stepstone.de/stellenangebote--4711.html'];
        yield 'StepStone-Weiterleitung' => ['https://click.stepstone.de/abc'];
        yield 'Indeed' => ['https://de.indeed.com/viewjob?jk=4711'];
        yield 'Indeed.de' => ['https://www.indeed.de/job/4711'];
        yield 'Arbeitnow' => ['https://www.arbeitnow.com/jobs/companies/firma/4711'];
        yield 'Jobbörse der BA' => ['https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1'];
        yield 'Großschreibung' => ['https://WWW.LinkedIn.COM/jobs/view/4711/'];
        yield 'Datei' => ['https://www.firma.example/stelle.pdf'];
        yield 'kein http' => ['ftp://www.firma.example/stelle'];
    }

    #[DataProvider('gesperrt')]
    public function testGesperrteLinksWerdenNieGewaehlt(string $url): void
    {
        self::assertFalse(Originalanzeigenlink::istErlaubt($url));

        $stelle = self::stelle('Bewirb dich hier: '.$url);
        self::ba($stelle, $url);
        self::assertNull(Originalanzeigenlink::fuer($stelle->fuerAlle()));
    }

    public function testErlaubt(): void
    {
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://karriere.firma.example/jobs/4711'));
        // Nur ganze Domains: Ein Host, der nur so endet, ist nicht gesperrt.
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://www.meinlinkedin.com.example/jobs'));
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://notindeed.com/jobs'));
    }

    public function testAnzeigenAusMailsUndArbeitnowWerdenNieAbgerufen(): void
    {
        $jobsuchender = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        foreach ([Anzeige::QUELLE_ARBEITNOW, Anzeige::QUELLE_LINKEDIN, Anzeige::QUELLE_STEPSTONE, Anzeige::QUELLE_INDEED] as $quelle) {
            $stelle = self::stelle('Bewerbung: https://karriere.firma.example/jobs/4711');
            $privat = Anzeige::QUELLE_ARBEITNOW === $quelle ? null : $jobsuchender;
            $anzeige = new Anzeige($stelle, $quelle, $quelle.'-1', new \DateTimeImmutable('2026-12-29'), $privat);
            $anzeige->setUrl('https://karriere.firma.example/jobs/4711');

            self::assertNull(Originalanzeigenlink::fuer($stelle->fuer($jobsuchender)), $quelle);
        }
    }

    public function testManuelleAnzeigeNurFuerIhrenJobsuchenden(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable('2026-12-01'));
        $stelle = self::stelle(null);
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-ben', new \DateTimeImmutable('2026-12-29'), $ben);
        $manuell->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', 'Text ohne Link');
        $manuell->setUrl('https://karriere.firma.example/jobs/4711');

        self::assertSame($manuell, Originalanzeigenlink::fuer($stelle->fuer($ben))?->anzeige);
        self::assertNull(Originalanzeigenlink::fuer($stelle->fuer($anna)));
    }

    public function testVerschwundeneAnzeigeZaehltNicht(): void
    {
        $stelle = self::stelle('Text');
        $ba = self::ba($stelle, 'https://karriere.firma.example/jobs/4711');
        $ba->alsVerschwundenMarkieren(new \DateTimeImmutable('2026-12-29'));

        self::assertNull(Originalanzeigenlink::fuer($stelle->fuerAlle()));
    }

    private static function stelle(?string $text): Stelle
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29'));
        if (null !== $text) {
            $stelle->setBeschreibung($text, new \DateTimeImmutable('2026-12-29'));
        }

        return $stelle;
    }

    private static function ba(Stelle $stelle, ?string $url): Anzeige
    {
        $anzeige = new Anzeige($stelle, 'ba', '10000-1', new \DateTimeImmutable('2026-12-29'));
        $anzeige->setUrl($url);

        return $anzeige;
    }
}

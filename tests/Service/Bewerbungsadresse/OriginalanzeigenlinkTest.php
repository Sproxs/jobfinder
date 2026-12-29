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
 * (die externe URL der BA oder der Link einer manuellen Anzeige) oder ein Link in ihrem eigenen Text, und nur aus Anzeigen,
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
        $text = "Mehr über uns: https://www.firma.example/ueber-uns\n\nJetzt bewerben: https://karriere.firma.example/stelle/4711.";
        $stelle = self::stelle($text);
        $ba = self::ba($stelle, 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1', $text);

        $link = Originalanzeigenlink::fuer($stelle->fuerAlle());

        self::assertNotNull($link);
        self::assertSame($ba, $link->anzeige);
        // Ein Link mit Bezug auf Bewerbung oder Stelle geht vor; der Punkt am Satzende gehört nicht dazu.
        self::assertSame('https://karriere.firma.example/stelle/4711', $link->url);
    }

    public function testSonstDerErsteLinkImText(): void
    {
        $text = 'Wer wir sind: [Firma](https://www.firma.example/), dazu https://www.firma.example/team';
        $stelle = self::stelle($text);
        self::ba($stelle, null, $text);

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
        // Die Marken unabhängig von der Länderdomain
        yield 'StepStone Belgien' => ['https://www.stepstone.be/stellenangebote--4711.html'];
        yield 'StepStone Niederlande' => ['https://www.stepstone.nl/vacature--4711.html'];
        yield 'StepStone Frankreich' => ['https://www.stepstone.fr/offres-emploi--4711.html'];
        yield 'Indeed Großbritannien' => ['https://uk.indeed.co.uk/viewjob?jk=4711'];
        yield 'Indeed ohne Subdomain' => ['https://indeed.co.uk/viewjob?jk=4711'];
        yield 'Indeed Frankreich' => ['https://fr.indeed.fr/viewjob?jk=4711'];
        yield 'Indeed Schweiz' => ['https://ch.indeed.ch/viewjob?jk=4711'];
        yield 'Indeed Niederlande' => ['https://www.indeed.nl/viewjob?jk=4711'];
        yield 'Indeed Australien' => ['https://au.indeed.com.au/viewjob?jk=4711'];
        yield 'LinkedIn China' => ['https://www.linkedin.cn/jobs/view/4711/'];
        yield 'Arbeitnow andere Domain' => ['https://www.arbeitnow.de/jobs/4711'];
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
        self::ba($stelle, $url, 'Bewirb dich hier: '.$url);
        self::assertNull(Originalanzeigenlink::fuer($stelle->fuerAlle()));
    }

    public function testErlaubt(): void
    {
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://karriere.firma.example/jobs/4711'));
        // Nur ganze Domains: Ein Host, der nur so endet, ist nicht gesperrt.
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://www.meinlinkedin.com.example/jobs'));
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://notindeed.com/jobs'));
        // Die Marke als Subdomain einer fremden Domain ist nicht gesperrt.
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://indeed.firma.example/jobs'));
        self::assertTrue(Originalanzeigenlink::istErlaubt('https://stepstone.karriere-portal.de/jobs'));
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

    /**
     * Mangel 1 der Prüfung von PR #311: Der Link im Text stammt aus dem Text genau der Anzeige, an der das Ergebnis
     * gespeichert wird. Sonst landete ein Link aus Annas privatem Text als Ergebnis an der öffentlichen BA-Anzeige, und
     * Ben sähe ihn samt Adressen.
     */
    public function testLinkImTextNurAusDemTextDerAnzeigeAnDerGespeichertWird(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable('2026-12-01'));
        $stelle = self::stelle(null);
        self::ba($stelle, 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1');
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-anna', new \DateTimeImmutable('2026-12-29'), $anna);
        $manuell->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', 'Bewerbung: https://karriere.firma.example/jobs/anna');

        $link = Originalanzeigenlink::fuer($stelle->fuer($anna));
        self::assertNotNull($link);
        self::assertSame($manuell, $link->anzeige, 'nicht an der BA-Anzeige, die alle sehen');
        self::assertSame('https://karriere.firma.example/jobs/anna', $link->url);
        self::assertNull(Originalanzeigenlink::fuer($stelle->fuer($ben)));
    }

    public function testEinLinkImEigenenTextDerBaAnzeigeGiltFuerAlleUndStehtAnIhr(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        $stelle = self::stelle(null);
        $ba = self::ba($stelle, 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1', 'Jetzt bewerben: https://karriere.firma.example/jobs/ba');
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-anna', new \DateTimeImmutable('2026-12-29'), $anna);
        $manuell->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', 'Bewerbung: https://karriere.firma.example/jobs/anna');

        $link = Originalanzeigenlink::fuer($stelle->fuer($anna));
        self::assertNotNull($link);
        self::assertSame($ba, $link->anzeige);
        self::assertSame('https://karriere.firma.example/jobs/ba', $link->url);

        // Ein zweites Konto ohne eigene Anzeige bekommt denselben Link an derselben Anzeige: höchstens ein Abruf.
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable('2026-12-01'));
        $fuerBen = Originalanzeigenlink::fuer($stelle->fuer($ben));
        self::assertNotNull($fuerBen);
        self::assertSame($ba, $fuerBen->anzeige);
        self::assertSame('https://karriere.firma.example/jobs/ba', $fuerBen->url);
    }

    public function testKeinLinkAusDemTextEinerAnderenQuelle(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        // Die Beschreibung der Stelle stammt von Arbeitnow, die BA-Anzeige hat keinen eigenen Text.
        $stelle = self::stelle('Bewirb dich: https://karriere.firma.example/jobs/4711');
        self::ba($stelle, null);
        new Anzeige($stelle, Anzeige::QUELLE_ARBEITNOW, 'arbeitnow-1', new \DateTimeImmutable('2026-12-29'));
        // Annas Anzeige aus einer Mail: Ihr Ausschnitt zählt auch nicht.
        $mail = new Anzeige($stelle, Anzeige::QUELLE_LINKEDIN, 'linkedin-1', new \DateTimeImmutable('2026-12-29'), $anna);
        $mail->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', 'Mehr: https://karriere.firma.example/jobs/mail');

        self::assertNull(Originalanzeigenlink::fuer($stelle->fuerAlle()));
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

    /**
     * Eine Anzeige der BA; ihr eigener Text steht wie beim Abruf in den Details der Rohdaten.
     */
    private static function ba(Stelle $stelle, ?string $url, ?string $text = null): Anzeige
    {
        $anzeige = new Anzeige($stelle, 'ba', '10000-1', new \DateTimeImmutable('2026-12-29'));
        $anzeige->setUrl($url);
        if (null !== $text) {
            $anzeige->setRohdaten(['suche' => [], 'details' => ['stellenangebotsBeschreibung' => $text]]);
        }

        return $anzeige;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\RobotsTxt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * robots.txt nach RFC 9309 (#300, Konzept § 4.12): Gruppe des Jobfinders, sonst „*“; die längste passende Regel
 * gilt, bei gleicher Länge Allow; „*“ und „$“ in Pfaden.
 */
final class RobotsTxtTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function faelle(): iterable
    {
        yield 'leere Datei erlaubt alles' => ['', '/jobs/1', true];
        yield 'Disallow ohne Pfad erlaubt alles' => ["User-agent: *\nDisallow:", '/jobs/1', true];
        yield 'alles verboten' => ["User-agent: *\nDisallow: /", '/jobs/1', false];
        yield 'nur anderer Pfad verboten' => ["User-agent: *\nDisallow: /intern/", '/jobs/1', true];
        yield 'Präfix verboten' => ["User-agent: *\nDisallow: /jobs", '/jobs/1', false];
        yield 'längere Allow-Regel gewinnt' => ["User-agent: *\nDisallow: /jobs\nAllow: /jobs/1", '/jobs/1', true];
        yield 'längere Disallow-Regel gewinnt' => ["User-agent: *\nAllow: /jobs\nDisallow: /jobs/1", '/jobs/1', false];
        yield 'bei gleicher Länge Allow' => ["User-agent: *\nDisallow: /jobs\nAllow: /jobs", '/jobs/1', true];
        yield 'Stern im Pfad' => ["User-agent: *\nDisallow: /*.pdf", '/unterlagen/stelle.pdf', false];
        yield 'Stern im Pfad, anderer Pfad' => ["User-agent: *\nDisallow: /*.pdf", '/jobs/1', true];
        yield 'Dollar am Ende' => ["User-agent: *\nDisallow: /jobs$", '/jobs', false];
        yield 'Dollar am Ende, längerer Pfad' => ["User-agent: *\nDisallow: /jobs$", '/jobs/1', true];
        yield 'Query zählt zum Pfad' => ["User-agent: *\nDisallow: /*?druck=", '/jobs/1?druck=1', false];
        yield 'eigene Gruppe geht vor *' => ["User-agent: *\nDisallow: /\n\nUser-agent: Jobfinder\nAllow: /", '/jobs/1', true];
        yield 'eigene Gruppe verbietet' => ["User-agent: *\nAllow: /\n\nUser-agent: jobfinder\nDisallow: /jobs", '/jobs/1', false];
        yield 'fremde Gruppe gilt nicht' => ["User-agent: Googlebot\nDisallow: /", '/jobs/1', true];
        yield 'mehrere User-agent-Zeilen in einer Gruppe' => ["User-agent: Googlebot\nUser-agent: *\nDisallow: /jobs", '/jobs/1', false];
        yield 'mehrere Gruppen für * werden zusammengelegt' => ["User-agent: *\nDisallow: /a\n\nUser-agent: *\nDisallow: /jobs", '/jobs/1', false];
        yield 'Kommentare und Großschreibung' => ["# robots\nUSER-AGENT: * # alle\nDISALLOW: /jobs # nein", '/jobs/1', false];
        yield 'Sitemap und unbekannte Zeilen stören nicht' => ["Sitemap: https://www.firma.example/sitemap.xml\nUser-agent: *\nCrawl-delay: 10\nDisallow: /jobs", '/jobs/1', false];
        yield 'Windows-Zeilenenden' => ["User-agent: *\r\nDisallow: /jobs\r\n", '/jobs/1', false];
        yield 'Regeln vor jeder User-agent-Zeile zählen nicht' => ["Disallow: /\nUser-agent: *\nAllow: /", '/jobs/1', true];
        yield 'Byte-Order-Mark' => ["\u{FEFF}User-agent: *\nDisallow: /", '/jobs/1', false];
        yield 'Prozentkodierung' => ["User-agent: *\nDisallow: /stellen/%C3%BC", '/stellen/ü', false];
    }

    #[DataProvider('faelle')]
    public function testErlaubt(string $inhalt, string $pfad, bool $erwartet): void
    {
        self::assertSame($erwartet, RobotsTxt::erlaubt($inhalt, 'Jobfinder', $pfad));
    }

    public function testPfadAusUrl(): void
    {
        self::assertSame('/jobs/1?a=b', RobotsTxt::pfad('https://www.firma.example/jobs/1?a=b#teil'));
        self::assertSame('/', RobotsTxt::pfad('https://www.firma.example'));
    }

    public function testAdresseDerRobotsTxt(): void
    {
        self::assertSame('https://www.firma.example/robots.txt', RobotsTxt::adresse('https://www.firma.example/jobs/1?a=b'));
        self::assertSame('http://firma.example:8080/robots.txt', RobotsTxt::adresse('http://Firma.example:8080/x'));
        self::assertNull(RobotsTxt::adresse('mailto:jobs@firma.example'));
    }
}

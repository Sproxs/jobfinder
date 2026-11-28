<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Service\Sichtung\Keywordregel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class KeywordregelTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function treffer(): iterable
    {
        yield 'Beispiel aus dem Ticket: mitten im Wort' => ['Entwickler', 'Softwareentwickler (m/w/d)'];
        yield 'Beispiel aus dem Ticket: klein gegen groß, im Bindestrichwort' => ['php', 'Fullstack-PHP-Entwickler'];
        yield 'Beispiel aus dem Ticket: Java in JavaScript' => ['Java', 'Frontend-Entwickler JavaScript'];
        yield 'groß gegen klein' => ['SAP', 'Berater für sap-Module'];
        yield 'Umlaute ohne Groß/klein' => ['ÄRZTIN', 'Fachärztin für Allgemeinmedizin'];
        yield 'ß gegen SS in Großbuchstaben' => ['Straßenbau', 'BAULEITER STRASSENBAU'];
        yield 'am Textanfang' => ['Senior', 'Senior Developer'];
        yield 'am Textende' => ['Developer', 'Senior Developer'];
        yield 'Phrase' => ['Software Engineer', 'Senior Software Engineer Backend'];
        yield 'Phrase über Zeilenumbruch und doppelte Leerzeichen' => ['Software Engineer', "Wir suchen einen Software\n  Engineer"];
        yield 'Phrase mit geschütztem Leerzeichen' => ['Software Engineer', "Software\u{00A0}Engineer"];
        yield 'Phrase mitten in Wörtern' => ['ware Eng', 'Software Engineer'];
        yield 'Sonderzeichen wörtlich' => ['C++', 'Entwickler C++/Qt'];
        yield 'Punkt wörtlich' => ['.NET', 'Senior .NET Developer'];
    }

    #[DataProvider('treffer')]
    public function testTrifft(string $keyword, string $text): void
    {
        self::assertTrue((new Keywordregel())->trifft($keyword, $text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function keineTreffer(): iterable
    {
        yield 'nicht enthalten' => ['PHP', 'Java-Entwickler'];
        yield 'Phrase nur in anderer Reihenfolge' => ['Software Engineer', 'Engineer für Software'];
        yield 'Phrase mit Bindestrich statt Leerzeichen' => ['Software Engineer', 'Software-Engineer'];
        yield 'Phrase ohne Leerzeichen' => ['Software Engineer', 'SoftwareEngineer'];
        yield 'Wörter einzeln enthalten, aber getrennt' => ['Software Engineer', 'Software Developer, kein Engineer'];
        yield 'Punkt ist kein Platzhalter' => ['.NET', 'ASPXNET'];
        yield 'leerer Text' => ['PHP', ''];
    }

    #[DataProvider('keineTreffer')]
    public function testTrifftNicht(string $keyword, string $text): void
    {
        self::assertFalse((new Keywordregel())->trifft($keyword, $text));
    }

    public function testLeeresKeywordTrifftNie(): void
    {
        self::assertFalse((new Keywordregel())->trifft('', 'Softwareentwickler'));
        self::assertFalse((new Keywordregel())->trifft('   ', 'Software Entwickler'));
    }

    public function testErstesTreffendesKeywordInTitelOderBeschreibung(): void
    {
        $regel = new Keywordregel();

        self::assertSame('Java', $regel->erstesTreffendes(['Python', 'Java'], 'Fullstack-Entwickler', 'Wir arbeiten mit JavaScript.'));
        self::assertSame('Python', $regel->erstesTreffendes(['Python', 'Java'], 'Python- und Java-Entwickler', null));
        self::assertNull($regel->erstesTreffendes(['Go'], 'PHP-Entwickler', null));
        self::assertNull($regel->erstesTreffendes([], 'PHP-Entwickler', 'Alles'));
    }

    public function testTrifftNichtUeberDieGrenzeZwischenTitelUndBeschreibung(): void
    {
        self::assertNull((new Keywordregel())->erstesTreffendes(['Engineer Wir'], 'Software Engineer', 'Wir suchen'));
    }

    public function testTreffendeImTitel(): void
    {
        self::assertSame(
            ['Senior', 'Lead'],
            (new Keywordregel())->treffende(['Senior', 'Werkstudent', 'Lead'], 'Senior Team Lead PHP'),
        );
    }
}

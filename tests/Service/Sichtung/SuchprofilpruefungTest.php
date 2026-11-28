<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Service\Sichtung\Suchprofilpruefung;
use App\Service\Suchprofil\SuchprofilAngaben;
use PHPUnit\Framework\TestCase;

final class SuchprofilpruefungTest extends TestCase
{
    public function testBestehtMitKeywordImTitel(): void
    {
        self::assertSame([], self::pruefen(['PHP'], [], 'Fullstack-PHP-Entwickler', null));
    }

    public function testBestehtMitKeywordNurInDerBeschreibung(): void
    {
        self::assertSame([], self::pruefen(['Symfony'], [], 'Backend-Entwickler', 'Wir arbeiten mit PHP und Symfony.'));
    }

    public function testEinTreffendesKeywordGenuegt(): void
    {
        self::assertSame([], self::pruefen(['Go', 'Rust', 'PHP'], [], 'PHP-Entwickler', null));
    }

    public function testScheitertOhneTreffendesKeyword(): void
    {
        self::assertSame(
            ['Kein Keyword in Titel oder Beschreibung'],
            self::pruefen(['Python', 'Go'], [], 'PHP-Entwickler', 'Wir arbeiten mit Symfony.'),
        );
    }

    public function testAusschlussKeywordImTitelLaesstScheitern(): void
    {
        self::assertSame(
            ['Ausschluss-Keyword „Senior“ im Titel'],
            self::pruefen(['PHP'], ['Senior'], 'Senior PHP Developer', null),
        );
    }

    public function testAusschlussKeywordTrifftWieEinKeywordMittenImWortOhneGrossKlein(): void
    {
        self::assertSame(
            ['Ausschluss-Keyword „lead“ im Titel'],
            self::pruefen(['PHP'], ['lead'], 'PHP-Teamleader', null),
        );
    }

    public function testAusschlussKeywordInDerBeschreibungLaesstNichtScheitern(): void
    {
        self::assertSame([], self::pruefen(['PHP'], ['Senior'], 'PHP Developer', 'Du arbeitest eng mit unseren Senior-Entwicklern zusammen.'));
    }

    public function testNenntAlleGruende(): void
    {
        self::assertSame(
            [
                'Kein Keyword in Titel oder Beschreibung',
                'Ausschluss-Keyword „Senior“ im Titel',
                'Ausschluss-Keyword „Lead“ im Titel',
            ],
            self::pruefen(['Python'], ['Senior', 'Werkstudent', 'Lead'], 'Senior Lead Java Developer', null),
        );
    }

    /**
     * @param list<string> $keywords
     * @param list<string> $ausschlussKeywords
     *
     * @return list<string>
     */
    private static function pruefen(array $keywords, array $ausschlussKeywords, string $titel, ?string $beschreibung): array
    {
        $am = new \DateTimeImmutable('2026-11-28 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Test';
        $angaben->keywords = $keywords;
        $angaben->ausschlussKeywords = $ausschlussKeywords;
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil(new Jobsuchender('a@example.org', $am), $am);
        $suchprofil->aendern($angaben, $am);

        $stelle = new Stelle('Beispiel GmbH', $titel, $am);
        $stelle->setBeschreibung($beschreibung);

        return (new Suchprofilpruefung())->gruende($suchprofil, $stelle);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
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

    public function testOrtsgrundStehtVorDenKeywordGruenden(): void
    {
        $suchprofil = self::suchprofilMitWohnortAugsburg(['Python'], RemoteModus::Egal, 30);
        $stelle = self::stelleInMuenchen(Arbeitsmodell::Unbekannt);

        self::assertSame(
            ['59 km entfernt (Umkreis 30 km), Arbeitsmodell unbekannt', 'Kein Keyword in Titel oder Beschreibung'],
            (new Suchprofilpruefung())->gruende($suchprofil, $stelle),
        );
    }

    public function testRemoteStelleAusserhalbDesUmkreisesBesteht(): void
    {
        $suchprofil = self::suchprofilMitWohnortAugsburg(['PHP'], RemoteModus::Egal, 30);

        self::assertSame([], (new Suchprofilpruefung())->gruende($suchprofil, self::stelleInMuenchen(Arbeitsmodell::Remote)));
    }

    public function testImUmkreisBestehtAuchMitUnbekanntemArbeitsmodell(): void
    {
        $suchprofil = self::suchprofilMitWohnortAugsburg(['PHP'], RemoteModus::Egal, 60);

        self::assertSame([], (new Suchprofilpruefung())->gruende($suchprofil, self::stelleInMuenchen(Arbeitsmodell::Unbekannt)));
    }

    public function testSichtungsergebnisEnthaeltDieEntfernungAuchOhneAktivesSuchprofil(): void
    {
        $suchprofil = self::suchprofilMitWohnortAugsburg(['PHP'], RemoteModus::Egal, 30);
        $pruefung = new Suchprofilpruefung();
        $stelle = self::stelleInMuenchen(Arbeitsmodell::Unbekannt);

        self::assertSame(59, $pruefung->sichtungsergebnis($suchprofil->getJobsuchender(), [], $stelle)->entfernungKm);
    }

    public function testSichtungsergebnisOhneKoordinatenHatKeineEntfernung(): void
    {
        $suchprofil = self::suchprofilMitWohnortAugsburg(['PHP'], RemoteModus::Egal, 30);
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-11-28 10:00:00'));
        $stelle->ortHinzufuegen('München', null, null, null);

        self::assertNull((new Suchprofilpruefung())->sichtungsergebnis($suchprofil->getJobsuchender(), [], $stelle)->entfernungKm);
    }

    /**
     * Suchprofil eines Jobsuchenden mit Wohnort Augsburg (59 km bis zur Stelle aus stelleInMuenchen()).
     *
     * @param list<string> $keywords
     */
    private static function suchprofilMitWohnortAugsburg(array $keywords, RemoteModus $modus, ?int $umkreisKm): Suchprofil
    {
        $am = new \DateTimeImmutable('2026-11-28 10:00:00');
        $jobsuchender = new Jobsuchender('a@example.org', $am);
        $jobsuchender->setWohnort('Augsburg', 48.3705449, 10.8979522);
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Test';
        $angaben->keywords = $keywords;
        $angaben->remoteModus = $modus;
        $angaben->umkreisKm = $umkreisKm;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        return $suchprofil;
    }

    private static function stelleInMuenchen(Arbeitsmodell $arbeitsmodell): Stelle
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-11-28 10:00:00'));
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);
        $stelle->setArbeitsmodell($arbeitsmodell);

        return $stelle;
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

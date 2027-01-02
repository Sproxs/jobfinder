<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Bewerbungsadresse\Webseitensuche;
use App\Service\Llm\ApiKeyVerschluesselung;
use PHPUnit\Framework\TestCase;

/**
 * Die richtige Ursache in der Detailansicht (#363, Regel 6): je Seite „gelesen“, „nicht erreichbar“, „von der Firma
 * nicht erlaubt“ oder „nicht lesbar“, und je ein eigener Satz, wenn keine Seite gelesen wurde, die Seiten kaum Text
 * ergaben oder keine den Firmennamen nennt; auch für Suchen, die vor #363 gespeichert wurden.
 */
final class WebseitensucheHinweisTest extends TestCase
{
    private const string SCHLUESSEL = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';
    private const string A = 'https://www.muster-gmbh.example/';
    private const string B = 'https://www.muster-gmbh.example/karriere';

    public function testJeSeiteDerZustand(): void
    {
        self::assertSame('gelesen', new Webseite(self::A, Abrufergebnis::Gelesen, true)->zustand());
        self::assertSame('nicht erreichbar', new Webseite(self::A, Abrufergebnis::Fehlgeschlagen)->zustand());
        self::assertSame('von der Firma nicht erlaubt', new Webseite(self::A, Abrufergebnis::RobotsVerboten)->zustand());
        self::assertSame('nicht lesbar', new Webseite(self::A, Abrufergebnis::Gelesen, nichtLesbar: true)->zustand());
    }

    public function testAlleAbrufeGescheitert(): void
    {
        self::assertSame(
            'Keine Seite der Firma war erreichbar; gelesen wurde keine, deshalb gilt von dort keine Adresse.',
            self::suche([new Webseite(self::A, Abrufergebnis::Fehlgeschlagen), new Webseite(self::B, Abrufergebnis::Fehlgeschlagen)])->hinweis(),
        );
    }

    public function testAlleVerboten(): void
    {
        self::assertSame(
            'Die Firma erlaubt den Abruf ihrer Seiten nicht (robots.txt); gelesen wurde keine, deshalb gilt von dort keine Adresse.',
            self::suche([new Webseite(self::A, Abrufergebnis::RobotsVerboten)])->hinweis(),
        );
    }

    public function testGemischt(): void
    {
        self::assertSame(
            'Keine Seite der Firma wurde gelesen: Einige waren nicht erreichbar, bei den übrigen erlaubt die Firma den Abruf nicht (robots.txt). Von dort gilt keine Adresse.',
            self::suche([new Webseite(self::A, Abrufergebnis::RobotsVerboten), new Webseite(self::B, Abrufergebnis::Fehlgeschlagen)])->hinweis(),
        );
    }

    public function testKaumText(): void
    {
        self::assertSame(
            'Die abgerufenen Seiten ergaben kaum Text (vielleicht laden sie ihn erst per JavaScript) und nennen den Firmennamen nicht; von dort gilt keine Adresse.',
            self::suche([new Webseite(self::A, Abrufergebnis::Gelesen, nichtLesbar: true), new Webseite(self::B, Abrufergebnis::Gelesen, nichtLesbar: true)])->hinweis(),
        );
    }

    /** Waren daneben Seiten nicht erreichbar oder verboten, sagt der Satz das auch (Hinweis der Mängelliste PR #367, 5. Prüfung). */
    public function testKaumTextUndNichtGelesen(): void
    {
        $erwartet = 'Die gelesenen Seiten ergaben kaum Text (vielleicht laden sie ihn erst per JavaScript) und nennen den Firmennamen nicht, die übrigen waren nicht erreichbar oder von der Firma nicht erlaubt; von dort gilt keine Adresse.';

        self::assertSame($erwartet, self::suche([new Webseite(self::A, Abrufergebnis::Gelesen, nichtLesbar: true), new Webseite(self::B, Abrufergebnis::Fehlgeschlagen)])->hinweis());
        self::assertSame($erwartet, self::suche([new Webseite(self::A, Abrufergebnis::Gelesen, nichtLesbar: true), new Webseite(self::B, Abrufergebnis::RobotsVerboten)])->hinweis());
    }

    public function testFirmaNichtGenannt(): void
    {
        $erwartet = 'Keine gelesene Seite nennt den Firmennamen; ob sie zur Firma gehören, ist unklar, deshalb gilt keine Adresse von dort.';

        self::assertSame($erwartet, self::suche([new Webseite(self::A, Abrufergebnis::Gelesen), new Webseite(self::B, Abrufergebnis::Fehlgeschlagen)])->hinweis());
        self::assertSame($erwartet, self::suche([new Webseite(self::A, Abrufergebnis::Gelesen), new Webseite(self::B, Abrufergebnis::Gelesen, nichtLesbar: true)])->hinweis(), 'eine Seite mit Text genügt für diesen Satz');
    }

    public function testKeineSeiteAbgerufen(): void
    {
        self::assertSame('Es wurde keine Seite der Firma abgerufen; von dort gilt keine Adresse.', self::suche([])->hinweis());
    }

    /**
     * Vor #363 gespeicherte Suchen kennen „nicht lesbar“ nicht; je Seite liegt das Ergebnis aber vor, und danach richtet
     * sich der Satz.
     */
    public function testVorDemDeploymentGespeicherteSuchen(): void
    {
        $verschluesselung = new ApiKeyVerschluesselung(self::SCHLUESSEL);
        $ablage = new Webseitenablage($verschluesselung);
        $saetze = [];
        foreach ([
            [['ergebnis' => 'fehlgeschlagen', 'firma_genannt' => false], ['ergebnis' => 'fehlgeschlagen', 'firma_genannt' => false]],
            [['ergebnis' => 'robots_verboten', 'firma_genannt' => false]],
            [['ergebnis' => 'robots_verboten', 'firma_genannt' => false], ['ergebnis' => 'fehlgeschlagen', 'firma_genannt' => false]],
            [['ergebnis' => 'gelesen', 'firma_genannt' => false], ['ergebnis' => 'fehlgeschlagen', 'firma_genannt' => false]],
        ] as $seiten) {
            $anzeige = self::anzeige();
            $anzeige->webseitensucheSetzen($verschluesselung->verschluesseln(json_encode([
                'format' => 1, 'stand' => 'abgerufen', 'links' => [self::A], 'mit_websuche' => true, 'abgerufen_am' => '2026-12-31T10:00:00+01:00',
                'seiten' => array_map(static fn (array $seite): array => ['url' => self::A, ...$seite], $seiten),
                'portal_verlangt' => false, 'funde' => [], 'auswahl' => ['stand' => 'regeln', 'adresse' => null, 'begruendung' => null, 'sichtung' => null, 'seit' => null, 'erneut_ab' => null],
            ], \JSON_THROW_ON_ERROR)));

            $suche = $ablage->lesen($anzeige);
            self::assertNotNull($suche);
            $saetze[] = $suche->hinweis();
        }

        self::assertSame([
            'Keine Seite der Firma war erreichbar; gelesen wurde keine, deshalb gilt von dort keine Adresse.',
            'Die Firma erlaubt den Abruf ihrer Seiten nicht (robots.txt); gelesen wurde keine, deshalb gilt von dort keine Adresse.',
            'Keine Seite der Firma wurde gelesen: Einige waren nicht erreichbar, bei den übrigen erlaubt die Firma den Abruf nicht (robots.txt). Von dort gilt keine Adresse.',
            'Keine gelesene Seite nennt den Firmennamen; ob sie zur Firma gehören, ist unklar, deshalb gilt keine Adresse von dort.',
        ], $saetze);
    }

    public function testNichtLesbarWirdGespeichert(): void
    {
        $ablage = new Webseitenablage(new ApiKeyVerschluesselung(self::SCHLUESSEL));
        $anzeige = self::anzeige();
        $fund = new Adressfund('jobs@muster-gmbh.example', Adresseinordnung::ZumBewerben, 'Bewerbung an jobs@muster-gmbh.example', false, Fundort::Webseite);
        $ablage->speichern($anzeige, Webseitensuche::abrufOffen(7, new \DateTimeImmutable('2026-12-31 10:00:00'), [self::A], true)
            ->abgerufen(new \DateTimeImmutable('2026-12-31 10:00:00'), [new Webseite(self::A, Abrufergebnis::Gelesen, true), new Webseite(self::B, Abrufergebnis::Gelesen, false, true)], new Adressergebnis([$fund], false), []));

        $seiten = ($ablage->lesen($anzeige) ?? self::fail())->seiten;

        self::assertSame(['gelesen', 'nicht lesbar'], array_map(static fn (Webseite $seite): string => $seite->zustand(), $seiten));
    }

    /** #365, Regel 3: Der Bewerbungslink von der Webseite wird mitgespeichert; ältere Suchen haben keinen. */
    public function testBewerbungslinkWirdGespeichert(): void
    {
        $ablage = new Webseitenablage(new ApiKeyVerschluesselung(self::SCHLUESSEL));
        $anzeige = self::anzeige();
        $ablage->speichern($anzeige, Webseitensuche::abrufOffen(7, new \DateTimeImmutable('2026-12-31 10:00:00'), [self::A], true)
            ->abgerufen(new \DateTimeImmutable('2026-12-31 10:00:00'), [new Webseite(self::A, Abrufergebnis::Gelesen, true)], new Adressergebnis([], false), [], self::B));

        self::assertSame(self::B, ($ablage->lesen($anzeige) ?? self::fail())->bewerbungslink);

        $ablage->speichern($anzeige, self::suche([new Webseite(self::A, Abrufergebnis::Gelesen, true)]));
        self::assertNull(($ablage->lesen($anzeige) ?? self::fail())->bewerbungslink);
    }

    /**
     * @param list<Webseite> $seiten
     */
    private static function suche(array $seiten): Webseitensuche
    {
        return Webseitensuche::abrufOffen(7, new \DateTimeImmutable('2026-12-31 10:00:00'), [self::A], true)
            ->abgerufen(new \DateTimeImmutable('2026-12-31 10:00:00'), $seiten, new Adressergebnis([], false), []);
    }

    private static function anzeige(): Anzeige
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');

        return new Anzeige(new Stelle('Muster GmbH', 'PHP-Entwickler (m/w/d)', $am), 'ba', 'ref-1', $am);
    }
}

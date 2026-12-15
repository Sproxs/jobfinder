<?php

declare(strict_types=1);

namespace App\Tests\Service\Mappe;

use App\Entity\DokumentArt;
use App\Service\Dokument\Dokumenteintrag;
use App\Service\Mappe\Mappenauswahl;
use App\Service\Mappe\Mappendokument;
use PHPUnit\Framework\TestCase;

/**
 * Auswahl der Bewerbungsmappe (#217, Konzept § 4.11): Reihenfolge Anschreiben, Lebenslauf, Zeugnisse, Sonstiges,
 * innerhalb einer Art nach Titel; vorausgewählt sind die Dokumente des Treffers und die als Standard markierten.
 */
final class MappenauswahlTest extends TestCase
{
    private const int TREFFER = 7;

    public function testReihenfolgeNachArtUndInnerhalbDerArtNachTitel(): void
    {
        $auswahl = Mappenauswahl::aus([
            self::dokument(1, DokumentArt::Sonstiges, 'Führerschein'),
            self::dokument(2, DokumentArt::Zeugnis, 'Zeugnis Zebra AG'),
            self::dokument(3, DokumentArt::Lebenslauf, 'Lebenslauf'),
            self::dokument(4, DokumentArt::Zeugnis, 'zeugnis alpha GmbH'),
            self::dokument(5, DokumentArt::Anschreiben, 'Anschreiben Muster', self::TREFFER),
            self::dokument(6, DokumentArt::Zeugnis, 'Ärztliches Attest'),
            self::dokument(7, DokumentArt::Sonstiges, 'Arbeitsprobe'),
        ], self::TREFFER);

        self::assertSame([5, 3, 6, 4, 2, 7, 1], array_map(static fn (Mappendokument $d): int => $d->dokument->id, $auswahl));
    }

    public function testGleicherTitelNachDemHochladen(): void
    {
        $auswahl = Mappenauswahl::aus([
            self::dokument(9, DokumentArt::Zeugnis, 'Zeugnis'),
            self::dokument(8, DokumentArt::Zeugnis, 'Zeugnis'),
        ], self::TREFFER);

        self::assertSame([8, 9], array_map(static fn (Mappendokument $d): int => $d->dokument->id, $auswahl));
    }

    public function testNichtEntschluesselbareStehenAmEndeIhrerArt(): void
    {
        $auswahl = Mappenauswahl::aus([
            self::dokument(1, DokumentArt::Zeugnis, null),
            self::dokument(2, DokumentArt::Zeugnis, 'Zeugnis'),
            self::dokument(3, DokumentArt::Sonstiges, 'Arbeitsprobe'),
        ], self::TREFFER);

        self::assertSame([2, 1, 3], array_map(static fn (Mappendokument $d): int => $d->dokument->id, $auswahl));
    }

    public function testVorausgewaehltSindStandardUndDieDokumenteDesTreffers(): void
    {
        $auswahl = Mappenauswahl::aus([
            self::dokument(1, DokumentArt::Lebenslauf, 'Lebenslauf', standard: true),
            self::dokument(2, DokumentArt::Zeugnis, 'Zeugnis', standard: false),
            self::dokument(3, DokumentArt::Anschreiben, 'Anschreiben', self::TREFFER),
        ], self::TREFFER);

        $vorausgewaehlt = [];
        foreach ($auswahl as $eintrag) {
            $vorausgewaehlt[$eintrag->dokument->id] = $eintrag->vorausgewaehlt;
        }
        self::assertSame([3 => true, 1 => true, 2 => false], $vorausgewaehlt);
    }

    public function testDokumenteAndererTrefferGehoerenNichtDazu(): void
    {
        $auswahl = Mappenauswahl::aus([
            self::dokument(1, DokumentArt::Lebenslauf, 'Lebenslauf'),
            self::dokument(2, DokumentArt::Anschreiben, 'Anschreiben anderer Treffer', 99),
        ], self::TREFFER);

        self::assertSame([1], array_map(static fn (Mappendokument $d): int => $d->dokument->id, $auswahl));
    }

    private static function dokument(int $id, DokumentArt $art, ?string $name, ?int $sichtungId = null, bool $standard = false): Dokumenteintrag
    {
        return new Dokumenteintrag(
            $id,
            $art,
            $name,
            null === $name ? null : $name.'.pdf',
            'application/pdf',
            100,
            $standard,
            new \DateTimeImmutable('2026-12-01 10:00:00'),
            $sichtungId,
        );
    }
}

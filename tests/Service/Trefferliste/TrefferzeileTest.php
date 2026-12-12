<?php

declare(strict_types=1);

namespace App\Tests\Service\Trefferliste;

use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Trefferliste\Trefferzeile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrefferzeileTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function begruendungen(): iterable
    {
        $wort = str_repeat('a', 9).'À';
        yield 'Wortende auf „À“ (letztes Byte 0x80)' => [
            implode(' ', array_fill(0, 20, $wort)),
            implode(' ', array_fill(0, 14, $wort)).'…',
        ];
        yield 'ein langes Wort aus kyrillischem „р“ (letztes Byte 0x80)' => [
            str_repeat('р', 170),
            str_repeat('р', Trefferzeile::KURZBEGRUENDUNG_ZEICHEN).'…',
        ];
        yield 'Wortende auf „œ“ (letztes Byte 0x93)' => [
            str_repeat('b', 150).' Sœ '.str_repeat('c', 20),
            str_repeat('b', 150).' Sœ…',
        ];
        yield 'Satzzeichen und Halbgeviertstrich am Schnitt entfallen' => [
            str_repeat('a', 150).' Wert – '.str_repeat('b', 20),
            str_repeat('a', 150).' Wert…',
        ];
        yield 'kurze Begründung bleibt unverändert' => ['Passt gut – Ölbranche.', 'Passt gut – Ölbranche.'];
    }

    #[DataProvider('begruendungen')]
    public function testKurzbegruendungKuerztMehrbytesicher(string $begruendung, string $erwartet): void
    {
        $kurz = $this->zeile($begruendung)->kurzbegruendung();

        self::assertNotNull($kurz);
        self::assertTrue(mb_check_encoding($kurz, 'UTF-8'), 'Die Kurzbegründung ist kein gültiges UTF-8.');
        self::assertSame($erwartet, $kurz);
    }

    public function testOhneBewertungKeineKurzbegruendung(): void
    {
        $zeile = new Trefferzeile($this->sichtung(), null, 0, []);

        self::assertNull($zeile->kurzbegruendung());
    }

    private function zeile(string $begruendung): Trefferzeile
    {
        $sichtung = $this->sichtung();
        $antwort = Bewertungsantwort::pruefen([
            'score' => 70,
            'begruendung' => $begruendung,
            'pro' => [],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ]);

        return new Trefferzeile($sichtung, null, 0, [], new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-12-01')));
    }

    private function sichtung(): Sichtung
    {
        $jetzt = new \DateTimeImmutable('2026-12-01');

        return new Sichtung(new Jobsuchender('nutzer@example.org', $jetzt), new Stelle('Beispiel GmbH', 'PHP-Entwickler', $jetzt), $jetzt);
    }
}

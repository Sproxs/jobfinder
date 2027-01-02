<?php

declare(strict_types=1);

namespace App\Tests\Service\Trefferliste;

use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Service\Trefferliste\Trefferfilter;
use App\Service\Trefferliste\Treffersortierung;
use PHPUnit\Framework\TestCase;

/**
 * Filter, Suche und Sortierung der Trefferliste aus der Adresse und zurück (#347: Suche und Sortieren nach
 * Entfernung kommen dazu, alles steht in der Adresse).
 */
final class TrefferfilterTest extends TestCase
{
    public function testOhneParameterGeltenDieStandardwerte(): void
    {
        $filter = Trefferfilter::ausParametern([], [1]);

        self::assertSame('', $filter->suche);
        self::assertSame([], $filter->suchwoerter());
        self::assertSame(Treffersortierung::Score, $filter->sortierung);
        self::assertSame(Bewerbungsstand::Neu, $filter->stand);
        self::assertSame([], $filter->parameter());
        self::assertFalse($filter->hatFilter());
    }

    public function testSucheWirdGekuerztUndInWoerterZerlegt(): void
    {
        $filter = Trefferfilter::ausParametern(['suche' => "  Symfony   Leipzig\t"], []);

        self::assertSame('Symfony Leipzig', $filter->suche);
        self::assertSame(['Symfony', 'Leipzig'], $filter->suchwoerter());
        self::assertSame(['suche' => 'Symfony Leipzig'], $filter->parameter());
        self::assertTrue($filter->hatFilter());
    }

    public function testHoechstensFuenfSuchwoerterUndHundertZeichen(): void
    {
        $filter = Trefferfilter::ausParametern(['suche' => 'a b c d e f g', 'x' => '1'], []);
        self::assertSame(['a', 'b', 'c', 'd', 'e'], $filter->suchwoerter());

        $lang = Trefferfilter::ausParametern(['suche' => str_repeat('ä', 150)], []);
        self::assertSame(100, mb_strlen($lang->suche));
    }

    public function testSucheAlsListeZaehltNicht(): void
    {
        self::assertSame('', Trefferfilter::ausParametern(['suche' => ['PHP']], [])->suche);
    }

    public function testSortierenNachEntfernung(): void
    {
        $filter = Trefferfilter::ausParametern(['sortierung' => 'entfernung'], []);

        self::assertSame(Treffersortierung::Entfernung, $filter->sortierung);
        self::assertSame(['sortierung' => 'entfernung'], $filter->parameter());
        // Die Sortierung ist kein Filter
        self::assertFalse($filter->hatFilter());
    }

    public function testAlleFilterZusammenUndOhneEinen(): void
    {
        $filter = Trefferfilter::ausParametern([
            'suchprofil' => '7',
            'stand' => 'interessant',
            'arbeitsmodell' => 'remote',
            'nicht_mehr_ausgeschrieben' => '1',
            'mindest_score' => '80',
            'sortierung' => 'neueste',
            'suche' => 'PHP',
        ], [7]);

        self::assertSame(7, $filter->suchprofilId);
        self::assertSame(Arbeitsmodell::Remote, $filter->arbeitsmodell);
        self::assertSame([
            'suchprofil' => '7',
            'stand' => 'interessant',
            'arbeitsmodell' => 'remote',
            'nicht_mehr_ausgeschrieben' => '1',
            'sortierung' => 'neueste',
            'mindest_score' => '80',
            'suche' => 'PHP',
        ], $filter->parameter());

        self::assertSame(['stand' => 'interessant', 'sortierung' => 'neueste'], $filter->ohneFilter()->parameter());
        self::assertArrayNotHasKey('suche', $filter->ohne('suche')->parameter());
        self::assertArrayNotHasKey('mindest_score', $filter->ohne('mindest_score')->parameter());
        self::assertSame(Bewerbungsstand::Interessant, $filter->ohne('suche')->stand);
    }

    public function testDasAlteDesignKenntWederSucheNochEntfernung(): void
    {
        $filter = Trefferfilter::ausParametern([
            'suchprofil' => '7',
            'stand' => 'interessant',
            'arbeitsmodell' => 'remote',
            'mindest_score' => '80',
            'sortierung' => 'entfernung',
            'suche' => 'PHP',
        ], [7]);

        self::assertSame([
            'suchprofil' => '7',
            'stand' => 'interessant',
            'arbeitsmodell' => 'remote',
            'mindest_score' => '80',
        ], $filter->fuerAltesDesign()->parameter());
        self::assertSame(Treffersortierung::Score, $filter->fuerAltesDesign()->sortierung);
        self::assertSame(Treffersortierung::Neueste, $filter->mitSortierung(Treffersortierung::Neueste)->fuerAltesDesign()->sortierung);
    }
}

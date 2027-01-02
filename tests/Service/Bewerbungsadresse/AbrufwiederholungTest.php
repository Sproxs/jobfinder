<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Abrufwiederholung;
use PHPUnit\Framework\TestCase;

/**
 * Nach einem vorübergehenden Ausfall höchstens zwei weitere Versuche, nach etwa einer Stunde und nach einem Tag (#366, K6).
 */
final class AbrufwiederholungTest extends TestCase
{
    public function testNachDemErstenAusfallEineStundeDanachEinTagDannKeinerMehr(): void
    {
        $am = new \DateTimeImmutable('2027-01-02 10:00:00');

        $erste = Abrufwiederholung::keine()->nachAusfall($am);
        self::assertSame(0, $erste->versuche);
        self::assertEquals(new \DateTimeImmutable('2027-01-02 11:00:00'), $erste->erneutAb);
        self::assertFalse($erste->istFaelligAm(new \DateTimeImmutable('2027-01-02 10:59:59')));
        self::assertTrue($erste->istFaelligAm(new \DateTimeImmutable('2027-01-02 11:00:00')));

        $zweite = $erste->versucht()->nachAusfall(new \DateTimeImmutable('2027-01-02 11:15:00'));
        self::assertSame(1, $zweite->versuche);
        self::assertEquals(new \DateTimeImmutable('2027-01-03 11:15:00'), $zweite->erneutAb);

        $dritte = $zweite->versucht()->nachAusfall(new \DateTimeImmutable('2027-01-03 11:30:00'));
        self::assertSame(2, $dritte->versuche);
        self::assertNull($dritte->erneutAb, 'höchstens zwei weitere Versuche');
        self::assertFalse($dritte->istFaelligAm(new \DateTimeImmutable('2027-02-01')));
    }

    public function testOhneAusfallIstNichtsGeplant(): void
    {
        $wiederholung = Abrufwiederholung::keine()->nachAusfall(new \DateTimeImmutable('2027-01-02 10:00:00'))->versucht()->ohneAusfall();

        self::assertSame(1, $wiederholung->versuche);
        self::assertNull($wiederholung->erneutAb);
        self::assertEquals($wiederholung, Abrufwiederholung::ausDaten($wiederholung->alsDaten()));
        self::assertEquals(Abrufwiederholung::keine(), Abrufwiederholung::ausDaten(null), 'ältere Ergebnisse ohne Angabe');
    }

    public function testDatenHinUndZurueck(): void
    {
        $wiederholung = Abrufwiederholung::keine()->nachAusfall(new \DateTimeImmutable('2027-01-02 10:00:00+01:00'));

        self::assertEquals($wiederholung, Abrufwiederholung::ausDaten($wiederholung->alsDaten()));
    }
}

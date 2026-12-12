<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Service\Status\Ampel;
use App\Service\Status\Auslastungsampel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Einstufung der Auslastung nach festen Schwellen (#136, Konzept § 4.7).
 */
final class AuslastungsampelTest extends TestCase
{
    private const int GB = 1024 * 1024 * 1024;

    private const int TAKT = 4 * 3600;

    private static function einstufen(
        ?int $aeltesteWartendeSekunden = null,
        ?int $regulaereLaufzeitSekunden = null,
        ?int $taktSekunden = self::TAKT,
        bool $heartbeatUeberfaellig = false,
        ?int $freierSpeicherBytes = 50 * self::GB,
    ): Ampel {
        return Auslastungsampel::einstufen($aeltesteWartendeSekunden, $regulaereLaufzeitSekunden, $taktSekunden, $heartbeatUeberfaellig, $freierSpeicherBytes)->ampel;
    }

    public function testOhneAuffaelligkeitenIstSieGruenUndNenntKeineGruende(): void
    {
        $stand = Auslastungsampel::einstufen(0, 600, self::TAKT, false, 50 * self::GB);

        self::assertSame(Ampel::Gruen, $stand->ampel);
        self::assertSame([], $stand->gruende);
    }

    public function testOhneWartendeMessagesUndOhneLaufIstSieGruen(): void
    {
        self::assertSame(Ampel::Gruen, self::einstufen(aeltesteWartendeSekunden: null, regulaereLaufzeitSekunden: null));
    }

    /**
     * @return iterable<string, array{int, Ampel}>
     */
    public static function alterDerAeltestenMessage(): iterable
    {
        yield 'genau 15 Minuten' => [15 * 60, Ampel::Gruen];
        yield 'über 15 Minuten' => [15 * 60 + 1, Ampel::Gelb];
        yield 'genau 60 Minuten' => [60 * 60, Ampel::Gelb];
        yield 'über 60 Minuten' => [60 * 60 + 1, Ampel::Rot];
    }

    #[DataProvider('alterDerAeltestenMessage')]
    public function testAeltesteWartendeMessage(int $sekunden, Ampel $erwartet): void
    {
        self::assertSame($erwartet, self::einstufen(aeltesteWartendeSekunden: $sekunden));
    }

    /**
     * @return iterable<string, array{int, Ampel}>
     */
    public static function laufzeiten(): iterable
    {
        yield 'genau der halbe Takt' => [2 * 3600, Ampel::Gruen];
        yield 'länger als der halbe Takt' => [2 * 3600 + 1, Ampel::Gelb];
        yield 'genau der ganze Takt' => [4 * 3600, Ampel::Gelb];
        yield 'länger als der ganze Takt' => [4 * 3600 + 1, Ampel::Rot];
    }

    #[DataProvider('laufzeiten')]
    public function testLaufzeitDesRegulaerenLaufsImVergleichZumTakt(int $sekunden, Ampel $erwartet): void
    {
        self::assertSame($erwartet, self::einstufen(regulaereLaufzeitSekunden: $sekunden));
    }

    public function testOhneLesbarenTaktWirdDieLaufzeitNichtEingestuft(): void
    {
        self::assertSame(Ampel::Gruen, self::einstufen(regulaereLaufzeitSekunden: 99 * 3600, taktSekunden: null));
    }

    public function testUeberfaelligerHeartbeatIstRot(): void
    {
        $stand = Auslastungsampel::einstufen(null, null, self::TAKT, true, 50 * self::GB);

        self::assertSame(Ampel::Rot, $stand->ampel);
        self::assertCount(1, $stand->gruende);
        self::assertSame(Ampel::Rot, $stand->gruende[0]->ampel);
        self::assertStringContainsString('Heartbeat', $stand->gruende[0]->text);
    }

    /**
     * @return iterable<string, array{int|null, Ampel}>
     */
    public static function freierSpeicher(): iterable
    {
        yield 'genau 5 GB' => [5 * self::GB, Ampel::Gruen];
        yield 'weniger als 5 GB' => [5 * self::GB - 1, Ampel::Gelb];
        yield 'genau 2 GB' => [2 * self::GB, Ampel::Gelb];
        yield 'weniger als 2 GB' => [2 * self::GB - 1, Ampel::Rot];
        yield 'nicht messbar' => [null, Ampel::Gelb];
    }

    #[DataProvider('freierSpeicher')]
    public function testFreierSpeicherplatz(?int $bytes, Ampel $erwartet): void
    {
        self::assertSame($erwartet, self::einstufen(freierSpeicherBytes: $bytes));
    }

    public function testDieSchlechtesteEinstufungGewinntUndJederGrundStehtDabei(): void
    {
        $stand = Auslastungsampel::einstufen(20 * 60, 5 * 3600, self::TAKT, false, 3 * self::GB);

        self::assertSame(Ampel::Rot, $stand->ampel);
        self::assertSame([Ampel::Gelb, Ampel::Rot, Ampel::Gelb], array_map(static fn ($grund): Ampel => $grund->ampel, $stand->gruende));
        self::assertStringContainsString('20 Min.', $stand->gruende[0]->text);
        self::assertStringContainsString('5 Std.', $stand->gruende[1]->text);
        self::assertStringContainsString('3,0 GB', $stand->gruende[2]->text);
    }

    public function testSchwellenSindKonstanten(): void
    {
        self::assertSame(15, Auslastungsampel::MESSAGE_GELB_NACH_MINUTEN);
        self::assertSame(60, Auslastungsampel::MESSAGE_ROT_NACH_MINUTEN);
        self::assertSame(2, Auslastungsampel::LAUF_GELB_AB_TAKT_GETEILT_DURCH);
        self::assertSame(1, Auslastungsampel::LAUF_ROT_AB_TAKT_GETEILT_DURCH);
        self::assertSame(5 * self::GB, Auslastungsampel::SPEICHER_GELB_UNTER_BYTES);
        self::assertSame(2 * self::GB, Auslastungsampel::SPEICHER_ROT_UNTER_BYTES);
    }
}

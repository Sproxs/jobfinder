<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Service\AutomatischeBewerbung\VerlangteAngaben;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ob eine Anzeige nach Gehaltswunsch oder Startdatum fragt (Konzept § 4.12, #302): Das entscheidet die schreibende KI
 * und meldet es in ihrem Ergebnis (`fragt_gehaltswunsch`, `fragt_startdatum`).
 */
final class VerlangteAngabenTest extends TestCase
{
    public function testLiestBeideMeldungenAusDerAntwort(): void
    {
        self::assertEquals(new VerlangteAngaben(true, false), VerlangteAngaben::ausAntwort(['anschreiben' => 'x', 'fragt_gehaltswunsch' => true, 'fragt_startdatum' => false]));
        self::assertEquals(new VerlangteAngaben(false, true), VerlangteAngaben::ausAntwort(['fragt_gehaltswunsch' => false, 'fragt_startdatum' => true]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unbrauchbareAntworten(): iterable
    {
        yield 'ohne beide Felder' => [['anschreiben' => 'x']];
        yield 'ohne Startdatum' => [['fragt_gehaltswunsch' => true]];
        yield 'Text statt Wahrheitswert' => [['fragt_gehaltswunsch' => 'ja', 'fragt_startdatum' => false]];
        yield 'Zahl statt Wahrheitswert' => [['fragt_gehaltswunsch' => false, 'fragt_startdatum' => 1]];
    }

    /**
     * @param array<string, mixed> $daten
     */
    #[DataProvider('unbrauchbareAntworten')]
    public function testOhneGueltigeMeldungIstDieAntwortUnbrauchbar(array $daten): void
    {
        self::assertNull(VerlangteAngaben::ausAntwort($daten));
    }
}

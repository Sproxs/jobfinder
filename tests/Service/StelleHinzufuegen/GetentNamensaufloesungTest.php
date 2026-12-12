<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Service\StelleHinzufuegen\GetentNamensaufloesung;
use App\Service\StelleHinzufuegen\NamensaufloesungZeitUeberschritten;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Namensauflösung mit Zeitlimit für „Stelle per URL“ (Konzept § 4.3 „Manuell“): Die Auflösung läuft in einem eigenen
 * Prozess, der nach Ablauf der Zeit beendet wird, damit auch ein langsamer Nameserver die 10 s nicht überzieht.
 * Ohne Netz: „localhost“ löst /etc/hosts auf, sonst ersetzt ein Shell-Befehl den Aufruf von getent.
 */
final class GetentNamensaufloesungTest extends TestCase
{
    public function testLoestMitGetentAuf(): void
    {
        self::assertSame('127.0.0.1', (new GetentNamensaufloesung(new NullLogger()))->aufloesen('localhost', 5.0));
    }

    public function testBrichtNachDemZeitlimitAb(): void
    {
        // Der Befehl steht für einen Nameserver, der nicht antwortet
        $aufloesung = new GetentNamensaufloesung(new NullLogger(), ['sh', '-c', 'sleep 20']);
        $start = hrtime(true);

        try {
            $aufloesung->aufloesen('langsam.firma.example', 0.3);
            self::fail('Die Auflösung hätte abbrechen müssen.');
        } catch (NamensaufloesungZeitUeberschritten $e) {
            self::assertStringContainsString('langsam.firma.example', $e->getMessage());
        }

        $dauer = (hrtime(true) - $start) / 1e9;
        self::assertGreaterThanOrEqual(0.3, $dauer);
        self::assertLessThan(3.0, $dauer, 'abgebrochen nach dem Zeitlimit, nicht erst nach 20 s');
    }

    public function testOhneRestzeitWirdNichtAufgeloest(): void
    {
        $this->expectException(NamensaufloesungZeitUeberschritten::class);

        (new GetentNamensaufloesung(new NullLogger(), ['sh', '-c', 'echo 93.184.215.14 STREAM']))->aufloesen('www.firma.example', 0.0);
    }

    public function testNimmtDieErsteIpv4AdresseSonstDieErsteIpv6Adresse(): void
    {
        $beide = new GetentNamensaufloesung(new NullLogger(), ['sh', '-c', 'printf "2001:db8::1 STREAM www.firma.example\n2001:db8::1 DGRAM\n93.184.215.14  STREAM\n93.184.215.15  STREAM\n"']);
        $nurV6 = new GetentNamensaufloesung(new NullLogger(), ['sh', '-c', 'printf "2001:db8::1 STREAM www.firma.example\n2001:db8::2 STREAM\n"']);

        self::assertSame('93.184.215.14', $beide->aufloesen('www.firma.example', 5.0));
        self::assertSame('2001:db8::1', $nurV6->aufloesen('www.firma.example', 5.0));
    }

    public function testDerHostIstDasLetzteArgument(): void
    {
        // $0 der Shell ist das Argument hinter dem Befehl
        $aufloesung = new GetentNamensaufloesung(new NullLogger(), ['sh', '-c', 'test "$0" = "-s" && echo 93.184.215.14 STREAM']);

        self::assertSame('93.184.215.14', $aufloesung->aufloesen('-s', 5.0));
    }

    public function testNichtAuffindbarIstNull(): void
    {
        // getent endet mit 2, wenn es den Namen nicht gibt
        self::assertNull((new GetentNamensaufloesung(new NullLogger(), ['sh', '-c', 'exit 2']))->aufloesen('gibt-es-nicht.firma.example', 5.0));
    }

    public function testFehltDerBefehlOderKommtKeineAdresseIstDasNull(): void
    {
        self::assertNull((new GetentNamensaufloesung(new NullLogger(), ['/gibt/es/nicht/getent']))->aufloesen('www.firma.example', 5.0));
        self::assertNull((new GetentNamensaufloesung(new NullLogger(), ['sh', '-c', 'echo keine-adresse STREAM']))->aufloesen('www.firma.example', 5.0));
    }
}

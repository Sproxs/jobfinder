<?php

declare(strict_types=1);

namespace App\Tests\Service\Heartbeat;

use App\Service\Heartbeat\HealthchecksPing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HealthchecksPingTest extends TestCase
{
    private const string PING_URL = 'https://hc-ping.example.org/0b7a1c52-1d2f-4f0e-9a3b-6c4d5e6f7a8b';

    private BufferingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new BufferingLogger();
    }

    public function testPingtDieUrlPerGetMitHoechstensFuenfSekundenTimeout(): void
    {
        $antwort = new MockResponse('OK', ['http_code' => 200]);
        $ping = new HealthchecksPing(new MockHttpClient($antwort), $this->logger, self::PING_URL);

        $ping->pingen();

        self::assertSame('GET', $antwort->getRequestMethod());
        self::assertSame(self::PING_URL, $antwort->getRequestUrl());
        $optionen = $antwort->getRequestOptions();
        self::assertIsFloat($optionen['timeout']);
        self::assertLessThanOrEqual(5.0, $optionen['timeout']);
        self::assertIsFloat($optionen['max_duration']);
        self::assertGreaterThan(0.0, $optionen['max_duration']);
        self::assertLessThanOrEqual(5.0, $optionen['max_duration']);
        self::assertSame([], $this->logger->cleanLogs());
    }

    public function testMitUrlIstDerPingEingerichtet(): void
    {
        $ping = new HealthchecksPing(new MockHttpClient(), $this->logger, self::PING_URL);

        self::assertTrue($ping->istEingerichtet());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function leereUrls(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Leerzeichen' => ['  '];
    }

    #[DataProvider('leereUrls')]
    public function testOhneUrlWirdNichtGepingtUndNichtsGewarnt(string $url): void
    {
        $client = new MockHttpClient(static function (): never {
            self::fail('Ohne Ping-URL darf keine Anfrage rausgehen.');
        });
        $ping = new HealthchecksPing($client, $this->logger, $url);

        $ping->pingen();

        self::assertFalse($ping->istEingerichtet());
        self::assertSame(0, $client->getRequestsCount());
        self::assertSame([], $this->logger->cleanLogs());
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function fehlschlaege(): iterable
    {
        yield 'Serverfehler' => [new MockResponse('', ['http_code' => 500])];
        yield 'nicht gefunden' => [new MockResponse('', ['http_code' => 404])];
        yield 'zu viele Anfragen' => [new MockResponse('', ['http_code' => 429])];
        yield 'Netz' => [new MockResponse('', ['error' => 'Could not resolve host: hc-ping.example.org'])];
        yield 'Timeout' => [new MockResponse('', ['error' => 'Idle timeout reached for "'.self::PING_URL.'".'])];
    }

    #[DataProvider('fehlschlaege')]
    public function testFehlgeschlagenerPingWirftNichtWirdNichtWiederholtUndGewarnt(MockResponse $antwort): void
    {
        $client = new MockHttpClient([$antwort, new MockResponse('OK')]);
        $ping = new HealthchecksPing($client, $this->logger, self::PING_URL);

        $ping->pingen();

        self::assertSame(1, $client->getRequestsCount(), 'Ein fehlgeschlagener Ping wird nicht wiederholt.');
        $logs = $this->logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        [$level, $nachricht, $kontext] = $logs[0];
        self::assertSame(LogLevel::WARNING, $level);
        self::assertIsString($nachricht);
        self::assertIsArray($kontext);
        self::assertStringContainsString('healthchecks.io', $nachricht);
        self::assertArrayHasKey('fehler', $kontext);
    }

    public function testDieWarnungVerraetDieGeheimePingUrlNicht(): void
    {
        $client = new MockHttpClient(static function (): never {
            throw new TransportException('Idle timeout reached for "'.self::PING_URL.'".');
        });
        $ping = new HealthchecksPing($client, $this->logger, self::PING_URL);

        $ping->pingen();

        $logs = $this->logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertStringNotContainsString('0b7a1c52', json_encode($logs, \JSON_THROW_ON_ERROR));
        self::assertStringContainsString('hc-ping.example.org', json_encode($logs, \JSON_THROW_ON_ERROR));
    }

    /**
     * Eine verstümmelte URL (#84) schreibt der HTTP-Client kodiert in seine Fehlermeldung,
     * dort steht sie also nicht so wie in .env.local.
     */
    public function testDieWarnungVerraetAuchEineVerstuemmeltePingUrlNicht(): void
    {
        $verstuemmelt = self::PING_URL."\e[A".self::PING_URL;
        $client = new MockHttpClient(static function (): never {
            throw new TransportException('Idle timeout reached for "'.self::PING_URL.'%1B%5BA'.self::PING_URL.'".');
        });
        $ping = new HealthchecksPing($client, $this->logger, $verstuemmelt);

        $ping->pingen();

        $logs = $this->logger->cleanLogs();
        self::assertCount(1, $logs);
        $json = json_encode($logs, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('0b7a1c52', $json);
        self::assertStringContainsString('https:\/\/hc-ping.example.org', $json);
    }
}

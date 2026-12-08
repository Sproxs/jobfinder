<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Logging\PingUrlMaskierenProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PingUrlMaskierenProcessorTest extends TestCase
{
    private const string CHECK_ID = '0b7a1c52-1d2f-4f0e-9a3b-6c4d5e6f7a8b';
    private const string PING_URL = 'https://hc-ping.com/'.self::CHECK_ID;

    /**
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    private static function eintrag(string $nachricht, array $context = [], array $extra = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'http_client', Level::Info, $nachricht, $context, $extra);
    }

    public function testMaskiertDieCheckIdInDerNachrichtDesHttpClients(): void
    {
        $processor = new PingUrlMaskierenProcessor(self::PING_URL);

        $eintrag = $processor(self::eintrag('Request: "GET '.self::PING_URL.'"'));

        self::assertSame('Request: "GET https://hc-ping.com/***"', $eintrag->message);
    }

    public function testMaskiertAuchInKontextUndExtraBisInVerschachtelteArrays(): void
    {
        $processor = new PingUrlMaskierenProcessor(self::PING_URL);

        $eintrag = $processor(self::eintrag(
            'Anfrage',
            ['url' => self::PING_URL, 'tief' => ['tiefer' => 'für "'.self::PING_URL.'"'], 'zahl' => 3],
            ['ziel' => self::PING_URL],
        ));

        self::assertSame(
            ['url' => 'https://hc-ping.com/***', 'tief' => ['tiefer' => 'für "https://hc-ping.com/***"'], 'zahl' => 3],
            $eintrag->context,
        );
        self::assertSame(['ziel' => 'https://hc-ping.com/***'], $eintrag->extra);
    }

    public function testBeiPingKeyUndSlugWirdNurDerPingKeyMaskiert(): void
    {
        $processor = new PingUrlMaskierenProcessor('https://hc-ping.com/fqOOd6-F4MMNuCEnzTU01w/jobfinder');

        $eintrag = $processor(self::eintrag('Response: "200 https://hc-ping.com/fqOOd6-F4MMNuCEnzTU01w/jobfinder"'));

        self::assertSame('Response: "200 https://hc-ping.com/***/jobfinder"', $eintrag->message);
    }

    /**
     * So stand die URL nach dem ersten Lauf des Server-Wizards in .env.local (#84): zweimal eingefügt,
     * dazwischen die Escape-Sequenz einer Pfeiltaste. Der HTTP-Client schreibt sie kodiert ins Log.
     *
     * @return iterable<string, array{string}>
     */
    public static function verstuemmelteSchreibweisen(): iterable
    {
        yield 'roh' => [self::PING_URL."\e[A".self::PING_URL];
        yield 'prozentkodiert' => [self::PING_URL.'%1B%5BA'.self::PING_URL];
        yield 'Steuerzeichen ersetzt' => [self::PING_URL.'_%5BA'.self::PING_URL];
    }

    #[DataProvider('verstuemmelteSchreibweisen')]
    public function testMaskiertAuchEineVerstuemmelteUrlInJederSchreibweise(string $imLog): void
    {
        $processor = new PingUrlMaskierenProcessor(' '.self::PING_URL."\e[A".self::PING_URL."\n");

        $eintrag = $processor(self::eintrag('Request: "GET '.$imLog.'"'));

        self::assertStringNotContainsString(self::CHECK_ID, $eintrag->message);
        self::assertStringContainsString('hc-ping.com', $eintrag->message);
    }

    public function testLaesstAndereEintraegeUnveraendert(): void
    {
        $processor = new PingUrlMaskierenProcessor(self::PING_URL);
        $eintrag = self::eintrag('Request: "GET https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/v4/jobs?was=PHP"', ['seite' => 1]);

        self::assertSame($eintrag, $processor($eintrag));
    }

    public function testOhnePingUrlMaskiertNichts(): void
    {
        $processor = new PingUrlMaskierenProcessor('');
        $eintrag = self::eintrag('Request: "GET https://hc-ping.com/'.self::CHECK_ID.'"');

        self::assertSame($eintrag, $processor($eintrag));
    }
}

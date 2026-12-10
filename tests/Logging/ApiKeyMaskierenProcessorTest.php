<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Logging\ApiKeyMaskierenProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class ApiKeyMaskierenProcessorTest extends TestCase
{
    private const string KEY = 'sk-ant-api03-testkey-0123456789abcdefghijklmnopqrstuvwxyz';

    /**
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    private static function eintrag(string $nachricht, array $context = [], array $extra = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'app', Level::Warning, $nachricht, $context, $extra);
    }

    public function testMaskiertDenKeyInNachrichtKontextUndExtra(): void
    {
        $processor = new ApiKeyMaskierenProcessor(self::KEY);

        $eintrag = $processor(self::eintrag(
            'Authorization: Bearer '.self::KEY,
            ['fehler' => 'invalid x-api-key '.self::KEY, 'tief' => ['header' => [self::KEY]], 'zahl' => 3],
            ['key' => self::KEY],
        ));

        self::assertSame('Authorization: Bearer ***', $eintrag->message);
        self::assertSame(['fehler' => 'invalid x-api-key ***', 'tief' => ['header' => ['***']], 'zahl' => 3], $eintrag->context);
        self::assertSame(['key' => '***'], $eintrag->extra);
    }

    public function testOhneKeyAusDerUmgebungBleibenEintraegeOhneKeyWieSieSind(): void
    {
        $processor = new ApiKeyMaskierenProcessor('');
        $eintrag = self::eintrag('Request: "POST https://api.anthropic.com/v1/messages"');

        self::assertSame($eintrag, $processor($eintrag));
    }

    /**
     * Die Keys der Jobsuchenden stehen nicht in der Umgebung (ADR 0006); maskiert wird deshalb jedes Muster sk-ant-….
     */
    public function testMaskiertJedenAnthropicKeyAuchOhneKeyAusDerUmgebung(): void
    {
        $eigener = 'sk-ant-api03-eigener-key_9876543210-zyxwvutsrqponmlkjihgfedcbaAA';
        $admin = 'sk-ant-admin01-AbCdEf_123-456';
        $processor = new ApiKeyMaskierenProcessor('');

        $eintrag = $processor(self::eintrag(
            'Prüfung mit '.$eigener.' abgelehnt',
            ['fehler' => 'invalid x-api-key: '.$admin.'.', 'tief' => [['key' => $eigener]]],
            ['key' => $eigener],
        ));

        self::assertSame('Prüfung mit *** abgelehnt', $eintrag->message);
        self::assertSame(['fehler' => 'invalid x-api-key: ***.', 'tief' => [['key' => '***']]], $eintrag->context);
        self::assertSame(['key' => '***'], $eintrag->extra);
    }

    public function testMaskiertDenKeyAusDerUmgebungUndAndereKeysZugleich(): void
    {
        $processor = new ApiKeyMaskierenProcessor(self::KEY);

        $eintrag = $processor(self::eintrag(self::KEY.' und sk-ant-api03-zweiter-key-abc'));

        self::assertSame('*** und ***', $eintrag->message);
    }

    public function testEinZuKurzerWertWirdNichtMaskiert(): void
    {
        $processor = new ApiKeyMaskierenProcessor('abc');

        self::assertSame('abc def', $processor(self::eintrag('abc def'))->message);
    }

    public function testEintraegeOhneKeyBleibenUnveraendert(): void
    {
        $processor = new ApiKeyMaskierenProcessor(self::KEY);
        $eintrag = self::eintrag('LLM-Call (bewerten) fehlgeschlagen', ['grund' => 'netz']);

        self::assertSame($eintrag, $processor($eintrag));
    }
}

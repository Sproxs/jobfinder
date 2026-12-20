<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Logging\AdzunaZugangMaskierenProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class AdzunaZugangMaskierenProcessorTest extends TestCase
{
    private const string APP_ID = '1a2b3c4d';
    private const string APP_KEY = '0123456789abcdef0123456789abcdef';

    /**
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    private static function eintrag(string $nachricht, array $context = [], array $extra = []): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'http_client', Level::Info, $nachricht, $context, $extra);
    }

    public function testMaskiertAppIdUndAppKeyInDerUrlDesHttpClients(): void
    {
        $processor = new AdzunaZugangMaskierenProcessor(self::APP_ID, self::APP_KEY);

        $eintrag = $processor(self::eintrag('Request: "GET https://api.adzuna.com/v1/api/jobs/de/search/1?app_id='.self::APP_ID.'&app_key='.self::APP_KEY.'&what=PHP"'));

        self::assertSame('Request: "GET https://api.adzuna.com/v1/api/jobs/de/search/1?app_id=***&app_key=***&what=PHP"', $eintrag->message);
    }

    public function testMaskiertDieWerteAuchOhneParameternamenInKontextUndExtra(): void
    {
        $processor = new AdzunaZugangMaskierenProcessor(self::APP_ID, self::APP_KEY);

        $eintrag = $processor(self::eintrag('Fehler', ['url' => 'key '.self::APP_KEY, 'tief' => ['id' => self::APP_ID], 'zahl' => 1], ['x' => self::APP_KEY]));

        self::assertSame(['url' => 'key ***', 'tief' => ['id' => '***'], 'zahl' => 1], $eintrag->context);
        self::assertSame(['x' => '***'], $eintrag->extra);
    }

    public function testMaskiertAppKeyParameterAuchMitAnderemWert(): void
    {
        $processor = new AdzunaZugangMaskierenProcessor('', '');

        $eintrag = $processor(self::eintrag('GET https://api.adzuna.com/x?app_id=abc&app_key=geheim%20x&what=PHP'));

        self::assertSame('GET https://api.adzuna.com/x?app_id=***&app_key=***&what=PHP', $eintrag->message);
    }

    public function testAndereEintraegeBleibenUnveraendert(): void
    {
        $processor = new AdzunaZugangMaskierenProcessor(self::APP_ID, self::APP_KEY);
        $eintrag = self::eintrag('GET https://rest.arbeitsagentur.de/jobs?was=PHP');

        self::assertSame($eintrag, $processor($eintrag));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Logging\AdzunaZugangMaskierenProcessor;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;

final class AdzunaZugangMaskierenRegistrierungTest extends KernelTestCase
{
    private const string APP_ID = '1a2b3c4d';
    private const string APP_KEY = '0123456789abcdef0123456789abcdef';

    /**
     * Wie beim PingUrlMaskierenProcessor: ohne Kanal hängt er an allen Loggern.
     */
    public function testDerProcessorHaengtAmLogger(): void
    {
        self::bootKernel();

        self::assertSame(1, self::anzahlProcessoren(self::getContainer()->get(LoggerInterface::class)));
    }

    /**
     * Der Kanal `http_client` schreibt jede Anfrage samt URL (und damit app_id und app_key) ins Log; gerade dort muss
     * der Processor hängen.
     */
    public function testDerProcessorHaengtAmKanalHttpClient(): void
    {
        self::bootKernel();

        self::assertSame(1, self::anzahlProcessoren(self::getContainer()->get('monolog.logger.http_client')));
    }

    /**
     * Ende zu Ende ohne Netz: ein echter HTTP-Client mit dem Logger des Kanals `http_client` fragt eine Adresse ab,
     * an der niemand lauscht. Weder die Anfrage noch der Fehler dürfen app_id oder app_key im Klartext ins Log
     * schreiben.
     */
    public function testImLogDesHttpClientsStehenKeineZugangsdaten(): void
    {
        self::bootKernel();
        $logger = self::getContainer()->get('monolog.logger.http_client');
        self::assertInstanceOf(Logger::class, $logger);
        $protokoll = new TestHandler();
        $logger->pushHandler($protokoll);

        $client = new CurlHttpClient();
        $client->setLogger($logger);
        try {
            $client->request('GET', 'http://127.0.0.1:1/v1/api/jobs/de/search/1?app_id='.self::APP_ID.'&app_key='.self::APP_KEY.'&what=PHP', ['timeout' => 2])->getStatusCode();
            self::fail('Erwartet: kein Server auf Port 1.');
        } catch (TransportException $e) {
            $logger->error('Adzuna nicht erreichbar: '.$e->getMessage());
        } finally {
            $logger->popHandler();
        }

        self::assertNotEmpty($protokoll->getRecords());
        self::assertTrue($protokoll->hasInfoThatContains('app_id=***&app_key=***'));
        foreach ($protokoll->getRecords() as $eintrag) {
            $text = $eintrag->message.json_encode($eintrag->context).json_encode($eintrag->extra);
            self::assertStringNotContainsString(self::APP_ID, $text);
            self::assertStringNotContainsString(self::APP_KEY, $text);
        }
    }

    private static function anzahlProcessoren(mixed $logger): int
    {
        self::assertInstanceOf(Logger::class, $logger);

        return \count(array_filter(
            $logger->getProcessors(),
            static fn (callable $p): bool => $p instanceof AdzunaZugangMaskierenProcessor,
        ));
    }
}

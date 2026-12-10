<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Jobsuchender;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ApiKeyZugang;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnbieter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;

/**
 * Baut das LLM mit einer Attrappe als Anbieter und hinterlegt eigene API-Keys (ADR 0006) direkt in der Datenbank,
 * ohne die Prüfung bei Anthropic.
 */
trait LlmBauen
{
    /** Ein Key, wie Anthropic ihn ausgibt, aber kein echter */
    protected const string TEST_API_KEY = 'sk-ant-api03-test-0123456789abcdefghijklmnopqrstuvwxyz';

    /** „hinterlegt am“ für Tests, deren Treffer danach entstehen sollen (K7) */
    protected const string TEST_API_KEY_HINTERLEGT_AM = '2026-01-01 00:00:00';

    /**
     * Speichert den Key verschlüsselt wie nach dem Hinterlegen in den Einstellungen.
     *
     * @param string $am in der Zeitzone von PHP, wie die Zeitpunkte der Treffer in den Tests
     */
    protected function apiKeyHinterlegen(Jobsuchender $jobsuchender, string $apiKey = self::TEST_API_KEY, string $am = self::TEST_API_KEY_HINTERLEGT_AM): void
    {
        $container = self::getContainer();
        $jobsuchender->apiKeyHinterlegen(
            $container->get(ApiKeyVerschluesselung::class)->verschluesseln($apiKey),
            new \DateTimeImmutable($am),
        );
        $container->get(EntityManagerInterface::class)->flush();
    }

    /**
     * Das LLM mit dem angegebenen Anbieter, dem Server-Schlüssel der Testumgebung und einem eigenen Speicher für die
     * Pause bei aufgebrauchtem Guthaben.
     */
    protected function llmBauen(LlmAnbieter $anbieter, int $standardTageslimit = 300, ?ClockInterface $uhr = null, ?LoggerInterface $logger = null): Llm
    {
        $container = self::getContainer();
        $uhr ??= $container->get(ClockInterface::class);
        $logger ??= new NullLogger();

        return new Llm(
            $anbieter,
            $container->get(LlmVerbrauchRepository::class),
            new ApiKeyZugang($container->get(ApiKeyVerschluesselung::class), $container->get(EntityManagerInterface::class), $uhr, $logger),
            new ArrayAdapter(),
            $uhr,
            $logger,
            $standardTageslimit,
        );
    }
}

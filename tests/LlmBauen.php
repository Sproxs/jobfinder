<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFunktion;
use App\Repository\KiFreigabeRepository;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ApiKeyZugang;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnbieter;
use App\Service\Llm\LlmWegwahl;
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
        $verschluesselt = self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln($apiKey);
        $hinterlegtAm = new \DateTimeImmutable($am);
        $this->jobsuchenderAendern($jobsuchender, static fn (Jobsuchender $j) => $j->apiKeyHinterlegen($verschluesselt, $hinterlegtAm));
    }

    /**
     * Wie nach einem 401/403 von Anthropic (K5).
     */
    protected function apiKeyAlsUngueltigMarkieren(Jobsuchender $jobsuchender, \DateTimeImmutable $seit): void
    {
        $this->jobsuchenderAendern($jobsuchender, static fn (Jobsuchender $j) => $j->apiKeyUngueltigMarkieren($seit));
    }

    /**
     * Ein gespeicherter Key, der sich nicht entschlüsseln lässt, z. B. nach einem Wechsel des LLM_KEY_SCHLUESSEL
     * (Q6, Zustand NeuEingeben).
     *
     * @param string $am in der Zeitzone von PHP, wie die Zeitpunkte der Treffer in den Tests
     */
    protected function apiKeyNichtEntschluesselbar(Jobsuchender $jobsuchender, string $am = self::TEST_API_KEY_HINTERLEGT_AM): void
    {
        $hinterlegtAm = new \DateTimeImmutable($am);
        $this->jobsuchenderAendern($jobsuchender, static fn (Jobsuchender $j) => $j->apiKeyHinterlegen('mit anderem Server-Schlüssel verschlüsselt', $hinterlegtAm));
    }

    protected function apiKeyEntfernen(Jobsuchender $jobsuchender): void
    {
        $this->jobsuchenderAendern($jobsuchender, static fn (Jobsuchender $j) => $j->apiKeyLoeschen());
    }

    /**
     * Eine KI-Freigabe des Admins für den Jobsuchenden (ADR 0008), direkt in der Datenbank; mit $zugestimmtAm hat der
     * Jobsuchende schon zugestimmt.
     *
     * @param string|null $zugestimmtAm in der Zeitzone von PHP, wie die Zeitpunkte der Treffer in den Tests
     */
    /**
     * @param list<KiFunktion>|null $funktionen null = Bewerten und Vorausfüllen (wie eine Freigabe von vor #288)
     */
    protected function kiFreigabeAnlegen(Jobsuchender $jobsuchender, Jobsuchender $admin, int $tageslimit = 300, ?string $zugestimmtAm = self::TEST_API_KEY_HINTERLEGT_AM, ?array $funktionen = null, int $tageslimitAnschreiben = KiFreigabe::STANDARD_TAGESLIMIT_ANSCHREIBEN): KiFreigabe
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $jobsuchender = $entityManager->find(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender;
        $admin = $entityManager->find(Jobsuchender::class, $admin->getId()) ?? $admin;
        $funktionen ??= [KiFunktion::Bewerten, KiFunktion::Vorausfuellen];
        $freigabe = new KiFreigabe($jobsuchender, $admin, $tageslimit, $funktionen, new \DateTimeImmutable('2025-12-31 00:00:00'), $tageslimitAnschreiben);
        if (null !== $zugestimmtAm) {
            $freigabe->zustimmen($funktionen, new \DateTimeImmutable($zugestimmtAm));
        }
        $entityManager->persist($freigabe);
        $entityManager->flush();

        return $freigabe;
    }

    /**
     * Ändert das Objekt des Tests und das vom EntityManager verwaltete; nach einer Anfrage über den Test-Client sind
     * das verschiedene Objekte, und nur das verwaltete wird gespeichert.
     *
     * @param callable(Jobsuchender): void $aenderung
     */
    private function jobsuchenderAendern(Jobsuchender $jobsuchender, callable $aenderung): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $aenderung($jobsuchender);
        $verwaltet = null === $jobsuchender->getId() ? null : $entityManager->find(Jobsuchender::class, $jobsuchender->getId());
        if (null !== $verwaltet && $verwaltet !== $jobsuchender) {
            $aenderung($verwaltet);
        }
        $entityManager->flush();
    }

    /**
     * Das LLM mit dem angegebenen Anbieter, dem Server-Schlüssel der Testumgebung und einem eigenen Speicher für die
     * Pause bei aufgebrauchtem Guthaben.
     */
    protected function llmBauen(LlmAnbieter $anbieter, int $standardTageslimit = 300, ?ClockInterface $uhr = null, ?LoggerInterface $logger = null, int $standardTageslimitAnschreiben = 20): Llm
    {
        $container = self::getContainer();
        $uhr ??= $container->get(ClockInterface::class);
        $logger ??= new NullLogger();

        $zugang = new ApiKeyZugang($container->get(ApiKeyVerschluesselung::class), $container->get(EntityManagerInterface::class), $uhr, $logger);

        return new Llm(
            $anbieter,
            $container->get(LlmVerbrauchRepository::class),
            $zugang,
            new LlmWegwahl($zugang, $container->get(KiFreigabeRepository::class)),
            new ArrayAdapter(),
            $uhr,
            $logger,
            $standardTageslimit,
            $standardTageslimitAnschreiben,
        );
    }
}

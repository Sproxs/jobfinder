<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Der eigene API-Key eines Jobsuchenden auf dem Weg zum Call (ADR 0006): sein Zustand, der entschlüsselte Key
 * unmittelbar vor dem Call und das Markieren als ungültig, wenn Anthropic ihn abweist (K5).
 *
 * Der Klartext entsteht nur in apiKey() und wird nirgends gespeichert; Messages tragen nur IDs.
 */
final readonly class ApiKeyZugang
{
    public function __construct(
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Ob für den Jobsuchenden Calls möglich sind. Prüft auch, dass sich der Key entschlüsseln lässt; der Klartext
     * wird dabei sofort verworfen.
     */
    public function zustand(Jobsuchender $jobsuchender): ApiKeyZustand
    {
        $verschluesselt = $jobsuchender->getApiKeyVerschluesselt();
        if (null === $verschluesselt) {
            return ApiKeyZustand::Fehlt;
        }
        if (null !== $jobsuchender->getApiKeyUngueltigSeit()) {
            return ApiKeyZustand::Ungueltig;
        }

        try {
            $this->verschluesselung->entschluesseln($verschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            return ApiKeyZustand::NeuEingeben;
        }

        return ApiKeyZustand::Bereit;
    }

    /**
     * Der Key im Klartext, nur für den Call, der gleich folgt.
     *
     * @throws LlmFehler mit Grund „nicht eingerichtet“, wenn der Jobsuchende keinen gültigen, entschlüsselbaren Key
     *                   hat; die Meldung ist der Hinweis zum Zustand
     */
    public function apiKey(Jobsuchender $jobsuchender): string
    {
        $zustand = $this->zustand($jobsuchender);
        $verschluesselt = $jobsuchender->getApiKeyVerschluesselt();
        if (!$zustand->istBereit() || null === $verschluesselt) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, $zustand->hinweis());
        }

        try {
            return $this->verschluesselung->entschluesseln($verschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, ApiKeyZustand::NeuEingeben->hinweis());
        }
    }

    /**
     * Anthropic hat den Key mit 401/403 abgewiesen (K5): „ungültig seit“ jetzt, bis der Jobsuchende einen neuen
     * hinterlegt. Hat er inzwischen einen anderen Key hinterlegt, bleibt der neue unberührt.
     */
    public function alsUngueltigMarkieren(Jobsuchender $jobsuchender): void
    {
        $verschluesselt = $jobsuchender->getApiKeyVerschluesselt();
        if (null === $verschluesselt) {
            return;
        }
        // In der Zeitzone von PHP, wie Doctrine die Spalte (ohne Zeitzone) wieder liest
        $jetzt = $this->uhr->now()->setTimezone(new \DateTimeZone(date_default_timezone_get()));

        // Direkt in der Datenbank, damit es auch gilt, wenn das Objekt nicht (mehr) vom EntityManager verwaltet wird
        $this->entityManager->createQuery(
            'UPDATE '.Jobsuchender::class.' j SET j.apiKeyUngueltigSeit = :seit
             WHERE j.id = :id AND j.apiKeyVerschluesselt = :verschluesselt AND j.apiKeyUngueltigSeit IS NULL',
        )
            ->setParameter('seit', $jetzt, 'datetime_immutable')
            ->setParameter('id', $jobsuchender->getId())
            ->setParameter('verschluesselt', $verschluesselt)
            ->execute();
        $jobsuchender->apiKeyUngueltigMarkieren($jetzt);

        $this->logger->warning('API-Key von Jobsuchendem {jobsuchender} von Anthropic abgewiesen; bis zu einem neuen Key finden für ihn keine LLM-Calls statt.', [
            'jobsuchender' => $jobsuchender->getId(),
        ]);
    }
}

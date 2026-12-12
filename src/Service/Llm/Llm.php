<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Repository\LlmVerbrauchRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Der einzige Weg zu einem LLM-Call (Konzept § 4.6, ADR 0006): prüft den API-Key und das Tageslimit des
 * Jobsuchenden, für den der Call ist, schickt den Call mit seinem eigenen Key an den Anbieter und protokolliert jeden
 * Call als LlmVerbrauch, auch wenn die Antwort unbrauchbar ist. Kam keine Antwort (Netz- oder HTTP-Fehler), steht der
 * Call mit 0 Tokens und dem eingestellten Modell im Protokoll.
 *
 * - **API-Key:** Ohne gültigen, entschlüsselbaren Key findet kein Call statt (LlmFehler „nicht eingerichtet“ mit dem
 *   Hinweis aus ApiKeyZustand). Entschlüsselt wird erst unmittelbar vor dem Call. Meldet Anthropic 401/403, wird der
 *   Key als ungültig markiert (K5).
 * - **Löschfrist:** Für ein Konto in der Löschfrist findet kein Call statt (ADR 0007 E5), mit demselben Fehler wie
 *   ohne Key.
 * - **Tageslimit:** zählt die Calls des Jobsuchenden im Kalendertag (Europe/Berlin) über alle Zwecke; sein eigener
 *   Wert aus den Einstellungen, sonst LLM_TAGESLIMIT (K3). 0 heißt kein Call.
 * - **Guthaben:** Meldet Anthropic aufgebrauchtes Guthaben, gehen für den Jobsuchenden bis zum nächsten Kalendertag
 *   keine Calls mehr raus, wie beim Tageslimit (K5). Die Pause steht nur im Cache `llm_guthaben.cache`; geht sie
 *   verloren, kostet das höchstens einen weiteren abgewiesenen Call.
 */
final readonly class Llm
{
    public function __construct(
        private LlmAnbieter $anbieter,
        private LlmVerbrauchRepository $verbrauch,
        private ApiKeyZugang $zugang,
        private CacheItemPoolInterface $llmGuthabenCache,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
        #[Autowire(env: 'int:LLM_TAGESLIMIT')]
        private int $standardTageslimit,
    ) {
    }

    public function zustand(Jobsuchender $jobsuchender): ApiKeyZustand
    {
        return $this->zugang->zustand($jobsuchender);
    }

    /**
     * Ob für den Jobsuchenden Calls möglich sind: eigener Key hinterlegt, nicht als ungültig markiert, entschlüsselbar.
     */
    public function istEingerichtet(Jobsuchender $jobsuchender): bool
    {
        return $this->zugang->zustand($jobsuchender)->istBereit();
    }

    public function modell(): string
    {
        return $this->anbieter->modell();
    }

    /**
     * LLM_TAGESLIMIT: gilt für jeden Jobsuchenden ohne eigenes Tageslimit.
     */
    public function standardTageslimit(): int
    {
        return $this->standardTageslimit;
    }

    /**
     * Das Tageslimit des Jobsuchenden: sein eigener Wert aus den Einstellungen, sonst LLM_TAGESLIMIT.
     */
    public function tageslimit(Jobsuchender $jobsuchender): int
    {
        return $jobsuchender->getTageslimit() ?? $this->standardTageslimit;
    }

    /**
     * Calls des Jobsuchenden im heutigen Kalendertag (Europe/Berlin), alle Zwecke.
     */
    public function callsHeute(Jobsuchender $jobsuchender): int
    {
        return $this->verbrauch->anzahlSeit(Kalendertag::beginn($this->uhr->now()), $jobsuchender);
    }

    /**
     * Calls, die heute für den Jobsuchenden noch gehen, bevor sein Tageslimit erreicht ist.
     */
    public function restHeute(Jobsuchender $jobsuchender): int
    {
        return max(0, $this->tageslimit($jobsuchender) - $this->callsHeute($jobsuchender));
    }

    /**
     * Ob Anthropic heute schon aufgebrauchtes Guthaben gemeldet hat; dann gehen bis morgen keine Calls raus.
     */
    public function guthabenAufgebraucht(Jobsuchender $jobsuchender): bool
    {
        $eintrag = $this->llmGuthabenCache->getItem(self::guthabenSchluessel($jobsuchender));

        return $eintrag->isHit() && $eintrag->get() === $this->heute();
    }

    /**
     * @throws LlmFehler            ohne gültigen API-Key oder in der Löschfrist (Grund „nicht eingerichtet“, kein Call) oder wenn keine
     *                              brauchbare Antwort kam
     * @throws TageslimitErreicht   wenn heute schon so viele Calls stattfanden, wie das Tageslimit des Jobsuchenden
     *                              erlaubt; es findet kein Call statt
     * @throws GuthabenAufgebraucht wenn Anthropic heute aufgebrauchtes Guthaben gemeldet hat (dann ohne Call) oder es
     *                              mit diesem Call meldet
     */
    public function anfragen(LlmAnfrage $anfrage): LlmAntwort
    {
        $jobsuchender = $anfrage->jobsuchender;
        if ($jobsuchender->istInLoeschfrist()) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, 'Konto in der Löschfrist: Für dieses Konto finden keine LLM-Calls statt.');
        }
        $zustand = $this->zugang->zustand($jobsuchender);
        if (!$zustand->istBereit()) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, $zustand->hinweis());
        }
        if ($this->guthabenAufgebraucht($jobsuchender)) {
            throw new GuthabenAufgebraucht();
        }
        if ($this->restHeute($jobsuchender) <= 0) {
            throw new TageslimitErreicht($this->tageslimit($jobsuchender));
        }

        try {
            $antwort = $this->anbieter->anfragen($anfrage, $this->zugang->apiKey($jobsuchender));
        } catch (LlmFehler $fehler) {
            if (LlmFehlergrund::NichtEingerichtet !== $fehler->grund) {
                $this->protokollieren($anfrage, $fehler->verbrauch ?? new Tokenverbrauch($this->anbieter->modell(), 0, 0));
            }
            $this->logger->warning('LLM-Call ({zweck}) für Jobsuchenden {jobsuchender} fehlgeschlagen: {fehler}', [
                'zweck' => $anfrage->zweck->value,
                'jobsuchender' => $jobsuchender->getId(),
                'grund' => $fehler->grund->value,
                'fehler' => $fehler->getMessage(),
            ]);

            if (LlmFehlergrund::Zugang === $fehler->grund) {
                $this->zugang->alsUngueltigMarkieren($jobsuchender);
            }
            if (LlmFehlergrund::GuthabenAufgebraucht === $fehler->grund) {
                $this->bisMorgenPausieren($jobsuchender);

                throw new GuthabenAufgebraucht();
            }

            throw $fehler;
        }

        $this->protokollieren($anfrage, $antwort->verbrauch);

        return $antwort;
    }

    private function bisMorgenPausieren(Jobsuchender $jobsuchender): void
    {
        $eintrag = $this->llmGuthabenCache->getItem(self::guthabenSchluessel($jobsuchender));
        // Der Wert nennt den Kalendertag; die Ablaufzeit räumt den Eintrag nur auf.
        $eintrag->set($this->heute())->expiresAfter(2 * 86400);
        $this->llmGuthabenCache->save($eintrag);
    }

    /**
     * Der heutige Kalendertag in Europe/Berlin.
     */
    private function heute(): string
    {
        return $this->uhr->now()->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('Y-m-d');
    }

    private static function guthabenSchluessel(Jobsuchender $jobsuchender): string
    {
        return 'guthaben_aufgebraucht_'.($jobsuchender->getId() ?? 0);
    }

    private function protokollieren(LlmAnfrage $anfrage, Tokenverbrauch $verbrauch): void
    {
        $this->verbrauch->protokollieren(new LlmVerbrauch(
            $anfrage->jobsuchender,
            $anfrage->zweck,
            $verbrauch->modell,
            $verbrauch->inputTokens,
            $verbrauch->outputTokens,
            $this->uhr->now(),
        ));
    }
}

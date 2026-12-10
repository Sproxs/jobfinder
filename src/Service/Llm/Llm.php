<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\LlmVerbrauch;
use App\Repository\LlmVerbrauchRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Der einzige Weg zu einem LLM-Call (Konzept § 4.6): prüft das Tageslimit, schickt den Call an den Anbieter
 * und protokolliert jeden Call als LlmVerbrauch, auch wenn die Antwort unbrauchbar ist. Kam keine Antwort
 * (Netz- oder HTTP-Fehler), steht der Call mit 0 Tokens und dem eingestellten Modell im Protokoll.
 *
 * Das Tageslimit (LLM_TAGESLIMIT) zählt die Calls des Kalendertags (Europe/Berlin) über alle Zwecke und alle
 * Jobsuchenden.
 */
final readonly class Llm
{
    public function __construct(
        private LlmAnbieter $anbieter,
        private LlmVerbrauchRepository $verbrauch,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
        #[Autowire(env: 'int:LLM_TAGESLIMIT')]
        private int $tageslimit,
    ) {
    }

    public function istEingerichtet(): bool
    {
        return $this->anbieter->istEingerichtet();
    }

    public function modell(): string
    {
        return $this->anbieter->modell();
    }

    public function tageslimit(): int
    {
        return $this->tageslimit;
    }

    /**
     * Calls, die heute noch gehen, bevor das Tageslimit erreicht ist.
     */
    public function restHeute(): int
    {
        return max(0, $this->tageslimit - $this->verbrauch->anzahlSeit(Kalendertag::beginn($this->uhr->now())));
    }

    /**
     * @throws TageslimitErreicht wenn heute schon LLM_TAGESLIMIT Calls stattfanden; es findet kein Call statt
     * @throws LlmFehler          ohne API-Key (kein Call) oder wenn keine brauchbare Antwort kam
     */
    public function anfragen(LlmAnfrage $anfrage): LlmAntwort
    {
        if (!$this->anbieter->istEingerichtet()) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, 'ANTHROPIC_API_KEY ist leer');
        }
        if ($this->restHeute() <= 0) {
            throw new TageslimitErreicht($this->tageslimit);
        }

        try {
            $antwort = $this->anbieter->anfragen($anfrage);
        } catch (LlmFehler $fehler) {
            if (LlmFehlergrund::NichtEingerichtet !== $fehler->grund) {
                $this->protokollieren($anfrage, $fehler->verbrauch ?? new Tokenverbrauch($this->anbieter->modell(), 0, 0));
            }
            $this->logger->warning('LLM-Call ({zweck}) fehlgeschlagen: {fehler}', [
                'zweck' => $anfrage->zweck->value,
                'grund' => $fehler->grund->value,
                'fehler' => $fehler->getMessage(),
            ]);

            throw $fehler;
        }

        $this->protokollieren($anfrage, $antwort->verbrauch);

        return $antwort;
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

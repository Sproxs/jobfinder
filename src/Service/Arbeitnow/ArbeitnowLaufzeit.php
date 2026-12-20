<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use App\Repository\AnzeigeRepository;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Laufzeit von Arbeitnow-Anzeigen (Konzept § 4.3 „Verschwunden“, #232): Eine Arbeitnow-Anzeige gilt
 * ARBEITNOW_LAUFZEIT_TAGE nach ihrem ersten Erscheinen im Feed als verschwunden, auch wenn sie noch im Feed steht.
 * Einen Voll-Abgleich gibt es nicht, weil Anzeigen nach etwa einer Woche aus dem Feed fallen, egal ob die Stelle
 * besetzt ist. Taucht eine verschwundene Anzeige wieder auf, macht die Zuordnung sie wieder aktiv, und ihre Laufzeit
 * beginnt neu (`Anzeige::getAktivSeit()`). Hat eine Stelle danach keine aktive Anzeige mehr, ist sie nicht mehr
 * ausgeschrieben (VerschwundeneAnzeigen, § 4.4 Punkt 4). Fragt Arbeitnow nicht ab.
 */
final readonly class ArbeitnowLaufzeit
{
    /** Standard für ARBEITNOW_LAUFZEIT_TAGE (PO 18.12.2026, #230) */
    public const int LAUFZEIT_TAGE = 30;

    public function __construct(
        private AnzeigeRepository $anzeigen,
        private VerschwundeneAnzeigen $verschwundeneAnzeigen,
        private ClockInterface $uhr,
        #[Autowire(env: 'int:ARBEITNOW_LAUFZEIT_TAGE')]
        private int $laufzeitTage,
        private LoggerInterface $logger,
    ) {
        if ($laufzeitTage < 1) {
            throw new \InvalidArgumentException(\sprintf('ARBEITNOW_LAUFZEIT_TAGE muss mindestens 1 sein, nicht %d.', $laufzeitTage));
        }
    }

    /**
     * Markiert die Arbeitnow-Anzeigen als verschwunden, deren Laufzeit abgelaufen ist, und schreibt die Zahl ins Log.
     *
     * @return int Zahl der Anzeigen, die dabei verschwunden sind
     */
    public function pruefen(): int
    {
        $grenze = $this->uhr->now()->modify(\sprintf('-%d days', $this->laufzeitTage));
        $abgelaufen = $this->anzeigen->aktiveAktivSeitVor(ArbeitnowNormalisierung::QUELLE, $grenze);
        if ([] !== $abgelaufen) {
            $this->verschwundeneAnzeigen->markieren($abgelaufen);
        }

        $this->logger->info(
            'Arbeitnow-Laufzeit geprüft: {anzahl} Anzeigen verschwunden (älter als {tage} Tage)',
            ['anzahl' => \count($abgelaufen), 'tage' => $this->laufzeitTage],
        );

        return \count($abgelaufen);
    }
}

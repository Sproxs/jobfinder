<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Service\Sichtung\Sichten;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Laufzeit von Anzeigen aus Mails (Konzept § 4.3 „Laufzeit“, #254): Eine Anzeige aus einer Mail gilt
 * ALERT_MAIL_LAUFZEIT_TAGE nach der letzten Mail, die sie nennt (`Anzeige::getZuletztGesehen()`), als verschwunden.
 * Nennt eine neue Mail sie wieder, macht die Zuordnung sie wieder aktiv (AnzeigenAusMail). Hat die Stelle für den
 * Empfänger danach keine aktive Anzeige mehr, die er sehen darf, ist sie für ihn nicht mehr ausgeschrieben
 * (§ 4.4 Punkt 4, `Stelle::fuer()`).
 *
 * Abweichend von § 3 (B1) wird die Stelle danach für den Empfänger neu gesichtet (vom PO am 25.12.2026 entschieden,
 * § 4.5 „Keyword-Ausnahme“): Ohne aktive Anzeige aus einer Mail entfällt die Keyword-Ausnahme, ein Treffer, der nur
 * durch sie entstand, fällt weg. Für ein ruhendes Konto (Löschfrist, wartend) wird nicht gesichtet (§ 4.5). Für andere
 * Jobsuchende ändert sich nichts.
 */
final readonly class AnzeigenAusMailLaufzeit
{
    /** Standard für ALERT_MAIL_LAUFZEIT_TAGE (PO 22.12.2026, #249) */
    public const int LAUFZEIT_TAGE = 30;

    public function __construct(
        private AnzeigeRepository $anzeigen,
        private VerschwundeneAnzeigen $verschwundeneAnzeigen,
        private Sichten $sichten,
        private ClockInterface $uhr,
        #[Autowire(env: 'int:ALERT_MAIL_LAUFZEIT_TAGE')]
        private int $laufzeitTage,
        private LoggerInterface $logger,
    ) {
        if ($laufzeitTage < 1) {
            throw new \InvalidArgumentException(\sprintf('ALERT_MAIL_LAUFZEIT_TAGE muss mindestens 1 sein, nicht %d.', $laufzeitTage));
        }
    }

    /**
     * Markiert die Anzeigen aus Mails als verschwunden, deren letzte Mail länger als die Laufzeit her ist, sichtet ihre
     * Stellen für die Empfänger neu und schreibt die Zahl ins Log.
     *
     * @return int Zahl der Anzeigen, die dabei verschwunden sind
     */
    public function pruefen(): int
    {
        $grenze = $this->uhr->now()->modify(\sprintf('-%d days', $this->laufzeitTage));
        $abgelaufen = $this->anzeigen->aktiveZuletztGesehenVor(Anzeige::QUELLEN_AUS_MAILS, $grenze);
        if ([] !== $abgelaufen) {
            $this->verschwundeneAnzeigen->markieren($abgelaufen);
            foreach (self::empfaengerUndStellen($abgelaufen) as [$empfaenger, $stelle]) {
                if (!$empfaenger->ruht()) {
                    $this->sichten->stelleSichtenFuer($empfaenger, $stelle);
                }
            }
        }

        $this->logger->info(
            'Laufzeit der Anzeigen aus Mails geprüft: {anzahl} Anzeigen verschwunden (letzte Mail älter als {tage} Tage)',
            ['anzahl' => \count($abgelaufen), 'tage' => $this->laufzeitTage],
        );

        return \count($abgelaufen);
    }

    /**
     * Jedes Paar aus Empfänger und Stelle einmal, auch wenn er mehrere abgelaufene Anzeigen an derselben Stelle hat.
     *
     * @param list<Anzeige> $anzeigen
     *
     * @return list<array{Jobsuchender, Stelle}>
     */
    private static function empfaengerUndStellen(array $anzeigen): array
    {
        $paare = [];
        foreach ($anzeigen as $anzeige) {
            $empfaenger = $anzeige->getHinzugefuegtVon() ?? throw new \LogicException('Eine Anzeige aus einer Mail hat einen Empfänger.');
            $stelle = $anzeige->getStelle();
            $paare[spl_object_id($empfaenger).':'.spl_object_id($stelle)] = [$empfaenger, $stelle];
        }

        return array_values($paare);
    }
}

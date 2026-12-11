<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\QuellenLaufArt;
use App\Repository\QuellenLaufRepository;
use App\Schedule;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Wann der nächste reguläre BA-Lauf voraussichtlich startet, für „Erste Schritte“ auf der leeren Trefferliste.
 *
 * Der Scheduler verrät seinen nächsten Termin nicht. Geschätzt wird deshalb aus dem Start des letzten regulären
 * Quellenlaufs plus BA_LAUF_INTERVALL, so oft, bis der Zeitpunkt in der Zukunft liegt: Ein Lauf ohne Abfragen
 * (kein aktives Suchprofil) hinterlässt keinen Quellenlauf, der Takt geht trotzdem weiter.
 */
final readonly class NaechsterRegulaererLauf
{
    private int $sekunden;

    public function __construct(
        private QuellenLaufRepository $quellenlaeufe,
        private ClockInterface $uhr,
        /* Abstand zwischen zwei regulären BA-Läufen wie im Scheduler, z. B. `4 hours` */
        #[Autowire(env: 'BA_LAUF_INTERVALL')]
        string $intervall = Schedule::BA_LAUF_INTERVALL,
    ) {
        $this->sekunden = self::sekunden($intervall);
    }

    /**
     * Voraussichtlicher Start des nächsten regulären Laufs; null, solange es noch keinen regulären Lauf gab.
     */
    public function zeitpunkt(): ?\DateTimeImmutable
    {
        $letzter = $this->quellenlaeufe->letzterGestarteter(BaNormalisierung::QUELLE, QuellenLaufArt::Regulaer);

        return self::berechnen($letzter?->getGestartet(), $this->sekunden, $this->uhr->now());
    }

    /**
     * Das Intervall lesbar, z. B. „alle 4 Stunden“.
     */
    public function intervall(): string
    {
        return self::intervallLesbar($this->sekunden);
    }

    /**
     * Erster Zeitpunkt nach $jetzt im Takt von $sekunden ab $letzterStart; null ohne letzten Start.
     */
    public static function berechnen(?\DateTimeImmutable $letzterStart, int $sekunden, \DateTimeImmutable $jetzt): ?\DateTimeImmutable
    {
        if (null === $letzterStart) {
            return null;
        }

        $abstand = $jetzt->getTimestamp() - $letzterStart->getTimestamp();
        $takte = $abstand < 0 ? 1 : intdiv($abstand, $sekunden) + 1;

        return $letzterStart->modify(\sprintf('+%d seconds', $takte * $sekunden));
    }

    /**
     * Länge eines Intervalls wie `4 hours` in Sekunden, gerechnet wie Symfonys `RecurringMessage::every()`.
     *
     * @throws \InvalidArgumentException wenn das Intervall nicht positiv ist
     */
    public static function sekunden(string $intervall): int
    {
        $start = new \DateTimeImmutable('@0');
        $sekunden = $start->modify('+'.$intervall)->getTimestamp() - $start->getTimestamp();
        if ($sekunden <= 0) {
            throw new \InvalidArgumentException(\sprintf('Ungültiges Intervall „%s“ für BA_LAUF_INTERVALL, erwartet z. B. „4 hours“.', $intervall));
        }

        return $sekunden;
    }

    public static function intervallLesbar(int $sekunden): string
    {
        if (3600 === $sekunden) {
            return 'jede Stunde';
        }
        if (0 === $sekunden % 3600) {
            return \sprintf('alle %d Stunden', intdiv($sekunden, 3600));
        }

        return \sprintf('alle %d Minuten', intdiv($sekunden, 60));
    }
}

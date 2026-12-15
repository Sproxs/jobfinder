<?php

declare(strict_types=1);

namespace App\Service\Bewerbung;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Termin;
use App\Repository\SichtungRepository;
use App\Repository\TerminRepository;
use App\Service\Llm\Kalendertag;
use Psr\Clock\ClockInterface;

/**
 * Bewerbungsübersicht (#214, Konzept § 4.11): die laufenden Bewerbungen mit Stand, „seit“, nächstem Termin und
 * Funkstille, dazu die nächsten Termine über alle Treffer.
 */
final readonly class Bewerbungsuebersicht
{
    /** „Nächste Termine“: von heute bis heute + so viele Tage, beide eingeschlossen */
    public const int NAECHSTE_TERMINE_TAGE = 14;

    public function __construct(
        private SichtungRepository $sichtungen,
        private TerminRepository $termine,
        private Funkstille $funkstille,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Die laufenden Bewerbungen (mit $abgeschlossene auch die bei „Verworfen“ oder „Absage“, die vorher laufend
     * waren). Sortiert nach dem nächsten Termin (früheste zuerst, ohne Termin danach), dann nach dem ältesten
     * Standwechsel, bei Gleichstand nach dem zuerst angelegten Treffer.
     *
     * @return list<Bewerbungszeile>
     */
    public function bewerbungen(Jobsuchender $jobsuchender, bool $abgeschlossene): array
    {
        $sichtungen = $this->sichtungen->bewerbungen($jobsuchender, $abgeschlossene);
        $termine = $this->termine->vonSichtungen($sichtungen);
        $heute = $this->heute()->format('Y-m-d');

        $zeilen = [];
        foreach ($sichtungen as $sichtung) {
            $eigene = $termine[(int) $sichtung->getId()] ?? [];
            $naechster = null;
            foreach ($eigene as $termin) {
                if ($termin->getDatum()->format('Y-m-d') >= $heute) {
                    $naechster = $termin;
                    break;
                }
            }
            $zeilen[] = new Bewerbungszeile($sichtung, $sichtung->getStellenansicht(), $naechster, $this->funkstilleBei($sichtung, $eigene));
        }

        usort($zeilen, static fn (Bewerbungszeile $a, Bewerbungszeile $b): int => self::reihenfolge($a) <=> self::reihenfolge($b));

        return $zeilen;
    }

    /**
     * Die Termine an allen Treffern des Jobsuchenden von heute bis in NAECHSTE_TERMINE_TAGE Tagen, nach Datum und
     * Uhrzeit.
     *
     * @return list<Termin>
     */
    public function naechsteTermine(Jobsuchender $jobsuchender): array
    {
        $heute = $this->heute();

        return $this->termine->vonJobsuchendemZwischen($jobsuchender, $heute, $heute->modify(\sprintf('+%d days', self::NAECHSTE_TERMINE_TAGE)));
    }

    /**
     * Ob am Treffer Funkstille besteht (Funkstille), mit den Tagen aus den Einstellungen seines Jobsuchenden.
     *
     * @param list<Termin> $termine alle Termine des Treffers
     */
    public function funkstilleBei(Sichtung $sichtung, array $termine): bool
    {
        $stand = $sichtung->getBewerbungsstand();
        $seit = $sichtung->getStandGeaendertAm();
        if (null === $stand || null === $seit) {
            return false;
        }

        return $this->funkstille->besteht(
            $stand,
            $seit,
            array_map(static fn (Termin $termin): \DateTimeImmutable => $termin->getDatum(), $termine),
            $this->clock->now(),
            $sichtung->getJobsuchender()->getFunkstilleTage(),
        );
    }

    /**
     * Heute in Europe/Berlin, 00:00.
     */
    private function heute(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('Y-m-d'));
    }

    /**
     * @return array{int, string, string, int}
     */
    private static function reihenfolge(Bewerbungszeile $zeile): array
    {
        $termin = $zeile->naechsterTermin;
        $seit = $zeile->sichtung->getStandGeaendertAm();

        return [
            null === $termin ? 1 : 0,
            null === $termin ? '' : $termin->getDatum()->format('Y-m-d').(null === $termin->getUhrzeit() ? ' 0' : ' 1'.$termin->getUhrzeit()->format('H:i')).\sprintf(' %012d', (int) $termin->getId()),
            null === $seit ? '' : $seit->format('Y-m-d H:i:s'),
            (int) $zeile->sichtung->getId(),
        ];
    }
}

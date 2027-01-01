<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\PassenderTreffer;
use PHPUnit\Framework\TestCase;

/**
 * Für welche Treffer der Jobfinder die Originalanzeige abruft und sich automatisch bewirbt (#300, #344, Konzept § 4.12,
 * Ablauf 1): „Neu“ und „Gemerkt“ mit Score ab der Schwelle, mit Wunsch „Bewerben“ ohne Mindest-Score, nie gestoppte; nur
 * bei freigegebenen Konten, die nicht ruhen.
 */
final class PassenderTrefferTest extends TestCase
{
    public function testNeuAbScore75(): void
    {
        self::assertTrue(PassenderTreffer::ist(self::treffer(), 75));
        self::assertTrue(PassenderTreffer::ist(self::treffer(), 100));
        self::assertFalse(PassenderTreffer::ist(self::treffer(), 74));
        self::assertFalse(PassenderTreffer::ist(self::treffer(), null), 'ohne Bewertung');
    }

    public function testDieSchwelleStelltDerJobsuchendeEin(): void
    {
        $treffer = self::treffer();
        $treffer->getJobsuchender()->bewerbungsgrenzenAendern(60, 5);

        self::assertTrue(PassenderTreffer::ist($treffer, 60));
        self::assertFalse(PassenderTreffer::ist($treffer, 59));

        $treffer->getJobsuchender()->bewerbungsgrenzenAendern(90, 5);
        self::assertFalse(PassenderTreffer::ist($treffer, 89));
        self::assertTrue(PassenderTreffer::ist($treffer, 90));
    }

    public function testGemerktWieNeuAbDerSchwelle(): void
    {
        $treffer = self::treffer();
        $treffer->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable('2026-12-29'));

        self::assertTrue(PassenderTreffer::ist($treffer, 75));
        self::assertFalse(PassenderTreffer::ist($treffer, 74));
        self::assertFalse(PassenderTreffer::ist($treffer, null), 'Merken allein startet nichts');
    }

    public function testMitWunschBewerbenOhneMindestScoreAusNeuUndGemerkt(): void
    {
        foreach ([Bewerbungsstand::Neu, Bewerbungsstand::Interessant] as $stand) {
            $treffer = self::treffer();
            if (Bewerbungsstand::Neu !== $stand) {
                $treffer->standWechseln($stand, new \DateTimeImmutable('2026-12-29'));
            }
            $treffer->bewerbenWuenschen(new \DateTimeImmutable('2026-12-29 10:00'));

            self::assertTrue(PassenderTreffer::ist($treffer, null), $stand->value);
            self::assertTrue(PassenderTreffer::ist($treffer, 10), $stand->value);
        }
    }

    public function testGestopptNieBisZumNaechstenBewerben(): void
    {
        $treffer = self::treffer();
        $treffer->bewerbenWuenschen(new \DateTimeImmutable('2026-12-29 10:00'));
        $treffer->bewerbungStoppen(new \DateTimeImmutable('2026-12-29 11:00'));

        self::assertFalse(PassenderTreffer::ist($treffer, 95), 'auch ab der Schwelle nicht');

        $treffer->bewerbenWuenschen(new \DateTimeImmutable('2026-12-29 12:00'));
        self::assertTrue(PassenderTreffer::ist($treffer, 10));
    }

    public function testAndereStaendeNicht(): void
    {
        foreach ([Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Angebot, Bewerbungsstand::Verworfen, Bewerbungsstand::Absage] as $stand) {
            $treffer = self::treffer();
            $treffer->standWechseln($stand, new \DateTimeImmutable('2026-12-29'));
            self::assertFalse(PassenderTreffer::ist($treffer, 90), $stand->value);
        }
    }

    public function testNurFreigegebeneKontenDieNichtRuhen(): void
    {
        self::assertFalse(PassenderTreffer::ist(self::treffer(freigegeben: false), 90));

        $loeschfrist = self::treffer();
        $loeschfrist->getJobsuchender()->loeschungBeantragen(new \DateTimeImmutable('2026-12-29'));
        self::assertFalse(PassenderTreffer::ist($loeschfrist, 90));

        $wartend = new Jobsuchender('ben@example.org', new \DateTimeImmutable('2026-12-01'));
        $wartend->bestaetigen(new \DateTimeImmutable('2026-12-01'));
        $wartend->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-01'));
        self::assertTrue($wartend->istWartend());
        self::assertFalse(PassenderTreffer::ist(self::treffer(jobsuchender: $wartend), 90));
    }

    public function testNurTreffer(): void
    {
        $jobsuchender = self::jobsuchender(true);
        $sichtung = new Sichtung($jobsuchender, new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29')), new \DateTimeImmutable('2026-12-29'));

        self::assertFalse(PassenderTreffer::ist($sichtung, 90));
    }

    private static function treffer(bool $freigegeben = true, ?Jobsuchender $jobsuchender = null): Sichtung
    {
        $sichtung = new Sichtung($jobsuchender ?? self::jobsuchender($freigegeben), new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29')), new \DateTimeImmutable('2026-12-29'));
        $sichtung->manuellAufnehmen(new \DateTimeImmutable('2026-12-29'));

        return $sichtung;
    }

    private static function jobsuchender(bool $freigegeben): Jobsuchender
    {
        $jobsuchender = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        $jobsuchender->bestaetigen(new \DateTimeImmutable('2026-12-01'));
        $jobsuchender->zulassen(new \DateTimeImmutable('2026-12-01'));
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-01'));
        }

        return $jobsuchender;
    }
}

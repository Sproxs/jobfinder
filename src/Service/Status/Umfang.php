<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Wie viel der Jobfinder gerade zu tun hat (Auslastung, Konzept § 4.7), serverweit gezählt.
 */
final readonly class Umfang
{
    public function __construct(
        public int $jobsuchende,
        public int $aktiveSuchprofile,
        /** So viele BA-Abfragen ergäben die aktiven Suchprofile jetzt; gleiche Abfragen sind zusammengelegt */
        public int $baAbfragenProLauf,
        /** Stellen mit mindestens einer aktiven Anzeige gleich welcher Quelle */
        public int $stellenMitAktiverAnzeige,
    ) {
    }
}

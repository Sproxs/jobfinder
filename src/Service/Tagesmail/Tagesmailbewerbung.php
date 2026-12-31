<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Eine automatische Bewerbung, wie die Tagesmail sie nennt (Konzept § 4.8, § 4.12, #305): Titel und Firma der Stelle
 * (wie der Jobsuchende sie sieht, Stellenansicht) und der Link zur Detailansicht; bei einer verschickten der Zeitpunkt,
 * ob es ein Probelauf war, ob sie an eine Freemail-Adresse ging und woher die Adresse stammt (#327), bei einer wartenden
 * die Gründe. Keine Adressen.
 */
final readonly class Tagesmailbewerbung
{
    /**
     * @param list<string> $gruende Gründe des Wartens als Text; leer bei verschickten
     */
    public function __construct(
        public int $sichtungId,
        public string $titel,
        public string $firma,
        /** Link zur Detailansicht des Treffers, beginnt mit `DEFAULT_URI` */
        public string $link,
        /** Wann die Mail rausging, z. B. „29.12.2026, 10:15 Uhr“; null bei wartenden */
        public ?string $verschicktAm = null,
        /** Ob sie im Probelauf an die eigene Adresse ging */
        public bool $probelauf = false,
        /** Ob die Bewerbungsadresse eine Freemail-Adresse ist (Festlegung 2) */
        public bool $freemail = false,
        public array $gruende = [],
        /** Bei verschickten: wo die Bewerbungsadresse herkommt, z. B. „auf der Webseite der Firma“ (#327); null = unbekannt */
        public ?string $fundort = null,
    ) {
    }
}

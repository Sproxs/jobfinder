<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\Sichtung;
use App\Entity\Stellenansicht;
use App\Entity\Wartegrund;
use App\Service\Bewerbungsadresse\Adressgrund;
use App\Service\Bewerbungsadresse\AllgemeineAdresse;

/**
 * Eine automatische Bewerbung auf der Seite „Bewerbungen“ (#304): wartend, geplant oder verschickt.
 */
final readonly class AutomatischBewerbenZeile
{
    /**
     * @param list<Wartegrund> $gruende
     */
    public function __construct(
        public Sichtung $sichtung,
        public Stellenansicht $stelle,
        public AutomatischeBewerbung $bewerbung,
        /** Gründe des Wartens; bei einer versandfertigen ohne Bewerbungsadresse KeineBewerbungsadresse */
        public array $gruende = [],
        /** Kurzer Stand für geplante (etwa „wird vorbereitet“, „aus dem Probelauf, wird nachgeholt“) oder ein Hinweis */
        public ?string $stand = null,
        /** An wen sie geht oder ging (im Probelauf: an wen sie gegangen wäre); null = keine Adresse */
        public ?string $empfaenger = null,
        public bool $freemail = false,
        /** Ob es den Knopf „Abschicken“ gibt (Bewerbungsfreigabe) */
        public bool $abschickbar = false,
        /** Ob der Treffer keine Bewerbungsadresse hat; dann gibt es „Link öffnen“ und „Habe mich beworben“ */
        public bool $ohneAdresse = false,
        /** Link zum Bewerben ohne Mail: Bewerbungslink aus Originalanzeige oder Webseite der Firma, sonst der Link der Anzeige */
        public ?string $link = null,
        public ?\DateTimeImmutable $verschicktAm = null,
        public bool $probelauf = false,
        /** Seite der Firma, auf der die Adresse steht, wenn sie von der Webseite der Firma stammt (#327) */
        public ?string $webseite = null,
        /** Wann die Webseite der Firma abgerufen wurde (#327) */
        public ?\DateTimeImmutable $webseiteAm = null,
        /** Ob sie wartet, weil ihre Prüfung bei „Claude-Abo“ seit 4 Stunden offen ist (#368, OffenePruefung); `stand` nennt seit wann */
        public bool $pruefungOffen = false,
        /** Ohne Bewerbungsadresse: warum (#365, Regel 1) */
        public ?Adressgrund $adressgrund = null,
        /** Ohne Bewerbungsadresse: die allgemeine Adresse, die der Jobsuchende übernehmen kann (#365, Regel 2) */
        public ?AllgemeineAdresse $allgemeineAdresse = null,
        /** Ohne Bewerbungsadresse: ob es den Knopf „Erneut suchen“ gibt (#366, Regel 4) */
        public bool $erneutSuchen = false,
        /** Ohne Bewerbungsadresse: ob die Suche gerade wiederholt wird; bis dahin gilt das bisherige Ergebnis (#366, Regel 6) */
        public bool $wirdErneutGesucht = false,
    ) {
    }
}

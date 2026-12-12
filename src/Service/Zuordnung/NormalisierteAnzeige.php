<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;

/**
 * Eine Anzeige im gemeinsamen Schema aller Quellen (Pipeline-Schritt 2, Normalisieren).
 * Jeder Quellen-Adapter liefert dieses Format; die Zuordnung kennt keine Quelle.
 * Firma und Titel kommen roh, wie die Quelle sie liefert; normalisiert wird an der Stelle.
 *
 * Eine manuelle Anzeige nennt den Jobsuchenden, der sie hinzugefügt hat. Sie ist privat (ADR 0007, E6): Ihre Angaben
 * gelten nur für ihn. Übernommen werden dann Firma, Titel, Beschreibung und Orte; Branche, Arbeitsmodell, Gehalt und
 * Vermittlerstelle trägt eine manuelle Anzeige nicht.
 */
final readonly class NormalisierteAnzeige
{
    /**
     * @param string                  $quelle              Kennung der Quelle, z. B. `ba`
     * @param list<NormalisierterOrt> $orte
     * @param array<mixed>            $rohdaten            Antwort der Quelle, wie abgerufen
     * @param ?int                    $gehaltMin           Jahresbrutto Vollzeit laut Quelle; null = unbekannt
     * @param ?bool                   $istVermittlerstelle laut Quelle; null = unbekannt
     * @param ?Jobsuchender           $hinzugefuegtVon     nur bei einer manuellen Anzeige: wem sie gehört
     */
    public function __construct(
        public string $quelle,
        public string $externeId,
        public string $firma,
        public string $titel,
        public array $orte = [],
        public ?string $url = null,
        public array $rohdaten = [],
        public ?\DateTimeImmutable $veroeffentlichtAm = null,
        public ?string $beschreibung = null,
        public ?string $branche = null,
        public Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt,
        public ?int $gehaltMin = null,
        public ?int $gehaltMax = null,
        public bool $gehaltHochgerechnet = false,
        public ?bool $istVermittlerstelle = null,
        public ?Jobsuchender $hinzugefuegtVon = null,
    ) {
    }
}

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
 * Eine private Anzeige (manuell oder aus einer Mail) nennt den Jobsuchenden, dem sie gehört (ADR 0007, E6): Ihre
 * Angaben gelten nur für ihn. Übernommen werden dann Firma, Titel, Beschreibung, Orte und ein bekanntes Arbeitsmodell
 * (bisher nur aus Mails, #293) an die Anzeige; Branche, Gehalt und Vermittlerstelle trägt eine private Anzeige nicht.
 */
final readonly class NormalisierteAnzeige
{
    /**
     * @param string                  $quelle                     Kennung der Quelle, z. B. `ba`
     * @param list<NormalisierterOrt> $orte
     * @param array<mixed>            $rohdaten                   Antwort der Quelle, wie abgerufen
     * @param ?int                    $gehaltMin                  Jahresbrutto Vollzeit laut Quelle; null = unbekannt
     * @param ?bool                   $istVermittlerstelle        laut Quelle; null = unbekannt
     * @param ?Jobsuchender           $hinzugefuegtVon            nur bei einer privaten Anzeige: wem sie gehört
     * @param ?string                 $originalLinkVerschluesselt nur bei einer Anzeige aus einer Mail: der Link aus der
     *                                                            Mail, schon verschlüsselt (#252)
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
        public ?string $originalLinkVerschluesselt = null,
    ) {
    }

    /**
     * Dieselbe Anzeige mit anderen Orten, etwa nach dem Geocoding.
     *
     * @param list<NormalisierterOrt> $orte
     */
    public function mitOrten(array $orte): self
    {
        return new self(
            quelle: $this->quelle,
            externeId: $this->externeId,
            firma: $this->firma,
            titel: $this->titel,
            orte: $orte,
            url: $this->url,
            rohdaten: $this->rohdaten,
            veroeffentlichtAm: $this->veroeffentlichtAm,
            beschreibung: $this->beschreibung,
            branche: $this->branche,
            arbeitsmodell: $this->arbeitsmodell,
            gehaltMin: $this->gehaltMin,
            gehaltMax: $this->gehaltMax,
            gehaltHochgerechnet: $this->gehaltHochgerechnet,
            istVermittlerstelle: $this->istVermittlerstelle,
            hinzugefuegtVon: $this->hinzugefuegtVon,
            originalLinkVerschluesselt: $this->originalLinkVerschluesselt,
        );
    }
}

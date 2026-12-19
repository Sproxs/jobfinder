<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;

/**
 * Beim Trennen (Konzept § 4.4 Punkt 3, Entscheidung 8 des PO vom 18.12.2026) berechnet die alte Stelle Orte und
 * unbekannte Angaben aus ihren verbliebenen Anzeigen anderer Quellen als „manuell“ neu, nach den Regeln aus § 4.4;
 * Firma und Titel bleiben.
 *
 * - Ein Ort bleibt, wenn eine verbliebene Anzeige ihn nennt; sonst entfällt er. Was eine verbliebene Anzeige nennt
 *   und der Stelle fehlt, wird ergänzt.
 * - Eine Angabe (Beschreibung, Branche, Arbeitsmodell, Gehalt), die eine verbliebene Anzeige liefert, bleibt, wie sie
 *   ist, die Beschreibung samt `beschreibung_seit`: Sie kam nicht nur aus der abgetrennten Anzeige, und bekannte
 *   Angaben bleiben (§ 4.4). Liefert keine verbliebene Anzeige sie, ist sie unbekannt und kommt von der ersten
 *   verbliebenen Anzeige, die sie hat (in der Reihenfolge, in der sie zur Stelle kamen), sonst bleibt sie unbekannt.
 *   Eine so gefüllte Beschreibung hat die Stelle seit dem Trennen (`beschreibung_seit`, siehe Stelle::fuer()).
 * - „Vermittlerstelle: ja“ setzt sich durch, sonst gilt der erste bekannte Wert.
 *
 * Maßgeblich ist, was die verbliebenen Anzeigen heute liefern, aus ihren Rohdaten neu gelesen (AnzeigeNeuLesen).
 */
final class AngabenNachTrennen
{
    /**
     * @param list<NormalisierteAnzeige> $verbliebene die übrigen Anzeigen anderer Quellen als „manuell“, in der
     *                                                Reihenfolge, in der sie zur Stelle kamen
     */
    public static function neuBerechnen(Stelle $stelle, array $verbliebene, \DateTimeImmutable $am): void
    {
        foreach ($stelle->getOrte() as $ort) {
            if (!array_any($verbliebene, static fn (NormalisierteAnzeige $a): bool => array_any($a->orte, static fn (NormalisierterOrt $o): bool => $ort->istGleicherOrt($o->label, $o->plz)))) {
                $stelle->ortEntfernen($ort);
            }
        }
        foreach ($verbliebene as $anzeige) {
            foreach ($anzeige->orte as $ort) {
                $stelle->ortErgaenzen($ort->label, $ort->plz, $ort->lat, $ort->lon);
            }
        }

        $beschreibung = $stelle->getBeschreibung();
        if (null === $beschreibung || !array_any($verbliebene, static fn (NormalisierteAnzeige $a): bool => $a->beschreibung === $beschreibung)) {
            $neu = array_find($verbliebene, static fn (NormalisierteAnzeige $a): bool => null !== $a->beschreibung)?->beschreibung;
            if ($neu !== $beschreibung) {
                $stelle->setBeschreibung($neu, $am);
            }
        }

        $branche = $stelle->getBranche();
        if (null === $branche || !array_any($verbliebene, static fn (NormalisierteAnzeige $a): bool => $a->branche === $branche)) {
            $stelle->setBranche(array_find($verbliebene, static fn (NormalisierteAnzeige $a): bool => null !== $a->branche)?->branche);
        }

        $arbeitsmodell = $stelle->getArbeitsmodell();
        if (Arbeitsmodell::Unbekannt === $arbeitsmodell || !array_any($verbliebene, static fn (NormalisierteAnzeige $a): bool => $a->arbeitsmodell === $arbeitsmodell)) {
            $stelle->setArbeitsmodell(array_find($verbliebene, static fn (NormalisierteAnzeige $a): bool => Arbeitsmodell::Unbekannt !== $a->arbeitsmodell)->arbeitsmodell ?? Arbeitsmodell::Unbekannt);
        }

        $gehaltVon = static fn (NormalisierteAnzeige $a): array => [$a->gehaltMin, $a->gehaltMax, $a->gehaltHochgerechnet];
        $gehalt = [$stelle->getGehaltMin(), $stelle->getGehaltMax(), $stelle->istGehaltHochgerechnet()];
        if ((null === $gehalt[0] && null === $gehalt[1]) || !array_any($verbliebene, static fn (NormalisierteAnzeige $a): bool => $gehaltVon($a) === $gehalt)) {
            $erste = array_find($verbliebene, static fn (NormalisierteAnzeige $a): bool => null !== $a->gehaltMin || null !== $a->gehaltMax);
            $stelle->setGehalt($erste?->gehaltMin, $erste?->gehaltMax, $erste->gehaltHochgerechnet ?? false);
        }

        $vermittlerstelle = null;
        foreach ($verbliebene as $anzeige) {
            $vermittlerstelle = true === $anzeige->istVermittlerstelle ? true : ($vermittlerstelle ?? $anzeige->istVermittlerstelle);
        }
        $stelle->setIstVermittlerstelle($vermittlerstelle);
    }
}

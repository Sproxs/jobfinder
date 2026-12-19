<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;

/**
 * Beim Trennen (Konzept § 4.4 Punkt 3) verliert die alte Stelle die Angaben, die nur aus der abgetrennten Anzeige
 * kamen; alle anderen bleiben unverändert, die Beschreibung samt `beschreibung_seit`. Die Stelle speichert nicht, aus
 * welcher Anzeige eine Angabe kam. Deshalb gilt eine Angabe als „nur aus der abgetrennten Anzeige“, wenn die Stelle
 * genau den Wert der abgetrennten Anzeige trägt und keine verbliebene Anzeige ihn liefert. Nur dann wird sie nach den
 * Regeln aus AngabenErgaenzen aus den verbliebenen Anzeigen neu berechnet (in der Reihenfolge, in der sie zur Stelle
 * kamen). Ein Ort, den nur die abgetrennte Anzeige nennt, entfällt.
 */
final class AngabenNachTrennen
{
    /**
     * @param list<array{NormalisierteAnzeige, \DateTimeImmutable}> $verbliebene die übrigen Anzeigen anderer Quellen
     *                                                                           als „manuell“, je mit ihrem ersten Abruf
     */
    public static function neuBerechnen(Stelle $stelle, NormalisierteAnzeige $abgetrennt, array $verbliebene): void
    {
        $andere = array_map(static fn (array $paar): NormalisierteAnzeige => $paar[0], $verbliebene);

        foreach ($stelle->getOrte() as $ort) {
            $ausAbgetrennter = array_any($abgetrennt->orte, static fn (NormalisierterOrt $o): bool => $ort->istGleicherOrt($o->label, $o->plz));
            $ausAnderer = array_any($andere, static fn (NormalisierteAnzeige $a): bool => array_any($a->orte, static fn (NormalisierterOrt $o): bool => $ort->istGleicherOrt($o->label, $o->plz)));
            if ($ausAbgetrennter && !$ausAnderer) {
                $stelle->ortEntfernen($ort);
            }
        }

        $beschreibung = $stelle->getBeschreibung();
        if (null !== $beschreibung && $beschreibung === $abgetrennt->beschreibung
            && !array_any($andere, static fn (NormalisierteAnzeige $a): bool => $a->beschreibung === $beschreibung)) {
            $bisherSeit = $stelle->getBeschreibungSeit();
            $stelle->setBeschreibung(null);
            foreach ($verbliebene as [$anzeige, $abgerufenAm]) {
                if (null !== $anzeige->beschreibung) {
                    // Ohne die abgetrennte Anzeige hätte die Stelle ihre Beschreibung frühestens seit dem ersten Abruf
                    // dieser Anzeige; früher als bisher soll sie aber für niemanden gelten (siehe Stelle::fuer()).
                    $stelle->setBeschreibung($anzeige->beschreibung, null === $bisherSeit || $abgerufenAm > $bisherSeit ? $abgerufenAm : $bisherSeit);
                    break;
                }
            }
        }

        $branche = $stelle->getBranche();
        if (null !== $branche && $branche === $abgetrennt->branche
            && !array_any($andere, static fn (NormalisierteAnzeige $a): bool => $a->branche === $branche)) {
            $stelle->setBranche(array_find($andere, static fn (NormalisierteAnzeige $a): bool => null !== $a->branche)?->branche);
        }

        $arbeitsmodell = $stelle->getArbeitsmodell();
        if (Arbeitsmodell::Unbekannt !== $arbeitsmodell && $arbeitsmodell === $abgetrennt->arbeitsmodell
            && !array_any($andere, static fn (NormalisierteAnzeige $a): bool => $a->arbeitsmodell === $arbeitsmodell)) {
            $stelle->setArbeitsmodell(array_find($andere, static fn (NormalisierteAnzeige $a): bool => Arbeitsmodell::Unbekannt !== $a->arbeitsmodell)->arbeitsmodell ?? Arbeitsmodell::Unbekannt);
        }

        $gehalt = [$stelle->getGehaltMin(), $stelle->getGehaltMax(), $stelle->istGehaltHochgerechnet()];
        $gehaltVon = static fn (NormalisierteAnzeige $a): array => [$a->gehaltMin, $a->gehaltMax, $a->gehaltHochgerechnet];
        if ((null !== $gehalt[0] || null !== $gehalt[1]) && $gehalt === $gehaltVon($abgetrennt)
            && !array_any($andere, static fn (NormalisierteAnzeige $a): bool => $gehaltVon($a) === $gehalt)) {
            $erste = array_find($andere, static fn (NormalisierteAnzeige $a): bool => null !== $a->gehaltMin || null !== $a->gehaltMax);
            $stelle->setGehalt($erste?->gehaltMin, $erste?->gehaltMax, $erste->gehaltHochgerechnet ?? false);
        }

        // „Vermittlerstelle: ja“ setzt sich durch, sonst gilt der erste bekannte Wert (AngabenErgaenzen)
        $vermittlerstelle = $stelle->istVermittlerstelle();
        if (null !== $vermittlerstelle && $vermittlerstelle === $abgetrennt->istVermittlerstelle
            && !array_any($andere, static fn (NormalisierteAnzeige $a): bool => $a->istVermittlerstelle === $vermittlerstelle)) {
            $neu = null;
            foreach ($andere as $anzeige) {
                $neu = true === $anzeige->istVermittlerstelle ? true : ($neu ?? $anzeige->istVermittlerstelle);
            }
            $stelle->setIstVermittlerstelle($neu);
        }
    }
}

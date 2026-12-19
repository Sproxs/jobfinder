<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;

/**
 * Die Regel, nach der eine Anzeige anderer Quellen als „manuell“ die Angaben ihrer Stelle füllt (Konzept § 4.4): Orte
 * ergänzen, unbekannte Angaben aus der Anzeige füllen, bekannte bleiben; nur „Vermittlerstelle: ja“ setzt sich immer
 * durch. Gilt beim Zuordnen und beim Trennen für die neue Stelle; für die alte Stelle siehe AngabenNachTrennen.
 */
final class AngabenErgaenzen
{
    /**
     * @param \DateTimeImmutable $beschreibungSeit seit wann die Stelle eine Beschreibung aus dieser Anzeige hätte
     *
     * @return bool ob sich an der Stelle etwas geändert hat, das fürs Sichten zählt (Ort oder Angabe ergänzt)
     */
    public static function aus(Stelle $stelle, NormalisierteAnzeige $anzeige, \DateTimeImmutable $beschreibungSeit): bool
    {
        $geaendert = false;
        foreach ($anzeige->orte as $ort) {
            $geaendert = $stelle->ortErgaenzen($ort->label, $ort->plz, $ort->lat, $ort->lon) || $geaendert;
        }

        if (null === $stelle->getBeschreibung() && null !== $anzeige->beschreibung) {
            $stelle->setBeschreibung($anzeige->beschreibung, $beschreibungSeit);
            $geaendert = true;
        }
        if (null === $stelle->getBranche() && null !== $anzeige->branche) {
            $stelle->setBranche($anzeige->branche);
            $geaendert = true;
        }
        if (Arbeitsmodell::Unbekannt === $stelle->getArbeitsmodell() && Arbeitsmodell::Unbekannt !== $anzeige->arbeitsmodell) {
            $stelle->setArbeitsmodell($anzeige->arbeitsmodell);
            $geaendert = true;
        }
        if (null === $stelle->getGehaltMin() && null === $stelle->getGehaltMax() && (null !== $anzeige->gehaltMin || null !== $anzeige->gehaltMax)) {
            $stelle->setGehalt($anzeige->gehaltMin, $anzeige->gehaltMax, $anzeige->gehaltHochgerechnet);
            $geaendert = true;
        }
        $vermittlerstelle = true === $anzeige->istVermittlerstelle ? true : ($stelle->istVermittlerstelle() ?? $anzeige->istVermittlerstelle);
        if ($vermittlerstelle !== $stelle->istVermittlerstelle()) {
            $stelle->setIstVermittlerstelle($vermittlerstelle);
            $geaendert = true;
        }

        return $geaendert;
    }
}

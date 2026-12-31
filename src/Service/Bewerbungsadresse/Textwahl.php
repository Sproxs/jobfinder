<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use App\Service\Llm\LlmAnfrage;

/**
 * Lässt die KI den ganzen Anzeigentext lesen, den der Jobsuchende des Treffers sieht, und die Bewerbungsadresse nennen
 * (#326, Konzept § 4.12): über denselben Weg wie das Anschreiben (API-Key oder Claude-Abo), nie über die KI-Freigabe.
 * Speichert nichts; das Ergebnis steht an der Anzeige (Textlesungsablage).
 */
interface Textwahl
{
    /**
     * Ohne Text, bei einer Bewerbungsadresse nach den festen Regeln oder bei verlangtem Portal ohne Call (nach den Regeln),
     * über das Claude-Abo wartend (Offen), über den API-Key sofort.
     *
     * @param ?Adressauswahl $bisher      die bisherige, wenn sie schon aussteht (behält dann ihren Zeitpunkt)
     * @param bool           $ueberApiKey der Ersatz nach 4 Stunden bei „Claude-Abo mit API-Key als Ersatz“
     */
    public function waehlen(Sichtung $sichtung, ?Adressauswahl $bisher = null, bool $ueberApiKey = false): Adressauswahl;

    /**
     * Die Anfrage für das Konto des Treffers, wie sie über den API-Key oder als Abo-Auftrag gestellt wird; null, wenn
     * kein Lesen nötig ist.
     */
    public function anfrage(Sichtung $sichtung): ?LlmAnfrage;

    /**
     * Wertet eine Antwort nach dem Schema aus, auch ein Ergebnis aus dem Claude-Abo: Eine Adresse, die nicht im Text
     * steht, die einer Datenschutz-Adresse oder einem Link zum Teilen gehört, wird verworfen.
     *
     * @param array<string, mixed> $daten
     */
    public function auswerten(Sichtung $sichtung, array $daten): Adressauswahl;
}

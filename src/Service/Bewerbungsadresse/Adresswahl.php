<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use App\Service\Llm\LlmAnfrage;

/**
 * Wählt per LLM-Call die Bewerbungsadresse unter den Adressen der Originalanzeige (Korrektur zu #300, Konzept § 4.12,
 * Festlegungen 1 und 3): über denselben Weg wie das Anschreiben („Anschreiben schreiben über“: API-Key oder
 * Claude-Abo), nie über die KI-Freigabe. Speichert nichts; das Ergebnis steht mit dem Abruf an der Anzeige.
 */
interface Adresswahl
{
    /**
     * Wählt für das Konto des Treffers: ohne Adressen oder bei verlangtem Portal ohne Call (nach den Regeln), über das
     * Claude-Abo wartend (Offen), über den API-Key sofort.
     *
     * @param bool $ueberApiKey der Ersatz nach 4 Stunden bei „Claude-Abo mit API-Key als Ersatz“: über den eigenen Key
     *                          statt zu warten
     */
    public function waehlen(Sichtung $sichtung, Originalanzeige $originalanzeige, bool $ueberApiKey = false): Adressauswahl;

    /**
     * Die Anfrage für das Konto des Treffers, wie sie über den API-Key oder als Abo-Auftrag gestellt wird; null, wenn
     * keine Auswahl nötig ist.
     */
    public function anfrage(Sichtung $sichtung, Originalanzeige $originalanzeige): ?LlmAnfrage;

    /**
     * Wertet eine Antwort nach dem Schema der Anfrage aus, auch ein Ergebnis aus dem Claude-Abo: Eine Adresse, die nicht
     * in der Originalanzeige steht, wird verworfen.
     *
     * @param array<string, mixed> $daten
     */
    public function auswerten(Originalanzeige $originalanzeige, array $daten): Adressauswahl;
}

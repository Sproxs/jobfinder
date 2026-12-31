<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use App\Service\Llm\LlmAnfrage;

/**
 * Die KI-Schritte der Suche auf der Webseite der Firma (#327, Konzept § 4.12): die Websuche nach der Webseite (nur als
 * Abo-Auftrag im Claude-Abo, F6) und die Auswahl der Bewerbungsadresse unter den Adressen der abgerufenen Seiten (über
 * denselben Weg wie das Anschreiben, nie über die KI-Freigabe). Speichert nichts; das Ergebnis steht an der Anzeige
 * (Webseitenablage).
 */
interface Webseitenwahl
{
    /**
     * Der Suchauftrag für das Claude-Abo: nur Firmenname, Ort sowie Links und Mail-Domains aus der Anzeige, nichts vom
     * Jobsuchenden.
     */
    public function suchanfrage(Sichtung $sichtung): LlmAnfrage;

    /**
     * Die Links aus der Antwort auf den Suchauftrag: höchstens 3, nur solche, die der Jobfinder abrufen darf; null, wenn
     * die Antwort nicht zum Schema passt.
     *
     * @param array<string, mixed> $daten
     *
     * @return ?list<string>
     */
    public function sucheAuswerten(array $daten): ?array;

    /**
     * Wählt unter den Adressen der abgerufenen Seiten: ohne Adressen oder bei verlangtem Portal ohne Call (nach den
     * Regeln), über das Claude-Abo wartend (Offen), über den API-Key sofort.
     *
     * @param bool $ueberApiKey der Ersatz nach 4 Stunden bei „Claude-Abo mit API-Key als Ersatz“
     */
    public function waehlen(Sichtung $sichtung, Webseitensuche $suche, bool $ueberApiKey = false): Adressauswahl;

    /**
     * Die Anfrage zur Auswahl, wie sie über den API-Key oder als Abo-Auftrag gestellt wird; null, wenn keine nötig ist.
     */
    public function anfrage(Sichtung $sichtung, Webseitensuche $suche): ?LlmAnfrage;

    /**
     * Wertet eine Antwort zur Auswahl aus, auch ein Ergebnis aus dem Claude-Abo: Eine Adresse, die nicht auf den Seiten
     * steht, die die Regeln einem anderen Zweck zuordnen, oder eine allgemeine (info@, kontakt@ …), an die die Seite
     * Bewerbungen nicht ausdrücklich erbittet (E7), wird verworfen.
     *
     * @param array<string, mixed> $daten
     */
    public function auswerten(Webseitensuche $suche, array $daten): Adressauswahl;
}

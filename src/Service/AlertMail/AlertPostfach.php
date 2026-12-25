<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Zugriff auf das Postfach aller Alert-Adressen (Konzept § 4.3, #250). Einzige Implementierung im Betrieb ist
 * ImapAlertPostfach; Tests nutzen eine Attrappe ohne Netz.
 */
interface AlertPostfach
{
    /**
     * Die ältesten Mails im Postfach, höchstens $hoechstens, mit Größe und Kopfzeilen, ohne Inhalt. Liest nichts als
     * gelesen.
     *
     * @return list<PostfachEingang>
     *
     * @throws PostfachNichtErreichbar
     */
    public function eingaenge(int $hoechstens): array;

    /**
     * Die ganze Mail, roh (Kopfzeilen und Inhalt).
     *
     * @throws PostfachNichtErreichbar auch, wenn es die Mail nicht mehr gibt
     */
    public function inhalt(int $uid): string;

    /**
     * Löscht die Mail endgültig aus dem Postfach.
     *
     * @throws PostfachNichtErreichbar
     */
    public function loeschen(int $uid): void;

    /**
     * Beendet die Verbindung, falls eine besteht.
     */
    public function schliessen(): void;
}

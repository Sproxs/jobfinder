<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Ruft für „Stelle per URL“ (Konzept § 4.3 „Manuell“) und für die Originalanzeige der Firma (#300, § 4.12) die Seite
 * einer Anzeige ab: einmal, abgesichert gegen Anfragen ins interne Netz, mit begrenzter Größe und Zeit.
 */
interface Seitenabruf
{
    /**
     * @param ?\Closure(string): bool $zielPruefen vor jeder Anfrage aufgerufen, auch für jedes Ziel einer Weiterleitung;
     *                                             false bricht ab, ohne dieses Ziel anzufragen (zielAbgelehnt)
     *
     * @throws SeitenabrufFehlgeschlagen mit einer Meldung für den Jobsuchenden
     */
    public function abrufen(string $url, ?\Closure $zielPruefen = null): AbgerufeneSeite;
}

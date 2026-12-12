<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Ruft für „Stelle per URL“ (Konzept § 4.3 „Manuell“) die Seite einer Anzeige ab: einmal, abgesichert gegen
 * Anfragen ins interne Netz, mit begrenzter Größe und Zeit.
 */
interface Seitenabruf
{
    /**
     * @throws SeitenabrufFehlgeschlagen mit einer Meldung für den Jobsuchenden
     */
    public function abrufen(string $url): AbgerufeneSeite;
}

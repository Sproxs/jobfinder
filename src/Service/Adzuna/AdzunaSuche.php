<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Zugriff auf die Suche von Adzuna (docs/quellen.md, „Adzuna“).
 *
 * Liefert die Antwort roh zurück, auch bei HTTP-Fehlerstatus; nur Netzwerkfehler werfen.
 */
interface AdzunaSuche
{
    /**
     * Ob `ADZUNA_APP_ID` und `ADZUNA_APP_KEY` gesetzt sind.
     */
    public function istEingerichtet(): bool;

    /**
     * @throws AdzunaZugangFehlt           ohne Zugangsdaten
     * @throws TransportExceptionInterface bei Netzwerkfehlern
     */
    public function suche(AdzunaAbfrage $abfrage): AdzunaAntwort;
}

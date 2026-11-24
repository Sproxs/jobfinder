<?php

declare(strict_types=1);

namespace App\Service\Ba;

/**
 * Zugriff auf die Jobsuche-API der Bundesagentur für Arbeit (siehe docs/quellen.md).
 *
 * Liefert die Antwort roh zurück, auch bei HTTP-Fehlerstatus. Nur Netzwerkfehler werfen
 * (Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface).
 */
interface BaJobsuche
{
    /**
     * @param array<string, string|int> $parameter Suchparameter wie `was`, `wo`, `umkreis`, `size`
     * @param string                    $version   API-Version im Pfad, z. B. `v6`
     */
    public function suche(array $parameter, string $version = 'v6'): BaAntwort;

    public function details(string $referenznummer): BaAntwort;
}

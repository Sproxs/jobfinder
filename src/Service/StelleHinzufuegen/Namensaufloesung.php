<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Löst für „Stelle per URL“ den Namen eines fremden Hosts in eine IP-Adresse auf, mit Zeitlimit. PHPs eigene
 * Funktionen (gethostbynamel, dns_get_record) kennen keines: Ein langsamer Nameserver hielte den Abruf sonst über
 * die 10 s hinaus auf.
 */
interface Namensaufloesung
{
    /**
     * @param string $host     Name in ASCII (Umlaut-Domains als Punycode)
     * @param float  $sekunden so lange darf die Auflösung höchstens dauern
     *
     * @return string|null IPv4-Adresse, sonst IPv6-Adresse; null, wenn der Name nicht auffindbar ist
     *
     * @throws NamensaufloesungZeitUeberschritten wenn die Zeit nicht reicht
     */
    public function aufloesen(string $host, float $sekunden): ?string;
}

<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\StelleHinzufuegen\Namensaufloesung;
use App\Service\StelleHinzufuegen\NamensaufloesungZeitUeberschritten;

/**
 * Namensauflösung ohne Netz: feste Adressen je Host, auf Wunsch mit Wartezeit oder Zeitüberschreitung bei
 * einzelnen Hosts.
 */
final class NamensaufloesungAttrappe implements Namensaufloesung
{
    /** @var list<array{host: string, sekunden: float}> */
    public array $aufrufe = [];

    /**
     * Läuft bei jeder Auflösung, bevor sie antwortet: etwa ein Fehler oder eine Änderung an der Datenbank, als liefe
     * gleichzeitig ein anderer Vorgang.
     *
     * @var (\Closure(string): void)|null
     */
    public ?\Closure $beiAufloesung = null;

    /**
     * @param array<string> $adressen  Host => IP (reine Zahlen macht PHP zu int-Schlüsseln); alles andere ist nicht auffindbar
     * @param float         $dauer     so viele Sekunden dauert jede Auflösung
     * @param list<string>  $zuLangsam bei diesen Hosts läuft das Zeitlimit ab
     */
    public function __construct(
        private readonly array $adressen = [],
        private readonly float $dauer = 0.0,
        private readonly array $zuLangsam = [],
    ) {
    }

    public function aufloesen(string $host, float $sekunden): ?string
    {
        $this->aufrufe[] = ['host' => $host, 'sekunden' => $sekunden];
        if (null !== $this->beiAufloesung) {
            ($this->beiAufloesung)($host);
        }
        if (\in_array($host, $this->zuLangsam, true)) {
            throw new NamensaufloesungZeitUeberschritten($host);
        }
        if ($this->dauer > 0.0) {
            usleep((int) ($this->dauer * 1_000_000));
        }

        return $this->adressen[$host] ?? null;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

/**
 * Zahlen einer Abfrage des Messbefehls. `vorhanden` + `neu` = `gelesen`.
 */
final readonly class AdzunaMesszeile
{
    public function __construct(
        public string $bezeichnung,
        /** Trefferzahl laut Adzuna (`count`); null, wenn die Abfrage gescheitert ist */
        public ?int $trefferzahl,
        public int $gelesen,
        /** Anzeigen mit dem Fingerprint einer Stelle, der die Zuordnung sie zuordnen würde (Konzept § 4.4 Punkt 2) */
        public int $vorhanden,
        public int $neu,
        public int $gehaltGeschaetzt,
        public ?string $fehler = null,
        /** verbrauchte Calls; je Abfrage genau einer, weil nur Seite 1 abgefragt wird, auch wenn sie scheitert */
        public int $calls = 1,
    ) {
    }

    public static function gescheitert(string $bezeichnung, string $fehler): self
    {
        return new self($bezeichnung, null, 0, 0, 0, 0, $fehler);
    }
}

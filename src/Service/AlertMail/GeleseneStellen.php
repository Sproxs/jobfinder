<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Was ein Parser aus einer Mail gelesen hat (Konzept § 4.3, #292): die Stellen und wie viele Stellen er erkannt, aber
 * nicht lesen konnte. Eine doppelt genannte Stelle und Links, die zu keiner Stelle gehören (Suchlinks, Fußzeile), zählen
 * nicht als nicht gelesen.
 */
final readonly class GeleseneStellen
{
    /**
     * @param list<AngabenAusMail> $stellen      die Stellen in der Reihenfolge der Mail, jede höchstens einmal
     * @param int                  $nichtGelesen Stellen, deren Block der Parser erkannt, aber nicht lesen konnte
     */
    public function __construct(
        public array $stellen,
        public int $nichtGelesen,
    ) {
    }

    /**
     * Alle Stellen der Mail, gelesene und nicht gelesene.
     */
    public function gesamt(): int
    {
        return \count($this->stellen) + $this->nichtGelesen;
    }
}

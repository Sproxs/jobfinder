<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Zusammenfassung eines Testlaufs (Konzept § 4.2): wie viele der noch ausgeschriebenen Stellen durchkämen,
 * welche (begrenzte Liste, nächstgelegene zuerst) und woran die übrigen scheitern, gruppiert nach Kriterium.
 */
final readonly class Testlaufergebnis
{
    /**
     * @param int                     $geprueft      alle geprüften (noch ausgeschriebenen) Stellen
     * @param int                     $durchkommend  alle durchkommenden Stellen
     * @param list<TestlaufStelle>    $durchkommende höchstens Testlauf::MAX_DURCHKOMMENDE
     * @param list<TestlaufKriterium> $kriterien     nur Kriterien, an denen mindestens eine Stelle scheitert, in der Reihenfolge von Kriterium
     */
    public function __construct(
        public int $geprueft,
        public int $durchkommend,
        public array $durchkommende,
        private array $kriterien,
    ) {
    }

    public function gescheitert(): int
    {
        return $this->geprueft - $this->durchkommend;
    }

    /**
     * Durchkommende Stellen, die nicht mehr in der Liste stehen.
     */
    public function weitereDurchkommende(): int
    {
        return $this->durchkommend - \count($this->durchkommende);
    }

    /**
     * @return list<TestlaufKriterium>
     */
    public function kriterien(): array
    {
        return $this->kriterien;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Sichtung;

/**
 * Was nach „Ganze Anzeige einfügen“ (#376) aus dem Treffer geworden ist: weiter Treffer und neu bewertet, weiter
 * Treffer ohne neue Bewertung (kein Kandidatenprofil, kein gültiger Key, „Verworfen“ oder „Absage“) oder beim neuen
 * Sichten herausgefallen; dann nennt die Sichtung die Gründe.
 */
final readonly class GanzeAnzeigeErgebnis
{
    private function __construct(
        public Sichtung $sichtung,
        public bool $istTreffer,
        public bool $neuBewertet,
    ) {
    }

    public static function neuBewertet(Sichtung $sichtung): self
    {
        return new self($sichtung, true, true);
    }

    public static function ohneBewertung(Sichtung $sichtung): self
    {
        return new self($sichtung, true, false);
    }

    public static function herausgefallen(Sichtung $sichtung): self
    {
        return new self($sichtung, false, false);
    }

    /**
     * Die Gründe, aus denen der Treffer herausgefallen ist, je Suchprofil in einer Zeile („Suchprofil: Grund · Grund“);
     * leer, wenn er Treffer geblieben ist.
     *
     * @return list<string>
     */
    public function gruende(): array
    {
        if ($this->istTreffer) {
            return [];
        }
        $gruende = [];
        foreach ($this->sichtung->getFiltergruende() as $filtergrund) {
            $gruende[] = $filtergrund['suchprofil'].': '.implode(' · ', $filtergrund['gruende']);
        }

        return [] === $gruende ? ['kein aktives Suchprofil'] : $gruende;
    }
}

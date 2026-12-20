<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use App\Entity\Suchprofil;
use App\Service\Sichtung\Keywordregel;
use App\Service\Zuordnung\NormalisierteAnzeige;

/**
 * Welche Arbeitnow-Anzeigen übernommen werden (Konzept § 4.3 „Welche Anzeigen“): die, deren Titel oder Beschreibung
 * (das Markdown nach dem Normalisieren) ein Keyword eines aktiven Suchprofils trifft, nach der Keyword-Regel aus § 4.5.
 * Ausschluss-Keywords und die übrigen Kriterien wirken erst beim Sichten. Welche Suchprofile zählen (ohne Konten in
 * der Löschfrist und wartende Konten), entscheidet der Aufrufer (SuchprofilRepository::aktive()).
 */
final readonly class ArbeitnowAuswahl
{
    /**
     * @param list<string> $keywords
     */
    private function __construct(private array $keywords)
    {
    }

    /**
     * @param iterable<Suchprofil> $suchprofile inaktive werden übersprungen
     */
    public static function ausSuchprofilen(iterable $suchprofile): self
    {
        $keywords = [];
        foreach ($suchprofile as $suchprofil) {
            if (!$suchprofil->istAktiv()) {
                continue;
            }
            foreach ($suchprofil->getKeywords() as $keyword) {
                if ('' !== trim($keyword)) {
                    $keywords[$keyword] = true;
                }
            }
        }

        return new self(array_map(strval(...), array_keys($keywords)));
    }

    public function passt(NormalisierteAnzeige $anzeige): bool
    {
        return null !== (new Keywordregel())->erstesTreffendes($this->keywords, $anzeige->titel, $anzeige->beschreibung);
    }

    public function istLeer(): bool
    {
        return [] === $this->keywords;
    }
}

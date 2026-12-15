<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Art eines Dokuments (Glossar „Dokument“, Konzept § 4.11). Die Reihenfolge der Fälle ist die Reihenfolge in der
 * Bewerbungsmappe: Anschreiben, Lebenslauf, Zeugnisse, Sonstiges.
 */
enum DokumentArt: string
{
    case Anschreiben = 'anschreiben';
    case Lebenslauf = 'lebenslauf';
    case Zeugnis = 'zeugnis';
    case Sonstiges = 'sonstiges';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Anschreiben => 'Anschreiben',
            self::Lebenslauf => 'Lebenslauf',
            self::Zeugnis => 'Zeugnis',
            self::Sonstiges => 'Sonstiges',
        };
    }

    /**
     * Arten, die man auf der Seite „Unterlagen“ wählen kann (#211); das Anschreiben kommt an der Bewerbung hinzu (#217).
     *
     * @return list<self>
     */
    public static function fuerUnterlagen(): array
    {
        return [self::Lebenslauf, self::Zeugnis, self::Sonstiges];
    }

    /**
     * Position in der Mappen-Reihenfolge, ab 0.
     */
    public function rang(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}

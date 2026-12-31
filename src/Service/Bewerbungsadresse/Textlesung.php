<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Was die KI beim Lesen eines Anzeigentexts zur Bewerbungsadresse gesagt hat oder dass es aussteht (#326, Konzept
 * § 4.12), samt Prüfsumme des gelesenen Texts: Es gilt nur für genau diesen Text. Steht verschlüsselt an der Anzeige
 * (Textlesungsablage).
 */
final readonly class Textlesung
{
    public function __construct(
        /** SHA-256 des gelesenen Texts (Textlesungsablage::pruefsumme()) */
        public string $textPruefsumme,
        public Adressauswahl $auswahl,
    ) {
    }

    public function mitAuswahl(Adressauswahl $auswahl): self
    {
        return new self($this->textPruefsumme, $auswahl);
    }

    public function giltFuer(?string $text): bool
    {
        return null !== $text && Textlesungsablage::pruefsumme($text) === $this->textPruefsumme;
    }
}

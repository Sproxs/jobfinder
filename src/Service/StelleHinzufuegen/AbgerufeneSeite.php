<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Eine abgerufene Seite: der Inhalt, wie er kam, mit Typ und Zeichensatz aus dem Content-Type-Header.
 */
final readonly class AbgerufeneSeite
{
    public function __construct(
        public string $inhalt,
        /** z. B. „text/html“; leer, wenn der Server keinen Typ nennt */
        public string $inhaltstyp,
        /** z. B. „utf-8“; null, wenn der Header keinen nennt */
        public ?string $zeichensatz,
    ) {
    }

    /**
     * Der lesbare Text der Seite (Seitentext).
     */
    public function text(): string
    {
        return 'text/plain' === $this->inhaltstyp
            ? Seitentext::ausText($this->inhalt, $this->zeichensatz)
            : Seitentext::ausHtml($this->inhalt, $this->zeichensatz);
    }
}

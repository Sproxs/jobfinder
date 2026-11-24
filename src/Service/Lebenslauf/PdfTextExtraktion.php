<?php

declare(strict_types=1);

namespace App\Service\Lebenslauf;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * Liest den Text eines Lebenslaufs aus einer PDF-Datei (smalot/pdfparser, ohne OCR).
 * Die Datei wird nur gelesen, nicht gespeichert.
 */
final readonly class PdfTextExtraktion
{
    public function __construct(private Textbereinigung $bereinigung)
    {
    }

    /**
     * @throws PdfOhneText    wenn das PDF keinen Text enthält (z. B. gescannt)
     * @throws PdfNichtLesbar wenn das PDF beschädigt, verschlüsselt oder unlesbar ist
     */
    public function extrahieren(string $pfad): string
    {
        $config = new Config();
        // Bilder braucht es für den Text nicht; spart bei Fotos im Lebenslauf viel Speicher.
        $config->setRetainImageContent(false);

        try {
            $rohtext = (new Parser(config: $config))->parseFile($pfad)->getText();
        } catch (\Throwable $e) {
            throw new PdfNichtLesbar($e);
        }

        $text = $this->bereinigung->bereinigen($rohtext);
        if ('' === $text) {
            throw new PdfOhneText();
        }

        return $text;
    }
}

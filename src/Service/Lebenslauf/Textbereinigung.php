<?php

declare(strict_types=1);

namespace App\Service\Lebenslauf;

/**
 * Macht aus dem Rohtext eines PDFs gut editierbaren Text: einheitliche Zeilenenden,
 * einfacher Leerraum, höchstens eine Leerzeile am Stück, kein ungültiges UTF-8.
 */
final readonly class Textbereinigung
{
    public function bereinigen(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\f"], ["\n", "\n", "\n\n"], $text);
        $text = $this->ersetzen('/[\x00-\x08\x0B\x0E-\x1F\x7F]/u', '', $text);
        $text = $this->ersetzen('/\h+/u', ' ', $text);
        $text = $this->ersetzen('/ *\n */u', "\n", $text);
        $text = $this->ersetzen('/\n{3,}/u', "\n\n", $text);

        return trim($text);
    }

    private function ersetzen(string $muster, string $ersatz, string $text): string
    {
        return preg_replace($muster, $ersatz, $text) ?? $text;
    }
}

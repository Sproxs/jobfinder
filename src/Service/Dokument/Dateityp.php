<?php

declare(strict_types=1);

namespace App\Service\Dokument;

/**
 * Erkennt die erlaubten Dateitypen der Dokumentenablage am Inhalt, nicht an der Endung (Konzept § 4.11): PDF, JPG
 * und PNG, jeweils an der Kennung am Dateianfang.
 */
final class Dateityp
{
    private const array KENNUNGEN = [
        'application/pdf' => '%PDF-',
        'image/jpeg' => "\xFF\xD8\xFF",
        'image/png' => "\x89PNG\r\n\x1A\n",
    ];

    /**
     * @return string|null MIME-Typ, null bei jedem anderen Inhalt
     */
    public static function erkennen(string $inhalt): ?string
    {
        foreach (self::KENNUNGEN as $mimeTyp => $kennung) {
            if (str_starts_with($inhalt, $kennung)) {
                return $mimeTyp;
            }
        }

        return null;
    }

    public static function endung(string $mimeTyp): string
    {
        return match ($mimeTyp) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => throw new \InvalidArgumentException('Kein Dateityp der Dokumentenablage: '.$mimeTyp),
        };
    }
}

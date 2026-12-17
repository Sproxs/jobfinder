<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Antwort mit einer Datei als Anhang (keine Vorschau im Browser), für Dokumente (#211) und Bewerbungsmappen (#217).
 */
final class DateiAntwort
{
    public static function anhang(string $inhalt, string $mimeTyp, string $dateiname): Response
    {
        return new Response($inhalt, Response::HTTP_OK, [
            'Content-Type' => $mimeTyp,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $dateiname, self::ascii($dateiname)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Ersatzname für alte Browser: nur druckbares ASCII, ohne Anführungszeichen, Prozent und Schrägstriche.
     */
    private static function ascii(string $dateiname): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]|["%\/\\\\]/', '_', $dateiname);

        return '' === trim($ascii, '_ ') ? 'dokument' : $ascii;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Erkennt, ob eine abgerufene Originalanzeige ein Formular zum Bewerben enthält (#300, Konzept § 4.12): Dann merkt sich
 * der Jobfinder ihren Link als Bewerbungslink. Ein Formular zum Bewerben hat ein Feld zum Hochladen von Dateien, oder
 * Felder für Mail und Namen und kein Passwort (sonst ist es eine Anmeldung). Suche und Newsletter zählen nicht.
 */
final class Bewerbungsformular
{
    private const string NAME = '/(^|[^a-z])(vor|nach|first|last|full)?_?-?name($|[^a-z])|vorname|nachname|firstname|lastname/i';

    private const string MAIL = '/mail/i';

    public static function inHtml(string $html, ?string $zeichensatz = null): bool
    {
        $dokument = self::dokument($html, $zeichensatz);

        foreach ($dokument->querySelectorAll('form') as $formular) {
            if (null !== $formular->querySelector('input[type="file" i]')) {
                return true;
            }
            if (null !== $formular->querySelector('input[type="password" i]')) {
                continue;
            }
            $mail = false;
            $name = false;
            foreach ($formular->querySelectorAll('input') as $feld) {
                $typ = strtolower((string) $feld->getAttribute('type'));
                $kennung = $feld->getAttribute('name').' '.$feld->getAttribute('id');
                if ('email' === $typ || 1 === preg_match(self::MAIL, $kennung)) {
                    $mail = true;
                } elseif (\in_array($typ, ['', 'text'], true) && 1 === preg_match(self::NAME, $kennung)) {
                    $name = true;
                }
            }
            if ($mail && $name) {
                return true;
            }
        }

        return false;
    }

    private static function dokument(string $html, ?string $zeichensatz): \Dom\HTMLDocument
    {
        if (null !== $zeichensatz) {
            try {
                return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR, $zeichensatz);
            } catch (\ValueError) {
                // Unbekannter Zeichensatz im Header: Die Seite selbst entscheidet.
            }
        }

        return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
    }
}

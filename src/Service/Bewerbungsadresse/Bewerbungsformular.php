<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Erkennt, ob eine abgerufene Originalanzeige ein Formular zum Bewerben enthält (#300, Konzept § 4.12): Dann merkt sich
 * der Jobfinder ihren Link als Bewerbungslink. Ein Formular zum Bewerben hat ein Feld zum Hochladen von Dateien, oder
 * Felder für Mail und Namen, kein Passwort (sonst ist es eine Anmeldung) und einen Hinweis aufs Bewerben (im Text des
 * Formulars, in seinem Ziel, seinen Namen oder denen seiner Felder) und keinen auf einen Newsletter. Suche, Newsletter
 * und Kontaktformulare zählen also nicht.
 */
final class Bewerbungsformular
{
    private const string NAME = '/(^|[^a-z])(vor|nach|first|last|full)?_?-?name($|[^a-z])|vorname|nachname|firstname|lastname/i';

    private const string MAIL = '/mail/i';

    /** Hinweis aufs Bewerben; „Job“ allein nicht, das steht auch bei Job-Newslettern */
    private const string BEWERBEN = '/bewerb|apply|applica|candida|kandidat|lebenslauf|resume|(^|[^a-z])cv($|[^a-z])/i';

    private const string NEWSLETTER = '/newsletter|abonnier|subscri|job-?alert|jobabo/i';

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
                $hinweise = self::hinweise($formular);
                if (1 === preg_match(self::BEWERBEN, $hinweise) && 1 !== preg_match(self::NEWSLETTER, $hinweise)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Was ein Formular über seinen Zweck verrät: sein Text (Beschriftungen, Knöpfe, Überschriften), Ziel, Name, id und
     * Klasse, dazu Name, id, Wert und Platzhalter seiner Felder und Knöpfe.
     */
    private static function hinweise(\Dom\Element $formular): string
    {
        $teile = [(string) $formular->textContent];
        foreach (['action', 'name', 'id', 'class'] as $attribut) {
            $teile[] = (string) $formular->getAttribute($attribut);
        }
        foreach ($formular->querySelectorAll('input, button, textarea, select') as $feld) {
            foreach (['name', 'id', 'value', 'placeholder'] as $attribut) {
                $teile[] = (string) $feld->getAttribute($attribut);
            }
        }

        return implode(' ', $teile);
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

<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

use App\Entity\Jobsuchender;

/**
 * „Stelle per URL“ (Konzept § 4.3 „Manuell“): Die Seite wird einmal abgerufen (Seitenabruf), aus dem HTML wird
 * lesbarer Text (Seitentext), damit wird vorausgefüllt wie beim eingefügten Text (Vorausfuellen), und die URL wird
 * Link der Anzeige. Ohne gültigen API-Key, am Tageslimit oder wenn der Call scheitert, kommt wie beim Text das leere
 * Formular mit dem Text der Seite als Beschreibung, hier zusätzlich mit dem Link.
 *
 * Scheitert der Abruf oder steht kaum Text auf der Seite (z. B. weil sie die Anzeige erst per JavaScript lädt), gibt es
 * nichts vorzufüllen: SeitenabrufFehlgeschlagen mit einer Meldung, die Seite bietet dann das Einfügen als Text an.
 */
final readonly class UrlVorausfuellen
{
    /** Weniger Zeichen gelten als „kaum Text“; eine Anzeige hat fast immer deutlich mehr */
    public const int MIN_TEXT = 200;

    public function __construct(
        private Seitenabruf $seitenabruf,
        private Vorausfuellen $vorausfuellen,
    ) {
    }

    /**
     * @throws SeitenabrufFehlgeschlagen
     */
    public function vorausfuellen(Jobsuchender $jobsuchender, string $url): Vorausfuellung
    {
        $text = $this->seitenabruf->abrufen($url)->text();

        if (mb_strlen($text) < self::MIN_TEXT) {
            throw SeitenabrufFehlgeschlagen::kaumText();
        }
        // Wie beim eingefügten Text höchstens 50.000 Zeichen; der Anfang einer Seite enthält die Anzeige.
        $text = rtrim(mb_substr($text, 0, Vorausfuellen::MAX_TEXT));

        return $this->vorausfuellen->vorausfuellen($jobsuchender, $text)->mitUrl($url);
    }
}

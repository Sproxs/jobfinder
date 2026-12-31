<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Eine Seite der Firma, die der Jobfinder bei der Suche nach der Bewerbungsadresse abgerufen hat oder abrufen wollte
 * (#327): wie der Abruf ausging und ob sie den Firmennamen nennt (F4).
 */
final readonly class Webseite
{
    public function __construct(
        public string $url,
        public Abrufergebnis $ergebnis,
        public bool $firmaGenannt = false,
    ) {
    }
}

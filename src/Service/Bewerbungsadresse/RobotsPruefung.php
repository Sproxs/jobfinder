<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;

/**
 * Prüft vor dem Abruf einer Originalanzeige die robots.txt ihres Hosts (#300, Konzept § 4.12; RFC 9309). Die robots.txt
 * holt derselbe abgesicherte Abruf wie „Stelle per URL“, einmal je Host und Prozess.
 *
 * - Lesbar: Es gelten ihre Regeln für den Jobfinder (Produktname aus dem User-Agent), sonst für „*“.
 * - HTTP 4xx (meist 404, keine robots.txt): alles erlaubt.
 * - HTTP 5xx, nicht erreichbar, Zeitüberschreitung, zu groß oder keine Textdatei: nichts erlaubt.
 */
final class RobotsPruefung
{
    /** Produktname im User-Agent des Abrufs (HttpSeitenabruf) */
    public const string PRODUKT = 'Jobfinder';

    /** @var array<string, ?string> Adresse der robots.txt => Inhalt; null = nichts erlaubt; '' = alles erlaubt */
    private array $cache = [];

    public function __construct(
        private readonly Seitenabruf $seitenabruf,
        private readonly Hostdrossel $drossel,
    ) {
    }

    public function erlaubt(string $url): bool
    {
        $adresse = RobotsTxt::adresse($url);
        if (null === $adresse) {
            return false;
        }
        if (!\array_key_exists($adresse, $this->cache)) {
            $this->cache[$adresse] = $this->holen($adresse);
        }
        $inhalt = $this->cache[$adresse];

        return null !== $inhalt && RobotsTxt::erlaubt($inhalt, self::PRODUKT, RobotsTxt::pfad($url));
    }

    private function holen(string $adresse): ?string
    {
        $this->drossel->warten();
        try {
            $seite = $this->seitenabruf->abrufen($adresse);
        } catch (SeitenabrufFehlgeschlagen $e) {
            return null !== $e->status && $e->status >= 400 && $e->status < 500 ? '' : null;
        }

        return $seite->inhalt;
    }
}

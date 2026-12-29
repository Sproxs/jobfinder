<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stellenansicht;
use App\Service\Ba\BaNormalisierung;

/**
 * Der Link, unter dem der Jobfinder die Originalanzeige der Firma abruft (#300, Konzept § 4.12): nur der Link der
 * Anzeige selbst (die externe URL der BA, der Link einer manuellen Anzeige) oder ein Link im eigenen Text genau dieser
 * Anzeige, und nur aus aktiven Anzeigen, die der Jobsuchende sehen darf (Stellenansicht). Das Ergebnis steht an der
 * Anzeige, aus der der Link stammt: So sieht es nur, wer diese Anzeige sehen darf. Abgerufen werden nur Anzeigen der BA und manuelle
 * Anzeigen; LinkedIn, StepStone, Indeed und Arbeitnow nie, auch nicht als Link im Text, ebenso wenig die Jobbörse der
 * BA (sie ist nicht die Seite der Firma).
 */
final readonly class Originalanzeigenlink
{
    /** Quellen, deren Anzeigen eine Originalanzeige haben können */
    private const array QUELLEN = [BaNormalisierung::QUELLE, Anzeige::QUELLE_MANUELL];

    /** Domains, die nie abgerufen werden, samt ihren Subdomains */
    private const array GESPERRT = ['lnkd.in', 'arbeitsagentur.de'];

    /**
     * Marken, die nie abgerufen werden, unter jeder Länderdomain samt Subdomains: die Marke als Label der registrierbaren
     * Domain, gefolgt von einer Länder- oder Top-Level-Domain mit höchstens zwei kurzen Labels (indeed.com, indeed.co.uk,
     * indeed.com.au, stepstone.be). Die Marke als Subdomain einer fremden Domain (indeed.firma.example) ist nicht gemeint.
     */
    private const string GESPERRTE_MARKE = '/(^|\.)(linkedin|stepstone|indeed|arbeitnow)(\.[a-z]{2,3}){1,2}$/';

    /** Links auf Dateien statt Seiten */
    private const string DATEI = '/\.(pdf|docx?|jpe?g|png|gif|svg|zip)$/i';

    /** Bezug auf Bewerbung oder Stelle in Link oder Zeile: Solche Links gehen im Text vor */
    private const string BEZUG = '/bewerb|apply|application|karriere|career|jobs?\b|stelle|vacanc/i';

    private const string LINK = '#https?://[^\s<>()\[\]"\'`]+#i';

    private function __construct(
        /** Die Anzeige, an der das Ergebnis gespeichert wird (höchstens ein Abruf je Anzeige) */
        public Anzeige $anzeige,
        public string $url,
    ) {
    }

    /**
     * Der Link für den Treffer: erst der Link einer Anzeige, sonst ein Link im eigenen Text einer Anzeige (gespeichert an
     * genau dieser Anzeige); null, wenn es keinen gibt.
     */
    public static function fuer(Stellenansicht $ansicht): ?self
    {
        $anzeigen = array_values(array_filter(
            $ansicht->getAnzeigen(),
            static fn (Anzeige $anzeige): bool => $anzeige->istAktiv() && \in_array($anzeige->getQuelle(), self::QUELLEN, true),
        ));
        if ([] === $anzeigen) {
            return null;
        }

        foreach ($anzeigen as $anzeige) {
            $url = $anzeige->getUrl();
            if (null !== $url && self::istErlaubt($url)) {
                return new self($anzeige, $url);
            }
        }

        foreach ($anzeigen as $anzeige) {
            $url = self::imText(self::eigenerText($anzeige));
            if (null !== $url) {
                return new self($anzeige, $url);
            }
        }

        return null;
    }

    /**
     * Der Text, den die Anzeige selbst geliefert hat: bei einer manuellen Anzeige ihr eigener, bei der BA die
     * Beschreibung aus ihren Details. Nicht die Beschreibung der Stelle, denn die kann aus einer anderen Anzeige stammen
     * (Arbeitnow, eine private Anzeige; Stelle::fuer()).
     */
    private static function eigenerText(Anzeige $anzeige): ?string
    {
        if ($anzeige->istPrivat()) {
            return $anzeige->getBeschreibung();
        }
        $details = $anzeige->getRohdaten()['details'] ?? null;
        $text = \is_array($details) ? ($details['stellenangebotsBeschreibung'] ?? null) : null;

        return \is_string($text) ? $text : null;
    }

    /**
     * Ob der Jobfinder diesen Link abrufen darf: http oder https, kein gesperrter Host, keine Datei.
     */
    public static function istErlaubt(string $url): bool
    {
        $schema = strtolower((string) parse_url($url, \PHP_URL_SCHEME));
        $host = parse_url($url, \PHP_URL_HOST);
        if (!\in_array($schema, ['http', 'https'], true) || !\is_string($host) || '' === $host) {
            return false;
        }
        $host = rtrim(strtolower($host), '.');
        if (1 === preg_match(self::GESPERRTE_MARKE, $host)) {
            return false;
        }
        foreach (self::GESPERRT as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return false;
            }
        }
        $pfad = parse_url($url, \PHP_URL_PATH);

        return !\is_string($pfad) || 1 !== preg_match(self::DATEI, $pfad);
    }

    /**
     * Ein erlaubter Link aus dem Text: der erste mit Bezug auf Bewerbung oder Stelle (im Link oder in seiner Zeile),
     * sonst der erste.
     */
    private static function imText(?string $text): ?string
    {
        if (null === $text) {
            return null;
        }
        $erster = null;
        foreach (preg_split('/\R/u', $text) ?: [] as $zeile) {
            preg_match_all(self::LINK, $zeile, $treffer);
            foreach ($treffer[0] as $url) {
                $url = rtrim($url, '.,;:!?*_');
                if (!self::istErlaubt($url)) {
                    continue;
                }
                if (1 === preg_match(self::BEZUG, $zeile)) {
                    return $url;
                }
                $erster ??= $url;
            }
        }

        return $erster;
    }
}

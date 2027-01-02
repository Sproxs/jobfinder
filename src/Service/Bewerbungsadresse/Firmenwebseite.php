<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Stellenansicht;
use App\Service\Zuordnung\Normalisierung;

/**
 * Regeln für die Webseite der Firma (#327, Konzept § 4.12): welche Links der Jobfinder abrufen darf, welche Hinweise
 * aus der Anzeige stammen (Links und Mail-Domains, F6), welche weiteren Seiten derselben Domain er in welcher
 * Reihenfolge abruft (seit #364 zuerst die Seite der Stelle) und ob eine Seite den Firmennamen nennt (F4).
 *
 * Nie abgerufen werden die Hosts, die auch bei der Originalanzeige gesperrt sind (LinkedIn, StepStone, Indeed,
 * Arbeitnow, die Jobbörse der BA; Originalanzeigenlink::istErlaubt()), und eine gepflegte Liste weiterer Jobportale und
 * Verzeichnisse (JOBPORTALE): Sie gelten nie als Webseite der Firma.
 */
final class Firmenwebseite
{
    /**
     * Jobportale, Firmenverzeichnisse und soziale Netze, samt Subdomains; die ersten aus der Messung vom 31.12.2026
     * (externe URLs der BA). Gepflegt wird die Liste hier.
     */
    public const array JOBPORTALE = [
        // aus der Messung vom 31.12.2026
        'ams.at', 'jobvector.de', 'finest-jobs.com', 'get-in-it.de', 'joblocal.de', 'yourfirm.de', 'stellenanzeigen.de',
        'heyjobs.co', 'heyjobs.de', 'germantechjobs.de',
        // weitere Jobportale und Suchmaschinen für Stellen
        'monster.de', 'monster.com', 'monster.at', 'monster.ch', 'jobware.de', 'xing.com', 'kununu.com', 'glassdoor.de',
        'glassdoor.com', 'meinestadt.de', 'kimeta.de', 'jooble.org', 'careerjet.de', 'jobrapido.com', 'talent.com',
        'absolventa.de', 'ingenieur.de', 'stellenwerk.de', 'jobs.de', 'experteer.de', 'hokify.de',
        'hokify.at', 'karriere.at', 'jobs.ch', 'jobscout24.ch', 'jobteaser.com', 'praktikum.info', 'azubiyo.de',
        'ausbildung.de', 'aubi-plus.de', 'jobninja.com', 'stellenonline.de', 'jobmensa.de',
        'jobsintown.de', 'jobanzeiger.de', 'persy.jobs',
        // Verzeichnisse und Register
        'gelbeseiten.de', 'dasoertliche.de', 'dastelefonbuch.de', 'northdata.de', 'northdata.com', 'firmenwissen.de',
        'wlw.de', 'unternehmensregister.de', 'handelsregister.de', 'firmania.de', 'cylex.de', 'yelp.de',
        'golocal.de', 'branchenbuch.meinestadt.de', 'wikipedia.org',
        // soziale Netze und Suchmaschinen
        'facebook.com', 'instagram.com', 'youtube.com', 'twitter.com', 'x.com', 'tiktok.com', 'google.com',
        'google.de', 'bing.com', 'duckduckgo.com',
    ];

    /** Rang einer weiteren Seite, deren Link oder Text zum Titel der Stelle passt (#364, Regel 1) */
    public const int RANG_STELLE = 0;

    /** Rang einer weiteren Seite zu Bewerbung, offenen Stellen oder Kontakt */
    public const int RANG_BEWERBUNG = 1;

    /** Rang der Karriereseite selbst (der Übersicht der Stellen), auch wenn sie „Arbeiten bei uns“ heißt */
    public const int RANG_KARRIERE = 2;

    /** Rang übriger Karriereseiten (etwa „/karriere/team“): zuletzt, nur wenn noch Plätze frei sind */
    public const int RANG_UEBRIGE_KARRIERE = 3;

    /** Bezug auf Bewerbung, offene Stellen oder Kontakt im Link oder seinem Text */
    private const string BEWERBUNG_ODER_KONTAKT = '/bewerb|bewirb|apply|application|offene[\s_-]*stellen|stellenangebot|stellenausschreibung|stellenanzeige|vacanc|open[\s_-]*positions?|jobs?(?![a-z])|stellen(?![a-z])|kontakt|contact/iu';

    /**
     * Ein Abschnitt des Pfads, der die Karriere meint: „karriere“, „career(s)“ oder „arbeiten-bei-uns“, auch mit Endung
     * wie „.html“.
     */
    private const string KARRIERE_ABSCHNITT = '/^(?:karriere|careers?|arbeiten[-_]bei[-_]uns)(?:\.[a-z0-9]+)?$/iu';

    /**
     * Die Karriereseite selbst, wenn ihr Linktext nur „Karriere“, „Career(s)“ oder „Arbeiten bei uns“ ist und sie nicht
     * unter einem Karriere-Abschnitt liegt (#364, Abnahmekriterium 1).
     */
    private const string KARRIERESEITE_TEXT = '/^\s*(?:karriere|careers?|arbeiten\s+bei\s+uns)\s*$/iu';

    /** Hinweis auf die Karriere im Host („karriere.muster.de“) oder im Linktext */
    private const string KARRIERE_HOST = '/^(?:karriere|careers?|jobs)\./iu';
    private const string KARRIERE_TEXT = '/karriere|career/iu';

    /**
     * Seiten, mit denen sich die Firma als Arbeitgeber vorstellt, ohne etwas zur Bewerbung zu sagen: Benefits, „Unser
     * Paket für Mitarbeitende“, „Was wir bieten“, Vorteile und eine Unterseite „Arbeiten bei uns“ innerhalb der Karriere.
     * Sie werden gezielt nie abgerufen (#364, Abnahmekriterium 1), die Karriereseite selbst schon.
     */
    private const string VORSTELLUNG_ALS_ARBEITGEBER = '/benefit|paket|vorteil|zusatzleistung|sozialleistung|perks|wir[\s_-]+bieten|arbeiten[\s_-]+bei[\s_-]+uns/iu';

    /**
     * Erkennbar die Seite einer Stelle: eine Angabe zum Geschlecht wie „(m/w/d)“ im Linktext oder im Ziel, oder eine
     * Nummer im Ziel unter einem Pfad für Stellen (#364, Regel 1).
     */
    private const string STELLENSEITE_TEXT = '/\(\s*(?:m|w|d|f|x|i|div|gn|all)\s*(?:[\/|,]\s*(?:m|w|d|f|x|i|div)\s*){0,3}\)|\b[mwdf]\s*\/\s*[mwdf]\s*\/\s*[mwdfx]\b|all\s+genders|\*in\b/iu';
    private const string STELLENSEITE_ZIEL = '#[-_/](?:m-?w-?d|w-?m-?d|m-?f-?d|d-?m-?w|mwd|wmd|mfd|gn)(?:[-_/.?\#]|$)|/(?:jobs?|stellen\w*|karriere|careers?|positions?|vacanc\w*|job-?offers?)/(?:[^/?\#]+/)*[^/?\#]*\d{3,}#iu';

    /** Wörter eines Titels, die nichts über die Stelle sagen */
    private const array FUELLWOERTER = [
        'und', 'oder', 'fuer', 'für', 'mit', 'ohne', 'in', 'im', 'am', 'an', 'auf', 'bei', 'als', 'von', 'zum', 'zur',
        'der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'ab', 'sofort', 'vollzeit', 'teilzeit', 'minijob',
        'befristet', 'unbefristet', 'festanstellung', 'remote', 'homeoffice', 'hybrid', 'and', 'for', 'the', 'of',
    ];

    private const string LINK = '#https?://[^\s<>()\[\]"\'`]+#i';

    /**
     * Ob der Jobfinder diesen Link als Webseite der Firma abrufen darf: wie bei der Originalanzeige (http oder https,
     * kein gesperrter Host, keine Datei) und kein Jobportal oder Verzeichnis.
     */
    public static function istErlaubt(string $url): bool
    {
        if (!Originalanzeigenlink::istErlaubt($url)) {
            return false;
        }

        return !self::istJobportal((string) parse_url($url, \PHP_URL_HOST));
    }

    public static function istJobportal(string $host): bool
    {
        return null !== self::portalDomain($host);
    }

    /**
     * Die Domain des Jobportals aus JOBPORTALE, zu dem der Link führt (#365, K7), etwa „get-in-it.de“ für
     * „https://www.get-in-it.de/jobsuche/p1“; null, wenn er zu keinem führt.
     */
    public static function jobportal(string $url): ?string
    {
        return self::portalDomain((string) parse_url($url, \PHP_URL_HOST));
    }

    private static function portalDomain(string $host): ?string
    {
        $host = rtrim(strtolower($host), '.');
        foreach (self::JOBPORTALE as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * Die Links aus dem Text, den der Jobsuchende sieht, und aus den Anzeigen selbst (etwa die externe URL der BA), die
     * der Jobfinder abrufen darf, ohne Doppelte.
     *
     * @return list<string>
     */
    public static function linksAusAnzeige(Stellenansicht $ansicht): array
    {
        $links = [];
        preg_match_all(self::LINK, (string) $ansicht->getBeschreibung(), $treffer);
        foreach ($treffer[0] as $url) {
            $links[] = rtrim($url, '.,;:!?*_');
        }
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $url = $anzeige->getUrl();
            if (null !== $url) {
                $links[] = $url;
            }
        }

        return array_values(array_unique(array_filter($links, self::istErlaubt(...))));
    }

    /**
     * Die Domains der Mailadressen im Anzeigentext, ohne Freemail-Anbieter und ohne Domains, die nie abgerufen werden.
     *
     * @return list<string>
     */
    public static function maildomainsAusAnzeige(Adressergebnis $regeln): array
    {
        $domains = [];
        foreach ($regeln->funde as $fund) {
            $domain = substr((string) strrchr($fund->adresse, '@'), 1);
            if ('' !== $domain && !$fund->freemail && self::istErlaubt('https://'.$domain.'/')) {
                $domains[] = $domain;
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * Die Hinweise aus der Anzeige als Links, wenn ohne Websuche gesucht wird (API-Key, Ersatz; F6): erst die Startseiten
     * der Mail-Domains, dann die Links; höchstens $hoechstens.
     *
     * @return list<string>
     */
    public static function hinweise(Stellenansicht $ansicht, Adressergebnis $regeln, int $hoechstens): array
    {
        $links = array_map(static fn (string $domain): string => 'https://'.$domain.'/', self::maildomainsAusAnzeige($regeln));

        return \array_slice(array_values(array_unique([...$links, ...self::linksAusAnzeige($ansicht)])), 0, $hoechstens);
    }

    /**
     * Die Links einer HTML-Seite auf weitere Seiten derselben Domain (samt Subdomains, ohne „www.“), absolut und ohne
     * Anker, nach Rang (#364, Regel 1): zuerst die Seite, deren Linktext oder Ziel zum Titel der Stelle passt, dann Seiten
     * zu Bewerbung, offenen Stellen und Kontakt, dann die Karriereseite selbst (auch als „Arbeiten bei uns“), zuletzt
     * übrige Karriereseiten; bei gleichem Rang in der Reihenfolge der Seite. Erkennbare Seiten anderer Stellen („…
     * (m/w/d)“, die nicht zum Titel passen), Seiten wie Benefits oder „Unser Paket für Mitarbeitende“ und Links ohne
     * solchen Bezug fehlen.
     *
     * @return list<string>
     */
    public static function weitereLinks(string $html, ?string $zeichensatz, string $basis, string $titel = ''): array
    {
        $kandidaten = self::weitereKandidaten($html, $zeichensatz, $basis, $titel);
        asort($kandidaten, \SORT_NUMERIC);

        return array_keys($kandidaten);
    }

    /**
     * Wie weitereLinks(), aber mit Rang (RANG_STELLE, RANG_BEWERBUNG, RANG_KARRIERE, RANG_UEBRIGE_KARRIERE) in der
     * Reihenfolge der Seite.
     *
     * @return array<string, int> URL => Rang
     */
    public static function weitereKandidaten(string $html, ?string $zeichensatz, string $basis, string $titel = ''): array
    {
        $basisHost = self::domain((string) parse_url($basis, \PHP_URL_HOST));
        if ('' === $basisHost) {
            return [];
        }
        $titelwoerter = self::titelwoerter($titel);
        $kandidaten = [];
        foreach (self::dokument($html, $zeichensatz)->querySelectorAll('a[href]') as $a) {
            $href = trim((string) $a->getAttribute('href'));
            $url = self::absolut($href, $basis);
            if (null === $url || isset($kandidaten[$url])) {
                continue;
            }
            $host = self::domain((string) parse_url($url, \PHP_URL_HOST));
            if (($host !== $basisHost && !str_ends_with($host, '.'.$basisHost)) || !self::istErlaubt($url)) {
                continue;
            }
            $rang = self::rang($url, (string) preg_replace('/\s+/u', ' ', (string) $a->textContent), $titelwoerter);
            if (null !== $rang) {
                $kandidaten[$url] = $rang;
            }
        }

        return $kandidaten;
    }

    /**
     * Rang eines Links; null, wenn er nicht abgerufen wird (Seite einer anderen Stelle, Vorstellung als Arbeitgeber wie
     * Benefits oder kein Bezug).
     *
     * @param list<string> $titelwoerter
     */
    private static function rang(string $url, string $text, array $titelwoerter): ?int
    {
        $pfad = rawurldecode((string) parse_url($url, \PHP_URL_PATH).'?'.(string) parse_url($url, \PHP_URL_QUERY));
        if ([] !== $titelwoerter && self::passtZumTitel($text.' '.$pfad, $titelwoerter)) {
            return self::RANG_STELLE;
        }
        if (1 === preg_match(self::STELLENSEITE_TEXT, $text) || 1 === preg_match(self::STELLENSEITE_ZIEL, $pfad)) {
            // Erkennbar die Seite einer anderen Stelle
            return null;
        }

        $abschnitte = array_values(array_filter(explode('/', rawurldecode((string) parse_url($url, \PHP_URL_PATH))), static fn (string $abschnitt): bool => '' !== $abschnitt));
        $letzter = array_pop($abschnitte);
        $unterKarriere = [] !== array_filter($abschnitte, static fn (string $abschnitt): bool => 1 === preg_match(self::KARRIERE_ABSCHNITT, $abschnitt));
        $karriereseite = !$unterKarriere && ((null !== $letzter && 1 === preg_match(self::KARRIERE_ABSCHNITT, $letzter)) || 1 === preg_match(self::KARRIERESEITE_TEXT, $text));
        if (!$karriereseite && 1 === preg_match(self::VORSTELLUNG_ALS_ARBEITGEBER, $text.' '.(string) $letzter)) {
            return null;
        }

        return match (true) {
            1 === preg_match(self::BEWERBUNG_ODER_KONTAKT, $pfad.' '.$text) => self::RANG_BEWERBUNG,
            $karriereseite => self::RANG_KARRIERE,
            $unterKarriere, 1 === preg_match(self::KARRIERE_HOST, (string) parse_url($url, \PHP_URL_HOST)),
            1 === preg_match(self::KARRIERE_TEXT, $text) => self::RANG_UEBRIGE_KARRIERE,
            // Seiten ohne Bezug auf Stelle, Bewerbung, Kontakt oder Karriere
            default => null,
        };
    }

    /**
     * Passt der Linktext oder das Ziel zum Titel: Jedes Wort des Titels (ohne Füllwörter und Angaben zum Geschlecht)
     * steht darin, ohne Groß- und Kleinschreibung, auch mit ae/oe/ue/ss oder ohne Umlaut.
     *
     * @param list<string> $titelwoerter
     */
    private static function passtZumTitel(string $text, array $titelwoerter): bool
    {
        $text = mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8');
        $varianten = [$text, self::umlauteAusschreiben($text), self::umlauteWeg($text)];
        foreach ($titelwoerter as $wort) {
            $gefunden = false;
            foreach ([$wort, self::umlauteAusschreiben($wort), self::umlauteWeg($wort)] as $form) {
                foreach ($varianten as $variante) {
                    $gefunden = $gefunden || str_contains($variante, $form);
                }
            }
            if (!$gefunden) {
                return false;
            }
        }

        return true;
    }

    /**
     * Die Wörter des Titels, die etwas über die Stelle sagen: ohne Angaben zum Geschlecht („(m/w/d)“, „:in“, „*in“),
     * ohne Füllwörter und ohne Wörter unter 3 Zeichen, in Kleinbuchstaben.
     *
     * @return list<string>
     */
    private static function titelwoerter(string $titel): array
    {
        $titel = (string) preg_replace(self::STELLENSEITE_TEXT, ' ', mb_strtolower(mb_scrub($titel, 'UTF-8'), 'UTF-8'));
        $titel = (string) preg_replace('/(?<=\p{L})(?:[:*_\/]-?in(?:nen)?|innen)\b/u', '', $titel);
        $woerter = preg_split('/[^\p{L}\p{N}]+/u', $titel, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($woerter, static fn (string $wort): bool => mb_strlen($wort) >= 3 && !\in_array($wort, self::FUELLWOERTER, true))));
    }

    private static function umlauteAusschreiben(string $text): string
    {
        return strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    }

    private static function umlauteWeg(string $text): string
    {
        return strtr($text, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
    }

    /**
     * Ob der Text den Firmennamen nennt, verglichen wie bei „dieselbe Firma“: beide normalisiert (Kleinschreibung,
     * Rechtsformen und Satzzeichen weg), der Name als ganze Wörter im Text. Mailadressen und Links zählen nicht, sonst
     * nennte jede Seite mit „bewerbung@muster-gmbh.de“ die Muster GmbH.
     *
     * Endet der Firmenname auf einen Ort der Stelle ($orte), genügt der Name ohne Ort, aber nur mit Rechtsform, wie er
     * dasteht („Muster GmbH München“ passt zu „Muster GmbH“, nicht zu „Muster“ oder „Muster Consulting GmbH“; #363, K4).
     * „Dieselbe Firma“ bei Zuordnung und 90-Tage-Regel ändert das nicht.
     *
     * @param list<string> $orte die Orte der Stelle, wie die Quelle sie liefert
     */
    public static function nenntFirma(string $text, string $firma, array $orte = []): bool
    {
        $text = (string) preg_replace('~\S+@\S+|(?:https?://|www\.)\S+~iu', ' ', $text);
        $normalisierung = new Normalisierung();
        $name = $normalisierung->firma($firma);
        if ('' === $name) {
            return false;
        }
        if (str_contains(' '.$normalisierung->firma($text).' ', ' '.$name.' ')) {
            return true;
        }

        $ohneOrt = self::ohneOrt($firma, $orte);
        if (null === $ohneOrt) {
            return false;
        }
        $woerter = self::woerter($ohneOrt);
        $muster = '/(?<![\p{L}\p{N}])'.implode('[^\p{L}\p{N}]+', array_map(static fn (string $wort): string => preg_quote($wort, '/'), $woerter)).'(?![\p{L}\p{N}])/u';

        return 1 === preg_match($muster, mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8'));
    }

    /**
     * Der Firmenname ohne den Ort der Stelle an seinem Ende, wenn danach noch eine Rechtsform dasteht; sonst null.
     *
     * @param list<string> $orte
     */
    private static function ohneOrt(string $firma, array $orte): ?string
    {
        $normalisierung = new Normalisierung();
        foreach ($orte as $ort) {
            // „München“, auch aus „80331 München“ oder „München, Bayern“
            $ort = trim((string) preg_replace('/^\d{4,5}\s+/u', '', trim(explode(',', $ort)[0])));
            if ('' === $ort || 1 !== preg_match('/^(.+?)[\s,\-–\/|(]+'.preg_quote($ort, '/').'\)?\s*$/iu', trim($firma), $treffer)) {
                continue;
            }
            $kurz = trim($treffer[1]);
            // Nur mit Rechtsform: Normalisiert fallen dann Wörter weg
            if ([] !== self::woerter($kurz) && $normalisierung->firma($kurz) !== implode(' ', self::woerter($kurz))) {
                return $kurz;
            }
        }

        return null;
    }

    /**
     * @return list<string> die Wörter in Kleinbuchstaben
     */
    private static function woerter(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8'), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Ob zwei Links zur selben Domain gehören, wie bei den weiteren Seiten: Hosts ohne „www.“ gleich, oder der eine ist
     * eine Subdomain des anderen.
     */
    public static function dieselbeDomain(string $a, string $b): bool
    {
        $hostA = self::domain((string) parse_url($a, \PHP_URL_HOST));
        $hostB = self::domain((string) parse_url($b, \PHP_URL_HOST));
        if ('' === $hostA || '' === $hostB) {
            return false;
        }

        return $hostA === $hostB || str_ends_with($hostA, '.'.$hostB) || str_ends_with($hostB, '.'.$hostA);
    }

    /** Der Host ohne „www.“ */
    private static function domain(string $host): string
    {
        $host = rtrim(strtolower($host), '.');

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private static function absolut(string $href, string $basis): ?string
    {
        if ('' === $href || str_starts_with($href, '#') || 1 === preg_match('/^(mailto|tel|javascript|data):/i', $href)) {
            return null;
        }
        $href = (string) preg_replace('/#.*$/', '', $href);
        if (1 === preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $schema = (string) parse_url($basis, \PHP_URL_SCHEME);
        $host = (string) parse_url($basis, \PHP_URL_HOST);
        $port = parse_url($basis, \PHP_URL_PORT);
        $ursprung = $schema.'://'.$host.(null === $port ? '' : ':'.$port);
        if (str_starts_with($href, '//')) {
            return $schema.':'.$href;
        }
        if (str_starts_with($href, '/')) {
            return $ursprung.$href;
        }
        $pfad = (string) parse_url($basis, \PHP_URL_PATH);
        $verzeichnis = str_ends_with($pfad, '/') ? $pfad : (string) preg_replace('#/[^/]*$#', '/', '' === $pfad ? '/' : $pfad);

        return $ursprung.('' === $verzeichnis ? '/' : $verzeichnis).$href;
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

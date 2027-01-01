<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Stellenansicht;
use App\Service\Zuordnung\Normalisierung;

/**
 * Regeln für die Webseite der Firma (#327, Konzept § 4.12): welche Links der Jobfinder abrufen darf, welche Hinweise
 * aus der Anzeige stammen (Links und Mail-Domains, F6), welche weiteren Seiten derselben Domain er abruft und ob eine
 * Seite den Firmennamen nennt (F4).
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
        'jobsintown.de', 'jobanzeiger.de',
        // Verzeichnisse und Register
        'gelbeseiten.de', 'dasoertliche.de', 'dastelefonbuch.de', 'northdata.de', 'northdata.com', 'firmenwissen.de',
        'wlw.de', 'unternehmensregister.de', 'handelsregister.de', 'firmania.de', 'cylex.de', 'yelp.de',
        'golocal.de', 'branchenbuch.meinestadt.de', 'wikipedia.org',
        // soziale Netze und Suchmaschinen
        'facebook.com', 'instagram.com', 'youtube.com', 'twitter.com', 'x.com', 'tiktok.com', 'google.com',
        'google.de', 'bing.com', 'duckduckgo.com',
    ];

    /** Bezug auf Karriere, Jobs oder Kontakt im Link oder seinem Text: Solche Seiten derselben Domain ruft er dazu ab */
    private const string WEITERE = '/karriere|career|jobs?(?![a-z])|stellen|bewerb|kontakt|contact/i';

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
        $host = rtrim(strtolower($host), '.');
        foreach (self::JOBPORTALE as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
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
     * Die Links einer HTML-Seite auf Seiten derselben Domain (samt Subdomains, ohne „www.“), deren Link oder Text auf Karriere, Jobs oder Kontakt
     * hinweist, absolut und ohne Anker, in der Reihenfolge der Seite.
     *
     * @return list<string>
     */
    public static function weitereLinks(string $html, ?string $zeichensatz, string $basis): array
    {
        $basisHost = self::domain((string) parse_url($basis, \PHP_URL_HOST));
        if ('' === $basisHost) {
            return [];
        }
        $links = [];
        foreach (self::dokument($html, $zeichensatz)->querySelectorAll('a[href]') as $a) {
            $href = trim((string) $a->getAttribute('href'));
            $url = self::absolut($href, $basis);
            if (null === $url || 1 !== preg_match(self::WEITERE, $href.' '.$a->textContent)) {
                continue;
            }
            $host = self::domain((string) parse_url($url, \PHP_URL_HOST));
            if (($host === $basisHost || str_ends_with($host, '.'.$basisHost)) && self::istErlaubt($url)) {
                $links[] = $url;
            }
        }

        return array_values(array_unique($links));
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

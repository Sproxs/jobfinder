<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Service\StelleHinzufuegen\HttpUrl;
use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Ruft die Webseite der Firma ab und sammelt die Adressen darauf (#327, Konzept § 4.12):
 *
 * - die Links der Suche (höchstens 3), dazu höchstens 3 weitere Seiten derselben Domain (seit #364; vorher 2): zuerst
 *   die Seite der Stelle, dann Bewerbung, offene Stellen und Kontakt, dann die Karriereseite selbst, zuletzt übrige
 *   Karriereseiten, nie erkennbare Seiten anderer Stellen und Seiten wie „Unser Paket für Mitarbeitende“
 *   (Firmenwebseite::weitereKandidaten()), also höchstens 6 Seiten je Suche;
 * - nie Jobportale, Verzeichnisse und die bei der Originalanzeige gesperrten Hosts (Firmenwebseite::istErlaubt()), auch
 *   nicht als Ziel einer Weiterleitung;
 * - mit den Schutzregeln von „Stelle per URL“ (Seitenabruf), gedrosselt (Hostdrossel) und nur, wenn die robots.txt es
 *   erlaubt (RobotsPruefung), wie bei der Originalanzeige;
 * - durchsucht nach den festen Regeln aus #299 (Bewerbungsadresssuche), und zwar die ganze Seite samt Linkzielen und
 *   Spamschutz (Adresstext, #363); nennt keine Seite den Firmennamen (auch im Fuß oder Seitentitel, ohne den Ort der
 *   Stelle nur mit Rechtsform), gilt keine Adresse von dort (F4), und zwar je Domain: Adressen zählen nur von Seiten
 *   einer Domain, deren Seiten den Namen nennen;
 * - eine gelesene Seite mit kaum Text (unter Adresstext::MIN_TEXT Zeichen) heißt „nicht lesbar“ (#363);
 * - enthält eine abgerufene Seite ein Formular zum Bewerben (Bewerbungsformular, wie bei der Originalanzeige), wird die
 *   erste solche Seite Bewerbungslink, ebenfalls nur von einer Domain, deren Seiten den Firmennamen nennen (#365, K3).
 *
 * Speichert nichts. Ins Log kommt vom Link nur der Host.
 */
final readonly class Webseitenabruf
{
    public const int HOECHSTENS_LINKS = 3;

    public const int HOECHSTENS_WEITERE = 3;

    public function __construct(
        private Seitenabruf $seitenabruf,
        private RobotsPruefung $robots,
        private Hostdrossel $drossel,
        private Bewerbungsadresssuche $suche,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Ruft die Links von $suche ab und gibt die abgerufene Suche zurück (Auswahl nach den Regeln, die KI wählt danach).
     *
     * Erst die Links der Suche in ihrer Reihenfolge, dann höchstens HOECHSTENS_WEITERE weitere Seiten derselben Domain,
     * immer die mit dem besten Rang unter allen bisher gefundenen (#364, Regel 1): die Seite der Stelle, dann Bewerbung,
     * offene Stellen und Kontakt, dann die Karriereseite selbst, zuletzt übrige Karriereseiten. So kommt nach einer
     * Übersicht noch die Seite der Stelle dran (Regel 2). Weitere Seiten, die die robots.txt verbietet, zählen nicht mit und werden nicht abgerufen.
     *
     * @param list<string> $orte  die Orte der Stelle, für den Firmennamen ohne Ort (#363, K4)
     * @param string       $titel der Titel der Stelle, für die Seite der Stelle (#364)
     */
    public function abrufen(Webseitensuche $suche, string $firma, array $orte = [], string $titel = ''): Webseitensuche
    {
        $links = \array_slice(array_values(array_filter($suche->links, Firmenwebseite::istErlaubt(...))), 0, self::HOECHSTENS_LINKS);
        $seiten = [];
        /** @var list<array{string, Adressergebnis}> $ergebnisse URL der Seite, Adressen darauf */
        $ergebnisse = [];
        /** @var array<string, int> $kandidaten weitere Seiten => Rang, in der Reihenfolge ihres Funds */
        $kandidaten = [];
        $besucht = [];
        /** @var list<string> $formulare Seiten mit einem Formular zum Bewerben, in der Reihenfolge des Abrufs (#365) */
        $formulare = [];
        $weitere = 0;
        while (true) {
            $url = array_shift($links);
            if (null === $url) {
                if ($weitere >= self::HOECHSTENS_WEITERE) {
                    break;
                }
                $url = $this->naechsteWeitere($kandidaten);
                if (null === $url) {
                    break;
                }
                ++$weitere;
            }
            $besucht[$url] = true;
            if (!$this->robots->erlaubt($url)) {
                $seiten[] = new Webseite($url, Abrufergebnis::RobotsVerboten);
                continue;
            }
            try {
                $seite = $this->seitenabruf->abrufen($url, $this->zielPruefen(...));
            } catch (SeitenabrufFehlgeschlagen $e) {
                $this->logger->info('Webseite der Firma auf {host} nicht abgerufen: {fehler}', ['host' => HttpUrl::host($url), 'fehler' => $e->getMessage()]);
                $seiten[] = new Webseite($url, Abrufergebnis::Fehlgeschlagen, voruebergehend: $e->voruebergehend);
                continue;
            }
            $text = Adresstext::aus($seite);
            $seiten[] = new Webseite($url, Abrufergebnis::Gelesen, Firmenwebseite::nenntFirma($text->mitTitel(), $firma, $orte), !$text->istLesbar());
            $ergebnisse[] = [$url, $this->suche->imAdresstext($text)];
            if ('text/plain' === $seite->inhaltstyp) {
                continue;
            }
            if (Bewerbungsformular::inHtml($seite->inhalt, $seite->zeichensatz)) {
                $formulare[] = $url;
            }
            foreach (Firmenwebseite::weitereKandidaten($seite->inhalt, $seite->zeichensatz, $url, $titel) as $weiterer => $rang) {
                if (!isset($besucht[$weiterer]) && !\in_array($weiterer, $links, true) && (!isset($kandidaten[$weiterer]) || $rang < $kandidaten[$weiterer])) {
                    $kandidaten[$weiterer] = $rang;
                }
            }
        }

        // F4 je Domain: Adressen zählen nur von Seiten einer Domain, deren Seiten den Firmennamen nennen (so zählen
        // Kontakt und Impressum derselben Domain mit, eine fremde Domain nie)
        $mitFirma = array_map(static fn (Webseite $seite): string => $seite->url, array_filter($seiten, static fn (Webseite $seite): bool => $seite->firmaGenannt));
        /** @var array<string, array{Adressfund, string}> $funde */
        $funde = [];
        $portal = false;
        foreach ($ergebnisse as [$url, $ergebnis]) {
            if (!$this->domainNenntFirma($url, $mitFirma)) {
                continue;
            }
            $portal = $portal || $ergebnis->portalVerlangt;
            foreach ($ergebnis->funde as $fund) {
                $bisher = $funde[$fund->adresse] ?? null;
                if (null === $bisher || $fund->einordnung->rang() > $bisher[0]->einordnung->rang()) {
                    $funde[$fund->adresse] = [$fund->mitFundort(Fundort::Webseite), $url];
                }
            }
        }

        // Das Formular wie die Adressen nur von einer Domain, deren Seiten den Firmennamen nennen (#365, Regel 3)
        $formulare = array_values(array_filter($formulare, fn (string $url): bool => $this->domainNenntFirma($url, $mitFirma)));

        return $suche->abgerufen(
            $this->uhr->now(),
            $seiten,
            new Adressergebnis(array_values(array_map(static fn (array $fund): Adressfund => $fund[0], $funde)), $portal),
            array_map(static fn (array $fund): string => $fund[1], $funde),
            $formulare[0] ?? null,
        );
    }

    /**
     * Die weitere Seite mit dem besten Rang (bei gleichem die zuerst gefundene), die die robots.txt erlaubt; nimmt sie
     * und verbotene aus $kandidaten.
     *
     * @param array<string, int> $kandidaten
     */
    private function naechsteWeitere(array &$kandidaten): ?string
    {
        while ([] !== $kandidaten) {
            $bester = array_keys($kandidaten, min($kandidaten), true)[0];
            unset($kandidaten[$bester]);
            if ($this->robots->erlaubt($bester)) {
                return $bester;
            }
        }

        return null;
    }

    /**
     * @param array<string> $mitFirma URLs der Seiten, die den Firmennamen nennen
     */
    private function domainNenntFirma(string $url, array $mitFirma): bool
    {
        foreach ($mitFirma as $andere) {
            if (Firmenwebseite::dieselbeDomain($url, $andere)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Vor jeder Anfrage, auch vor jedem Ziel einer Weiterleitung: Host erlaubt, robots.txt erlaubt, dann die Drossel.
     */
    private function zielPruefen(string $ziel): bool
    {
        if (!Firmenwebseite::istErlaubt($ziel) || !$this->robots->erlaubt($ziel)) {
            return false;
        }
        $this->drossel->warten(HttpUrl::host($ziel));

        return true;
    }
}

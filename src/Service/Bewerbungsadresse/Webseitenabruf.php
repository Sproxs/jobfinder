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
 * - die Links der Suche (höchstens 3), dazu höchstens 2 weitere Seiten derselben Domain, deren Link auf Karriere, Jobs
 *   oder Kontakt hinweist (Firmenwebseite::weitereLinks());
 * - nie Jobportale, Verzeichnisse und die bei der Originalanzeige gesperrten Hosts (Firmenwebseite::istErlaubt()), auch
 *   nicht als Ziel einer Weiterleitung;
 * - mit den Schutzregeln von „Stelle per URL“ (Seitenabruf), gedrosselt (Hostdrossel) und nur, wenn die robots.txt es
 *   erlaubt (RobotsPruefung), wie bei der Originalanzeige;
 * - durchsucht nach den festen Regeln aus #299 (Bewerbungsadresssuche), und zwar die ganze Seite samt Linkzielen und
 *   Spamschutz (Adresstext, #363); nennt keine Seite den Firmennamen (auch im Fuß oder Seitentitel, ohne den Ort der
 *   Stelle nur mit Rechtsform), gilt keine Adresse von dort (F4), und zwar je Domain: Adressen zählen nur von Seiten
 *   einer Domain, deren Seiten den Namen nennen;
 * - eine gelesene Seite mit kaum Text (unter Adresstext::MIN_TEXT Zeichen) heißt „nicht lesbar“ (#363).
 *
 * Speichert nichts. Ins Log kommt vom Link nur der Host.
 */
final readonly class Webseitenabruf
{
    public const int HOECHSTENS_LINKS = 3;

    public const int HOECHSTENS_WEITERE = 2;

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
     * @param list<string> $orte die Orte der Stelle, für den Firmennamen ohne Ort (#363, K4)
     */
    public function abrufen(Webseitensuche $suche, string $firma, array $orte = []): Webseitensuche
    {
        $links = \array_slice(array_values(array_filter($suche->links, Firmenwebseite::istErlaubt(...))), 0, self::HOECHSTENS_LINKS);
        $weitere = [];
        $seiten = [];
        /** @var list<array{string, Adressergebnis}> $ergebnisse URL der Seite, Adressen darauf */
        $ergebnisse = [];
        $reihe = $links;
        for ($i = 0; $i < \count($reihe); ++$i) {
            $url = $reihe[$i];
            if (!$this->robots->erlaubt($url)) {
                $seiten[] = new Webseite($url, Abrufergebnis::RobotsVerboten);
                continue;
            }
            try {
                $seite = $this->seitenabruf->abrufen($url, $this->zielPruefen(...));
            } catch (SeitenabrufFehlgeschlagen $e) {
                $this->logger->info('Webseite der Firma auf {host} nicht abgerufen: {fehler}', ['host' => HttpUrl::host($url), 'fehler' => $e->getMessage()]);
                $seiten[] = new Webseite($url, Abrufergebnis::Fehlgeschlagen);
                continue;
            }
            $text = Adresstext::aus($seite);
            $seiten[] = new Webseite($url, Abrufergebnis::Gelesen, Firmenwebseite::nenntFirma($text->mitTitel(), $firma, $orte), !$text->istLesbar());
            $ergebnisse[] = [$url, $this->suche->imText($text->text)];
            if ('text/plain' === $seite->inhaltstyp || \count($weitere) >= self::HOECHSTENS_WEITERE) {
                continue;
            }
            foreach (Firmenwebseite::weitereLinks($seite->inhalt, $seite->zeichensatz, $url) as $weiterer) {
                if (\count($weitere) < self::HOECHSTENS_WEITERE && !\in_array($weiterer, $reihe, true)) {
                    $weitere[] = $weiterer;
                    $reihe[] = $weiterer;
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
                    $funde[$fund->adresse] = [new Adressfund($fund->adresse, $fund->einordnung, $fund->fundstelle, $fund->freemail, Fundort::Webseite), $url];
                }
            }
        }

        return $suche->abgerufen(
            $this->uhr->now(),
            $seiten,
            new Adressergebnis(array_values(array_map(static fn (array $fund): Adressfund => $fund[0], $funde)), $portal),
            array_map(static fn (array $fund): string => $fund[1], $funde),
        );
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

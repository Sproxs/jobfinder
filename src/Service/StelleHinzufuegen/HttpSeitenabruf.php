<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Abgesicherter Abruf einer fremden Seite (Konzept § 4.3 „Manuell“, F7 in #86). Weil der Server dabei eine beliebige
 * Adresse abruft, die der Jobsuchende angibt:
 *
 * - nur http und https, auch bei jeder Weiterleitung;
 * - nie an private, lokale oder Link-local-Adressen: Der Client ist immer Symfonys NoPrivateNetworkHttpClient. Er löst
 *   den Namen selbst auf, prüft die IP, verbindet sich genau mit dieser IP (kein zweites DNS, kein DNS-Rebinding) und
 *   bricht ab, wenn die Verbindung doch an einer privaten IP landet. Weiterleitungen folgt dieser Abruf selbst, jede
 *   ist eine neue, ebenso geprüfte Anfrage;
 * - höchstens 2 MB (laut Header und beim Lesen gezählt) und 10 s für alles zusammen, Namensauflösung und
 *   Weiterleitungen eingeschlossen, ohne die Zeit, die eine Prüfung des Ziels durch den Aufrufer dauert. Den Namen
 *   löst deshalb dieser Abruf vor jeder Anfrage selbst mit Zeitlimit auf (Namensaufloesung) und gibt die Adresse dem
 *   Client mit („resolve“): Der prüft sie wie eine selbst aufgelöste und fragt das DNS nicht noch einmal, denn seine
 *   eigene Auflösung blockiert ohne Zeitlimit.
 *
 * Erlaubt sind HTML, XHTML und einfacher Text; ohne Content-Type wird der Inhalt als HTML gelesen.
 */
#[AsAlias(Seitenabruf::class)]
final readonly class HttpSeitenabruf implements Seitenabruf
{
    public const int MAX_BYTES = 2 * 1024 * 1024;
    public const float MAX_SEKUNDEN = 10.0;
    public const int MAX_WEITERLEITUNGEN = 5;

    private const array INHALTSTYPEN = ['', 'text/html', 'application/xhtml+xml', 'text/plain'];

    /**
     * Der User-Agent geht an beliebige fremde Server: nur der Name der Anwendung, ohne Konto, Repo oder Kontaktadresse
     * des Betreibers.
     */
    private const array HEADER = [
        'User-Agent' => 'Mozilla/5.0 (compatible; Jobfinder/0.1)',
        'Accept' => 'text/html,application/xhtml+xml,text/plain;q=0.9,*/*;q=0.5',
        'Accept-Language' => 'de-DE,de;q=0.9,en;q=0.5',
    ];

    public function __construct(
        private NoPrivateNetworkHttpClient $client,
        private Namensaufloesung $namensaufloesung,
        private LoggerInterface $logger,
    ) {
    }

    public function abrufen(string $url, ?\Closure $zielPruefen = null): AbgerufeneSeite
    {
        if (!HttpUrl::istGueltig($url)) {
            throw SeitenabrufFehlgeschlagen::ungueltigeUrl();
        }

        $start = hrtime(true);
        try {
            return $this->abrufenAb($url, $start, $zielPruefen);
        } catch (NamensaufloesungZeitUeberschritten) {
            $fehler = SeitenabrufFehlgeschlagen::zeitUeberschritten(self::MAX_SEKUNDEN);
        } catch (TransportExceptionInterface $e) {
            $fehler = match (true) {
                str_contains($e->getMessage(), ' is blocked for ') => SeitenabrufFehlgeschlagen::nichtErlaubt(),
                1 === preg_match('/timeout|timed out|max duration/i', $e->getMessage()) => SeitenabrufFehlgeschlagen::zeitUeberschritten(self::MAX_SEKUNDEN),
                default => SeitenabrufFehlgeschlagen::nichtErreichbar(),
            };
        } catch (SeitenabrufFehlgeschlagen $e) {
            $fehler = $e;
        }

        // Nur der Host, und nicht die Meldung des Clients (die nennt die ganze URL): Pfad, Query-String und Fragment
        // des Links können personenbezogene Angaben oder Tokens enthalten.
        $this->logger->info('Abruf von {host} gescheitert: {fehler}', ['host' => HttpUrl::host($url), 'fehler' => $fehler->getMessage()]);

        throw $fehler;
    }

    /**
     * @param ?\Closure(string): bool $zielPruefen
     *
     * @throws TransportExceptionInterface
     * @throws SeitenabrufFehlgeschlagen
     * @throws NamensaufloesungZeitUeberschritten
     */
    private function abrufenAb(string $url, int $start, ?\Closure $zielPruefen): AbgerufeneSeite
    {
        for ($weiterleitungen = 0;; ++$weiterleitungen) {
            if (null !== $zielPruefen) {
                $vorher = hrtime(true);
                $erlaubt = $zielPruefen($url);
                // Die Prüfung des Aufrufers (beim Abruf der Originalanzeige robots.txt und Drossel) zählt nicht zu den
                // 10 s: Sie gelten nur für Namensauflösung und Anfragen.
                $start += hrtime(true) - $vorher;
                if (!$erlaubt) {
                    throw SeitenabrufFehlgeschlagen::zielAbgelehnt();
                }
            }
            // Erst auflösen, dann die Restzeit für die Anfrage berechnen
            $adressen = $this->adressen($url, $start);
            $antwort = $this->client->request('GET', $url, [
                'headers' => self::HEADER,
                'max_redirects' => 0,
                'resolve' => $adressen,
                'timeout' => self::restzeit($start),
                'max_duration' => self::restzeit($start),
                'buffer' => false,
            ]);
            $status = $antwort->getStatusCode();

            if ($status >= 300 && $status < 400) {
                $ziel = $antwort->getInfo('redirect_url');
                $antwort->cancel();
                if (!\is_string($ziel) || '' === $ziel) {
                    throw SeitenabrufFehlgeschlagen::httpStatus($status);
                }
                if ($weiterleitungen >= self::MAX_WEITERLEITUNGEN) {
                    throw SeitenabrufFehlgeschlagen::zuVieleWeiterleitungen();
                }
                if (!HttpUrl::istGueltig($ziel)) {
                    throw SeitenabrufFehlgeschlagen::nichtErlaubt();
                }
                $url = $ziel;

                continue;
            }

            if ($status >= 400 || $status < 200) {
                $antwort->cancel();

                throw SeitenabrufFehlgeschlagen::httpStatus($status);
            }

            return $this->lesen($antwort, $start);
        }
    }

    /**
     * Löst den Host der URL in der Restzeit auf. Der Name wird so geschrieben, wie Symfonys Client ihn schreibt
     * (klein, Umlaut-Domains als Punycode), damit der Client die Adresse unter genau seinem Host findet.
     *
     * @return array<string> Host => IP für die Option „resolve“; leer, wenn der Host schon eine IP ist
     *
     * @throws SeitenabrufFehlgeschlagen
     * @throws NamensaufloesungZeitUeberschritten
     */
    private function adressen(string $url, int $start): array
    {
        $host = parse_url($url, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            throw SeitenabrufFehlgeschlagen::nichtErlaubt();
        }
        if (false !== filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP)) {
            return [];
        }

        $ascii = idn_to_ascii($host, \IDNA_DEFAULT | \IDNA_USE_STD3_RULES | \IDNA_CHECK_BIDI | \IDNA_CHECK_CONTEXTJ | \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46);
        $host = false !== $ascii && '' !== $ascii ? $ascii : strtolower($host);
        if (1 === preg_match('/[^\x21-\x7E]/', $host)) {
            throw SeitenabrufFehlgeschlagen::nichtErlaubt();
        }

        $ip = $this->namensaufloesung->aufloesen($host, self::restzeit($start));
        if (null === $ip) {
            throw SeitenabrufFehlgeschlagen::nichtErlaubt();
        }

        return [$host => $ip];
    }

    /**
     * @throws TransportExceptionInterface
     */
    private function lesen(ResponseInterface $antwort, int $start): AbgerufeneSeite
    {
        $header = $antwort->getHeaders(false);
        $contentType = $header['content-type'][0] ?? '';
        $inhaltstyp = strtolower(trim(explode(';', $contentType, 2)[0]));
        if (!\in_array($inhaltstyp, self::INHALTSTYPEN, true)) {
            $antwort->cancel();

            throw SeitenabrufFehlgeschlagen::keineWebseite(mb_substr($inhaltstyp, 0, 100));
        }
        if ((int) ($header['content-length'][0] ?? 0) > self::MAX_BYTES) {
            $antwort->cancel();

            throw SeitenabrufFehlgeschlagen::zuGross(self::MAX_BYTES);
        }

        $inhalt = '';
        foreach ($this->client->stream($antwort, self::restzeit($start)) as $teil) {
            $inhalt .= $teil->getContent();
            if (\strlen($inhalt) > self::MAX_BYTES) {
                $antwort->cancel();

                throw SeitenabrufFehlgeschlagen::zuGross(self::MAX_BYTES);
            }
            self::restzeit($start);
        }

        $zeichensatz = 1 === preg_match('/charset\s*=\s*["\']?([\w.:-]+)/i', $contentType, $treffer) ? strtolower($treffer[1]) : null;

        return new AbgerufeneSeite($inhalt, $inhaltstyp, $zeichensatz);
    }

    /**
     * Sekunden, die von den 10 s noch übrig sind.
     *
     * @throws SeitenabrufFehlgeschlagen wenn sie verbraucht sind
     */
    private static function restzeit(int $start): float
    {
        $rest = self::MAX_SEKUNDEN - (hrtime(true) - $start) / 1e9;
        if ($rest <= 0.0) {
            throw SeitenabrufFehlgeschlagen::zeitUeberschritten(self::MAX_SEKUNDEN);
        }

        return $rest;
    }
}

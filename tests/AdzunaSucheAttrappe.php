<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Adzuna\AdzunaAbfrage;
use App\Service\Adzuna\AdzunaAntwort;
use App\Service\Adzuna\AdzunaSuche;
use App\Service\Adzuna\AdzunaZugangFehlt;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Antwortet ohne Netz: je Keyword (`what`, ohne Groß/klein) die hinterlegte Antwort, sonst eine leere Trefferliste.
 * Merkt sich alle Abfragen.
 */
final class AdzunaSucheAttrappe implements AdzunaSuche
{
    /** @var list<AdzunaAbfrage> */
    public array $abfragen = [];

    /**
     * @param array<string, AdzunaAntwort> $antworten
     * @param list<string>                 $nichtErreichbar Keywords (klein), bei denen ein Netzwerkfehler kommt
     * @param string                       $netzwerkfehler  Meldung dieses Netzwerkfehlers
     */
    public function __construct(
        private readonly array $antworten = [],
        private readonly bool $eingerichtet = true,
        private readonly array $nichtErreichbar = [],
        private readonly string $netzwerkfehler = 'Verbindung abgelehnt',
    ) {
    }

    public static function fixture(string $datei, int $status = 200): AdzunaAntwort
    {
        $inhalt = file_get_contents(__DIR__.'/Fixtures/adzuna/'.$datei);
        if (false === $inhalt) {
            throw new \RuntimeException('Fixture fehlt: '.$datei);
        }

        return new AdzunaAntwort($status, $inhalt);
    }

    public function istEingerichtet(): bool
    {
        return $this->eingerichtet;
    }

    public function suche(AdzunaAbfrage $abfrage): AdzunaAntwort
    {
        if (!$this->eingerichtet) {
            throw new AdzunaZugangFehlt();
        }
        $this->abfragen[] = $abfrage;
        if (\in_array(mb_strtolower($abfrage->was), $this->nichtErreichbar, true)) {
            throw new TransportException($this->netzwerkfehler);
        }

        return $this->antworten[mb_strtolower($abfrage->was)] ?? new AdzunaAntwort(200, '{"count":0,"results":[]}');
    }
}

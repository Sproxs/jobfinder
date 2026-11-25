<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Ba\BaAntwort;
use App\Service\Ba\BaJobsuche;

/**
 * BA-Jobsuche ohne Netz: Die Antwort liefert eine Funktion, die den Pfad bekommt (wie HttpBaJobsuche ihn bildet).
 * Merkt sich die abgefragten Pfade.
 */
final class BaJobsucheAttrappe implements BaJobsuche
{
    /** @var list<string> */
    public array $pfade = [];

    /**
     * @param \Closure(string): array{int, string, ?string} $antworten liefert Status, Inhalt und Content-Type
     */
    public function __construct(private readonly \Closure $antworten)
    {
    }

    public function suche(array $parameter, string $version = 'v6'): BaAntwort
    {
        return $this->antwort($version.'/jobs?'.http_build_query($parameter, encoding_type: \PHP_QUERY_RFC3986));
    }

    public function details(string $referenznummer): BaAntwort
    {
        return $this->antwort('v4/jobdetails/'.base64_encode($referenznummer));
    }

    private function antwort(string $pfad): BaAntwort
    {
        $this->pfade[] = $pfad;
        [$status, $inhalt, $contentType] = ($this->antworten)($pfad);

        return new BaAntwort($pfad, $status, $contentType, $inhalt);
    }
}

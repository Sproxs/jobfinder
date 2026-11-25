<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Backup\Datenbankdump;
use App\Service\Backup\DatenbankdumpFehlgeschlagen;

/**
 * Datenbankdump ohne Datenbank: schreibt einen festen Inhalt in die Datei oder scheitert
 * (wahlweise nachdem schon ein Teil der Datei geschrieben ist). Merkt sich die Aufrufe.
 */
final class DatenbankdumpAttrappe implements Datenbankdump
{
    /** @var list<string> */
    public array $gesichert = [];

    /** @var list<string> */
    public array $wiederhergestellt = [];

    public function __construct(
        private readonly string $inhalt = 'dump',
        private readonly ?string $fehler = null,
    ) {
    }

    public function sichern(string $datei): void
    {
        $this->gesichert[] = $datei;
        file_put_contents($datei, $this->inhalt);

        if (null !== $this->fehler) {
            throw new DatenbankdumpFehlgeschlagen($this->fehler);
        }
    }

    public function wiederherstellen(string $datei): void
    {
        $this->wiederhergestellt[] = $datei;

        if (null !== $this->fehler) {
            throw new DatenbankdumpFehlgeschlagen($this->fehler);
        }
    }
}

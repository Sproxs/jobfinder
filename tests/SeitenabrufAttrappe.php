<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;

/**
 * Seitenabruf ohne Netz: liefert eine gespeicherte Seite aus tests/Fixtures/manuell/ oder scheitert mit einem
 * vorgegebenen Fehler und merkt sich die abgerufenen URLs. Für den Abruf der Originalanzeige (#300) auch je URL eine
 * eigene Antwort und Weiterleitungen, deren Ziel wie beim echten Abruf vorher geprüft wird.
 */
final class SeitenabrufAttrappe implements Seitenabruf
{
    private const string FIXTURES = __DIR__.'/Fixtures/manuell/';

    /** @var list<string> */
    public array $urls = [];

    public ?AbgerufeneSeite $seite = null;

    public ?SeitenabrufFehlgeschlagen $fehler = null;

    /** @var array<string, AbgerufeneSeite|SeitenabrufFehlgeschlagen> Antwort je URL; geht und vor */
    public array $proUrl = [];

    /** @var array<string, string> URL => Ziel der Weiterleitung */
    public array $weiterleitungen = [];

    public static function mitFixture(string $datei, string $inhaltstyp = 'text/html', ?string $zeichensatz = null): self
    {
        return self::mitInhalt((string) file_get_contents(self::FIXTURES.$datei), $inhaltstyp, $zeichensatz);
    }

    public static function mitInhalt(string $inhalt, string $inhaltstyp = 'text/html', ?string $zeichensatz = null): self
    {
        $attrappe = new self();
        $attrappe->seite = new AbgerufeneSeite($inhalt, $inhaltstyp, $zeichensatz);

        return $attrappe;
    }

    public static function mitFehler(SeitenabrufFehlgeschlagen $fehler): self
    {
        $attrappe = new self();
        $attrappe->fehler = $fehler;

        return $attrappe;
    }

    public function abrufen(string $url, ?\Closure $zielPruefen = null): AbgerufeneSeite
    {
        for ($weiterleitungen = 0; $weiterleitungen <= 5; ++$weiterleitungen) {
            if (null !== $zielPruefen && !$zielPruefen($url)) {
                throw SeitenabrufFehlgeschlagen::zielAbgelehnt();
            }
            $this->urls[] = $url;
            if (!isset($this->weiterleitungen[$url])) {
                break;
            }
            $url = $this->weiterleitungen[$url];
        }

        $antwort = $this->proUrl[$url] ?? null;
        if ($antwort instanceof SeitenabrufFehlgeschlagen) {
            throw $antwort;
        }
        if ($antwort instanceof AbgerufeneSeite) {
            return $antwort;
        }
        if (null !== $this->fehler) {
            throw $this->fehler;
        }

        return $this->seite ?? throw new \LogicException('Weder Seite noch Fehler vorgegeben.');
    }
}

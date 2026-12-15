<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Ein PNG, gelesen für die Bewerbungsmappe (#217, Konzept § 4.11): Kopf, Palette, Transparenz (tRNS) und die
 * komprimierten Bilddaten. Auf Wunsch entpackt es die Pixel, auch bei Zeilensprung (Adam7) und Tiefen unter 8 Bit,
 * sodass jedes PNG, das die Dokumentenablage annimmt, in die PDF kommt.
 *
 * Ohne Bibliothek (die PHP-Erweiterung gd steht nicht im Image), nach der PNG-Spezifikation (W3C, 3. Ausgabe).
 */
final readonly class PngBild
{
    /** Adam7: je Durchgang erste Spalte, erste Zeile, Schritt waagrecht, Schritt senkrecht */
    private const array ADAM7 = [[0, 0, 8, 8], [4, 0, 8, 8], [0, 4, 4, 8], [2, 0, 4, 4], [0, 2, 2, 4], [1, 0, 2, 2], [0, 1, 1, 2]];

    /** Höchstgröße der entpackten Bilddaten (Schutz des Arbeitsspeichers) */
    private const int MAX_ENTPACKT = 128 * 1024 * 1024;

    /**
     * @param int     $farbtyp     0 Grau, 2 RGB, 3 Palette, 4 Grau mit Alpha, 6 RGB mit Alpha
     * @param string  $palette     PLTE-Chunk, leer ohne Palette
     * @param ?string $transparenz tRNS-Chunk: bei Palette ein Alphawert je Eintrag, bei Grau bzw. RGB die
     *                             durchsichtige Farbe (je Kanal 2 Byte); null ohne
     * @param string  $idat        die komprimierten Bilddaten aller IDAT-Chunks
     */
    private function __construct(
        public int $breite,
        public int $hoehe,
        public int $tiefe,
        public int $farbtyp,
        public bool $zeilensprung,
        public string $palette,
        public ?string $transparenz,
        public string $idat,
    ) {
    }

    /**
     * @throws BildNichtLesbar
     */
    public static function lesen(string $inhalt): self
    {
        if (!str_starts_with($inhalt, "\x89PNG\r\n\x1A\n")) {
            throw new BildNichtLesbar('Das Bild ist kein lesbares PNG.');
        }

        $kopf = null;
        $palette = '';
        $transparenz = null;
        $idat = '';
        $position = 8;
        $laenge = \strlen($inhalt);
        while ($position + 8 <= $laenge) {
            $chunk = unpack('Nlaenge/a4typ', $inhalt, $position);
            if (false === $chunk) {
                break;
            }
            /** @var array{laenge: int, typ: string} $chunk */
            $daten = substr($inhalt, $position + 8, $chunk['laenge']);
            if (\strlen($daten) !== $chunk['laenge']) {
                throw new BildNichtLesbar('Das PNG ist unvollständig.');
            }
            $position += 12 + $chunk['laenge'];

            if ('IHDR' === $chunk['typ']) {
                $kopf = unpack('Nbreite/Nhoehe/Ctiefe/Cfarbtyp/Ckompression/Cfilter/Czeilensprung', $daten);
            } elseif ('PLTE' === $chunk['typ']) {
                $palette = $daten;
            } elseif ('tRNS' === $chunk['typ']) {
                $transparenz = $daten;
            } elseif ('IDAT' === $chunk['typ']) {
                $idat .= $daten;
            } elseif ('IEND' === $chunk['typ']) {
                break;
            }
        }

        if (!\is_array($kopf) || \count($kopf) < 7 || '' === $idat) {
            throw new BildNichtLesbar('Das PNG ist unvollständig.');
        }
        /** @var array{breite: int, hoehe: int, tiefe: int, farbtyp: int, kompression: int, filter: int, zeilensprung: int} $kopf */
        if ($kopf['breite'] < 1 || $kopf['hoehe'] < 1 || 0 !== $kopf['kompression'] || 0 !== $kopf['filter'] || $kopf['zeilensprung'] > 1) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }

        $erlaubteTiefen = match ($kopf['farbtyp']) {
            0 => [1, 2, 4, 8, 16],
            3 => [1, 2, 4, 8],
            2, 4, 6 => [8, 16],
            default => throw new BildNichtLesbar('Das PNG hat einen unbekannten Farbtyp.'),
        };
        if (!\in_array($kopf['tiefe'], $erlaubteTiefen, true)) {
            throw new BildNichtLesbar('Das PNG hat eine ungültige Farbtiefe.');
        }
        if (3 === $kopf['farbtyp']) {
            $eintraege = intdiv(\strlen($palette), 3);
            if ($eintraege < 1 || $eintraege > 256 || 0 !== \strlen($palette) % 3) {
                throw new BildNichtLesbar('Das PNG hat keine gültige Palette.');
            }
        }
        // tRNS: bei Palette höchstens ein Wert je Eintrag, bei Grau 2 und bei RGB 6 Byte, bei Alphakanal nicht erlaubt
        $gueltigeTransparenz = match ($kopf['farbtyp']) {
            0 => 2 === \strlen((string) $transparenz),
            2 => 6 === \strlen((string) $transparenz),
            3 => \strlen((string) $transparenz) <= intdiv(\strlen($palette), 3),
            default => false,
        };
        if (!$gueltigeTransparenz || '' === $transparenz) {
            // Ein ungültiger tRNS-Chunk wird übergangen, wie es auch Bildbetrachter tun
            $transparenz = null;
        }

        return new self($kopf['breite'], $kopf['hoehe'], $kopf['tiefe'], $kopf['farbtyp'], 1 === $kopf['zeilensprung'], $palette, $transparenz, $idat);
    }

    /**
     * Abtastwerte je Pixel: Grau 1, RGB 3, Palette 1 (Index), Grau mit Alpha 2, RGB mit Alpha 4.
     */
    public function kanaele(): int
    {
        return match ($this->farbtyp) {
            2 => 3,
            4 => 2,
            6 => 4,
            default => 1,
        };
    }

    /**
     * Bits je Abtastwert in pixel(): 16 bei 16-Bit-Bildern, sonst 8.
     */
    public function pixeltiefe(): int
    {
        return max(8, $this->tiefe);
    }

    /**
     * Die entpackten, entfilterten Pixel des ganzen Bildes, Zeile für Zeile ohne Filterbyte, bei Zeilensprung wieder
     * an ihrem Platz. Abtastwerte unter 8 Bit stehen in je einem Byte: bei einer Palette der Index, bei Grau auf
     * 0–255 gestreckt (1 Bit: 0 oder 255).
     *
     * @throws BildNichtLesbar
     */
    public function pixel(): string
    {
        $kanaele = $this->kanaele();
        $bitsJePixel = $kanaele * $this->tiefe;
        // Abstand für die PNG-Filter in Byte, mindestens 1
        $filterabstand = max(1, intdiv($bitsJePixel, 8));
        $pixelBytes = $kanaele * intdiv($this->pixeltiefe(), 8);

        $durchgaenge = [];
        $erwartet = 0;
        foreach ($this->zeilensprung ? self::ADAM7 : [[0, 0, 1, 1]] as [$x0, $y0, $dx, $dy]) {
            $breite = $this->breite > $x0 ? intdiv($this->breite - $x0 + $dx - 1, $dx) : 0;
            $hoehe = $this->hoehe > $y0 ? intdiv($this->hoehe - $y0 + $dy - 1, $dy) : 0;
            if (0 === $breite || 0 === $hoehe) {
                continue;
            }
            $zeilenBytes = intdiv($breite * $bitsJePixel + 7, 8);
            $durchgaenge[] = [$x0, $y0, $dx, $dy, $breite, $hoehe, $zeilenBytes];
            $erwartet += ($zeilenBytes + 1) * $hoehe;
        }
        $gesamt = $this->breite * $this->hoehe * $pixelBytes;
        if ($erwartet > self::MAX_ENTPACKT || $gesamt > self::MAX_ENTPACKT) {
            throw new BildNichtLesbar('Das PNG ist zu groß, um es in die PDF zu übernehmen. Speichere es kleiner oder als JPG.');
        }

        $daten = @gzuncompress($this->idat, $erwartet);
        if (false === $daten || \strlen($daten) !== $erwartet) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }

        $grauStrecken = 0 === $this->farbtyp && $this->tiefe < 8;
        $bild = $this->zeilensprung ? str_repeat("\0", $gesamt) : '';
        $versatz = 0;
        foreach ($durchgaenge as [$x0, $y0, $dx, $dy, $breite, $hoehe, $zeilenBytes]) {
            $vorige = str_repeat("\0", $zeilenBytes);
            for ($y = 0; $y < $hoehe; ++$y) {
                $zeile = self::entfiltern(\ord($daten[$versatz]), substr($daten, $versatz + 1, $zeilenBytes), $vorige, $filterabstand);
                $versatz += $zeilenBytes + 1;
                $vorige = $zeile;
                if ($this->tiefe < 8) {
                    $zeile = $this->aufAchtBit($zeile, $breite, $grauStrecken);
                }

                if (!$this->zeilensprung) {
                    $bild .= $zeile;
                    continue;
                }
                $zielzeile = ($y0 + $y * $dy) * $this->breite;
                for ($x = 0; $x < $breite; ++$x) {
                    $ziel = ($zielzeile + $x0 + $x * $dx) * $pixelBytes;
                    $quelle = $x * $pixelBytes;
                    for ($k = 0; $k < $pixelBytes; ++$k) {
                        $bild[$ziel + $k] = $zeile[$quelle + $k];
                    }
                }
            }
        }

        return $bild;
    }

    /**
     * Eine Zeile mit 1, 2 oder 4 Bit je Abtastwert (nur Grau und Palette, also ein Kanal) in ein Byte je Pixel.
     */
    private function aufAchtBit(string $zeile, int $breite, bool $grauStrecken): string
    {
        $maske = (1 << $this->tiefe) - 1;
        $faktor = $grauStrecken ? intdiv(255, $maske) : 1;
        $ergebnis = '';
        for ($x = 0; $x < $breite; ++$x) {
            $bit = $x * $this->tiefe;
            $wert = (\ord($zeile[$bit >> 3]) >> (8 - $this->tiefe - ($bit & 7))) & $maske;
            $ergebnis .= \chr(($wert * $faktor) & 0xFF);
        }

        return $ergebnis;
    }

    /**
     * Macht den PNG-Filter einer Zeile rückgängig (PNG-Spezifikation, Abschnitt 9).
     *
     * @throws BildNichtLesbar
     */
    private static function entfiltern(int $filter, string $zeile, string $vorige, int $bpp): string
    {
        $laenge = \strlen($zeile);
        switch ($filter) {
            case 0:
                return $zeile;
            case 1:
                for ($i = $bpp; $i < $laenge; ++$i) {
                    $zeile[$i] = \chr((\ord($zeile[$i]) + \ord($zeile[$i - $bpp])) & 0xFF);
                }

                return $zeile;
            case 2:
                for ($i = 0; $i < $laenge; ++$i) {
                    $zeile[$i] = \chr((\ord($zeile[$i]) + \ord($vorige[$i])) & 0xFF);
                }

                return $zeile;
            case 3:
                for ($i = 0; $i < $laenge; ++$i) {
                    $links = $i >= $bpp ? \ord($zeile[$i - $bpp]) : 0;
                    $zeile[$i] = \chr((\ord($zeile[$i]) + intdiv($links + \ord($vorige[$i]), 2)) & 0xFF);
                }

                return $zeile;
            case 4:
                for ($i = 0; $i < $laenge; ++$i) {
                    $a = $i >= $bpp ? \ord($zeile[$i - $bpp]) : 0;
                    $b = \ord($vorige[$i]);
                    $c = $i >= $bpp ? \ord($vorige[$i - $bpp]) : 0;
                    $p = $a + $b - $c;
                    $pa = abs($p - $a);
                    $pb = abs($p - $b);
                    $pc = abs($p - $c);
                    $vorhersage = ($pa <= $pb && $pa <= $pc) ? $a : ($pb <= $pc ? $b : $c);
                    $zeile[$i] = \chr((\ord($zeile[$i]) + $vorhersage) & 0xFF);
                }

                return $zeile;
            default:
                throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }
    }
}

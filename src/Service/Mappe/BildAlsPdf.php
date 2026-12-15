<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Macht aus einem Bild (JPG oder PNG) eine PDF mit genau einer Seite in A4 (#217, Konzept § 4.11): Hochformat für
 * hohe, Querformat für breite Bilder; das Bild füllt die Seite so weit, wie es ohne Verzerren geht, und steht in der
 * Mitte.
 *
 * Ohne Bibliothek: Ein JPG kommt unverändert in die PDF (DCTDecode), ein PNG ohne Transparenz mit seinen komprimierten
 * Daten samt PNG-Prädiktor (FlateDecode). Nur ein PNG mit Alphakanal wird entpackt, entfiltert und in Farbe und Maske
 * (SMask) geteilt. PNGs mit Zeilensprung (interlaced) werden abgelehnt; die Transparenz eines PNG mit Palette (tRNS)
 * bleibt unberücksichtigt, das Bild erscheint deckend.
 */
final class BildAlsPdf
{
    /** A4 in Punkt (1/72 Zoll): 210 × 297 mm */
    private const float A4_KURZ = 595.28;

    private const float A4_LANG = 841.89;

    /** Höchstgröße der entpackten Bilddaten eines PNG mit Alphakanal (Schutz des Arbeitsspeichers) */
    private const int MAX_ENTPACKT = 128 * 1024 * 1024;

    /**
     * @param string $mimeTyp image/jpeg oder image/png
     *
     * @throws BildNichtLesbar
     */
    public static function seite(string $inhalt, string $mimeTyp): string
    {
        $bild = match ($mimeTyp) {
            'image/jpeg' => self::jpg($inhalt),
            'image/png' => self::png($inhalt),
            default => throw new \InvalidArgumentException('Kein Bildtyp der Dokumentenablage: '.$mimeTyp),
        };

        return self::pdf($bild);
    }

    /**
     * @return array{breite: int, hoehe: int, woerterbuch: string, daten: string, maske: ?array{woerterbuch: string, daten: string}}
     */
    private static function jpg(string $inhalt): array
    {
        $info = @getimagesizefromstring($inhalt);
        if (false === $info || \IMAGETYPE_JPEG !== $info[2] || $info[0] < 1 || $info[1] < 1) {
            throw new BildNichtLesbar('Das Bild ist kein lesbares JPG.');
        }
        $kanaele = $info['channels'] ?? 3;
        [$farbraum, $decode] = match ($kanaele) {
            1 => ['/DeviceGray', ''],
            3 => ['/DeviceRGB', ''],
            // Wie üblich (Adobe): CMYK-JPGs sind invertiert gespeichert
            4 => ['/DeviceCMYK', ' /Decode [1 0 1 0 1 0 1 0]'],
            default => throw new BildNichtLesbar('Das JPG hat eine unbekannte Zahl von Farbkanälen.'),
        };

        return [
            'breite' => $info[0],
            'hoehe' => $info[1],
            'woerterbuch' => \sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8%s /Filter /DCTDecode', $info[0], $info[1], $farbraum, $decode),
            'daten' => $inhalt,
            'maske' => null,
        ];
    }

    /**
     * @return array{breite: int, hoehe: int, woerterbuch: string, daten: string, maske: ?array{woerterbuch: string, daten: string}}
     */
    private static function png(string $inhalt): array
    {
        if (!str_starts_with($inhalt, "\x89PNG\r\n\x1A\n")) {
            throw new BildNichtLesbar('Das Bild ist kein lesbares PNG.');
        }

        $kopf = null;
        $palette = '';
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
            } elseif ('IDAT' === $chunk['typ']) {
                $idat .= $daten;
            } elseif ('IEND' === $chunk['typ']) {
                break;
            }
        }

        if (!\is_array($kopf) || '' === $idat) {
            throw new BildNichtLesbar('Das PNG ist unvollständig.');
        }
        /** @var array{breite: int, hoehe: int, tiefe: int, farbtyp: int, kompression: int, filter: int, zeilensprung: int} $kopf */
        if ($kopf['breite'] < 1 || $kopf['hoehe'] < 1 || 0 !== $kopf['kompression'] || 0 !== $kopf['filter']) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }
        if (0 !== $kopf['zeilensprung']) {
            throw new BildNichtLesbar('PNGs mit Zeilensprung (interlaced) lassen sich nicht in die PDF übernehmen. Speichere das Bild ohne Zeilensprung oder als JPG.');
        }

        $tiefe = $kopf['tiefe'];
        $farbtyp = $kopf['farbtyp'];
        [$farbraum, $farbkanaele, $alpha] = match ($farbtyp) {
            0 => ['/DeviceGray', 1, false],
            2 => ['/DeviceRGB', 3, false],
            3 => [self::palette($palette), 1, false],
            4 => ['/DeviceGray', 1, true],
            6 => ['/DeviceRGB', 3, true],
            default => throw new BildNichtLesbar('Das PNG hat einen unbekannten Farbtyp.'),
        };
        $erlaubteTiefen = match ($farbtyp) {
            0 => [1, 2, 4, 8, 16],
            3 => [1, 2, 4, 8],
            default => [8, 16],
        };
        if (!\in_array($tiefe, $erlaubteTiefen, true)) {
            throw new BildNichtLesbar('Das PNG hat eine ungültige Farbtiefe.');
        }

        $bild = [
            'breite' => $kopf['breite'],
            'hoehe' => $kopf['hoehe'],
        ];
        $basis = \sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent %d /Filter /FlateDecode', $kopf['breite'], $kopf['hoehe'], $farbraum, $tiefe);

        if (!$alpha) {
            return $bild + [
                'woerterbuch' => $basis.\sprintf(' /DecodeParms << /Predictor 15 /Colors %d /BitsPerComponent %d /Columns %d >>', $farbkanaele, $tiefe, $kopf['breite']),
                'daten' => $idat,
                'maske' => null,
            ];
        }

        [$farbe, $maske] = self::alphaTrennen($idat, $kopf['breite'], $kopf['hoehe'], $farbkanaele, intdiv($tiefe, 8));

        return $bild + [
            'woerterbuch' => $basis,
            'daten' => $farbe,
            'maske' => [
                'woerterbuch' => \sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent %d /Filter /FlateDecode', $kopf['breite'], $kopf['hoehe'], $tiefe),
                'daten' => $maske,
            ],
        ];
    }

    /**
     * Farbraum /Indexed aus dem PLTE-Chunk.
     */
    private static function palette(string $palette): string
    {
        $eintraege = intdiv(\strlen($palette), 3);
        if ($eintraege < 1 || $eintraege > 256 || 0 !== \strlen($palette) % 3) {
            throw new BildNichtLesbar('Das PNG hat keine gültige Palette.');
        }

        return \sprintf('[/Indexed /DeviceRGB %d <%s>]', $eintraege - 1, bin2hex($palette));
    }

    /**
     * Entpackt und entfiltert die Bilddaten eines PNG mit Alphakanal und teilt sie in Farbe und Maske, beide wieder
     * komprimiert.
     *
     * @param int $farbkanaele  1 (Grau) oder 3 (RGB), ohne Alpha
     * @param int $bytesJeKanal 1 (8 Bit) oder 2 (16 Bit)
     *
     * @return array{string, string} Farbe und Maske, je zlib-komprimiert
     */
    private static function alphaTrennen(string $idat, int $breite, int $hoehe, int $farbkanaele, int $bytesJeKanal): array
    {
        $bpp = ($farbkanaele + 1) * $bytesJeKanal;
        $zeile = $breite * $bpp;
        $erwartet = ($zeile + 1) * $hoehe;
        if ($erwartet > self::MAX_ENTPACKT) {
            throw new BildNichtLesbar('Das PNG mit Transparenz ist zu groß, um es in die PDF zu übernehmen. Speichere es ohne Transparenz oder als JPG.');
        }
        $daten = @gzuncompress($idat, $erwartet);
        if (false === $daten || \strlen($daten) !== $erwartet) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }

        $farbBytes = $farbkanaele * $bytesJeKanal;
        $farbe = '';
        $maske = '';
        $vorige = str_repeat("\0", $zeile);
        for ($y = 0; $y < $hoehe; ++$y) {
            $start = $y * ($zeile + 1);
            $roh = substr($daten, $start + 1, $zeile);
            $aktuell = self::entfiltern(\ord($daten[$start]), $roh, $vorige, $bpp);
            $vorige = $aktuell;
            // Je Pixel erst die Farb-, dann die Alpha-Bytes
            $farbe .= (string) preg_replace('/(.{'.$farbBytes.'}).{'.$bytesJeKanal.'}/s', '$1', $aktuell);
            $maske .= (string) preg_replace('/.{'.$farbBytes.'}(.{'.$bytesJeKanal.'})/s', '$1', $aktuell);
        }

        return [(string) gzcompress($farbe), (string) gzcompress($maske)];
    }

    /**
     * Macht den PNG-Filter einer Zeile rückgängig (PNG-Spezifikation, Abschnitt 9).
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

    /**
     * Schreibt die PDF: Katalog, Seitenbaum, eine Seite, Inhalt, Bild und gegebenenfalls Maske.
     *
     * @param array{breite: int, hoehe: int, woerterbuch: string, daten: string, maske: ?array{woerterbuch: string, daten: string}} $bild
     */
    private static function pdf(array $bild): string
    {
        $quer = $bild['breite'] > $bild['hoehe'];
        $seiteBreite = $quer ? self::A4_LANG : self::A4_KURZ;
        $seiteHoehe = $quer ? self::A4_KURZ : self::A4_LANG;
        $faktor = min($seiteBreite / $bild['breite'], $seiteHoehe / $bild['hoehe']);
        $breite = round($bild['breite'] * $faktor, 2);
        $hoehe = round($bild['hoehe'] * $faktor, 2);
        $x = max(0.0, round(($seiteBreite - $breite) / 2, 2));
        $y = max(0.0, round(($seiteHoehe - $hoehe) / 2, 2));

        $inhalt = \sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /Bild Do Q', $breite, $hoehe, $x, $y);
        $bildWoerterbuch = $bild['woerterbuch'].(null === $bild['maske'] ? '' : ' /SMask 6 0 R');

        $objekte = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => \sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Bild 5 0 R >> >> /Contents 4 0 R >>', $seiteBreite, $seiteHoehe),
            4 => self::stream('', $inhalt),
            5 => self::stream($bildWoerterbuch, $bild['daten']),
        ];
        if (null !== $bild['maske']) {
            $objekte[6] = self::stream($bild['maske']['woerterbuch'], $bild['maske']['daten']);
        }

        $pdf = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
        $versaetze = [];
        foreach ($objekte as $nummer => $objekt) {
            $versaetze[$nummer] = \strlen($pdf);
            $pdf .= $nummer." 0 obj\n".$objekt."\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(\count($objekte) + 1)."\n".'0000000000 65535 f '."\n";
        foreach ($versaetze as $versatz) {
            $pdf .= \sprintf("%010d 00000 n \n", $versatz);
        }
        $pdf .= \sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", \count($objekte) + 1, $xref);

        return $pdf;
    }

    private static function stream(string $woerterbuch, string $daten): string
    {
        return \sprintf("<< %s%s/Length %d >>\nstream\n", $woerterbuch, '' === $woerterbuch ? '' : ' ', \strlen($daten)).$daten."\nendstream";
    }
}

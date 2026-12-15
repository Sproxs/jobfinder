<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Macht aus einem Bild (JPG oder PNG) eine PDF mit genau einer Seite in A4 (#217, Konzept § 4.11): Hochformat für
 * hohe, Querformat für breite Bilder; das Bild füllt die Seite so weit, wie es ohne Verzerren geht, und steht in der
 * Mitte.
 *
 * Ohne Bibliothek: Ein JPG kommt unverändert in die PDF (DCTDecode), ein PNG ohne Zeilensprung und ohne Alpha mit
 * seinen komprimierten Daten samt PNG-Prädiktor (FlateDecode), eine durchsichtige Farbe als Farbmaske. Ein PNG mit
 * Zeilensprung (Adam7), Alphakanal oder Alphawerten in der Palette (tRNS) entpackt PngBild; Alpha wird zur Maske
 * (SMask). So wird jedes PNG, das die Dokumentenablage annimmt, eine Seite (bis 128 MB entpackt).
 */
final class BildAlsPdf
{
    /** A4 in Punkt (1/72 Zoll): 210 × 297 mm */
    private const float A4_KURZ = 595.28;

    private const float A4_LANG = 841.89;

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
     * Ohne Zeilensprung und ohne Alpha (Kanal oder Palette mit tRNS) kommen die komprimierten Daten samt PNG-Prädiktor
     * unverändert in die PDF; eine durchsichtige Farbe (tRNS bei Grau oder RGB) wird zur Farbmaske (/Mask). Sonst
     * entpackt PngBild die Pixel; ein Alphakanal oder die Alphawerte einer Palette werden zur Maske (SMask).
     *
     * @return array{breite: int, hoehe: int, woerterbuch: string, daten: string, maske: ?array{woerterbuch: string, daten: string}}
     */
    private static function png(string $inhalt): array
    {
        $png = PngBild::lesen($inhalt);
        $farbraum = match ($png->farbtyp) {
            0, 4 => '/DeviceGray',
            2, 6 => '/DeviceRGB',
            default => \sprintf('[/Indexed /DeviceRGB %d <%s>]', intdiv(\strlen($png->palette), 3) - 1, bin2hex($png->palette)),
        };
        $bild = ['breite' => $png->breite, 'hoehe' => $png->hoehe];
        $alphakanal = \in_array($png->farbtyp, [4, 6], true);
        $palettenAlpha = 3 === $png->farbtyp && null !== $png->transparenz;

        if (!$png->zeilensprung && !$alphakanal && !$palettenAlpha) {
            return $bild + [
                'woerterbuch' => \sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent %d%s /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors %d /BitsPerComponent %d /Columns %d >>', $png->breite, $png->hoehe, $farbraum, $png->tiefe, self::farbmaske($png, $png->tiefe), $png->kanaele(), $png->tiefe, $png->breite),
                'daten' => $png->idat,
                'maske' => null,
            ];
        }

        $pixel = $png->pixel();
        $tiefe = $png->pixeltiefe();
        $basis = \sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent %d', $png->breite, $png->hoehe, $farbraum, $tiefe);
        $maskenWoerterbuch = \sprintf('/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent %%d /Filter /FlateDecode', $png->breite, $png->hoehe);

        if ($alphakanal) {
            [$farbe, $maske] = self::alphaTrennen($pixel, $png->breite, $png->hoehe, $png->kanaele() - 1, intdiv($tiefe, 8));

            return $bild + [
                'woerterbuch' => $basis.' /Filter /FlateDecode',
                'daten' => self::komprimiert($farbe),
                'maske' => ['woerterbuch' => \sprintf($maskenWoerterbuch, $tiefe), 'daten' => self::komprimiert($maske)],
            ];
        }

        if (3 === $png->farbtyp && null !== $png->transparenz) {
            // Alphawert je Palettenindex; Einträge ohne Wert in tRNS sind deckend
            $alpha = [];
            for ($index = 0; $index < 256; ++$index) {
                $alpha[\chr($index)] = $index < \strlen($png->transparenz) ? $png->transparenz[$index] : "\xFF";
            }

            return $bild + [
                'woerterbuch' => $basis.' /Filter /FlateDecode',
                'daten' => self::komprimiert($pixel),
                'maske' => ['woerterbuch' => \sprintf($maskenWoerterbuch, 8), 'daten' => self::komprimiert(strtr($pixel, $alpha))],
            ];
        }

        return $bild + [
            'woerterbuch' => $basis.self::farbmaske($png, $tiefe).' /Filter /FlateDecode',
            'daten' => self::komprimiert($pixel),
            'maske' => null,
        ];
    }

    /**
     * Die durchsichtige Farbe eines PNG in Grau oder RGB als Farbmaske (/Mask [min max …]) für Abtastwerte mit der
     * gegebenen Tiefe; leer ohne.
     */
    private static function farbmaske(PngBild $png, int $tiefe): string
    {
        if (null === $png->transparenz || !\in_array($png->farbtyp, [0, 2], true)) {
            return '';
        }
        $grenzen = [];
        foreach (str_split($png->transparenz, 2) as $paar) {
            $wert = ((\ord($paar[0]) << 8) | \ord($paar[1])) & ((1 << $png->tiefe) - 1);
            // Grau unter 8 Bit liefert PngBild auf 0–255 gestreckt, die Farbmaske muss mit
            if ($tiefe > $png->tiefe) {
                $wert *= intdiv(255, (1 << $png->tiefe) - 1);
            }
            $grenzen[] = $wert.' '.$wert;
        }

        return ' /Mask ['.implode(' ', $grenzen).']';
    }

    /**
     * Teilt entpackte Pixel mit Alphakanal in Farbe und Maske.
     *
     * @param int $farbkanaele  1 (Grau) oder 3 (RGB), ohne Alpha
     * @param int $bytesJeKanal 1 (8 Bit) oder 2 (16 Bit)
     *
     * @return array{string, string} Farbe und Maske, unkomprimiert
     */
    private static function alphaTrennen(string $pixel, int $breite, int $hoehe, int $farbkanaele, int $bytesJeKanal): array
    {
        $farbBytes = $farbkanaele * $bytesJeKanal;
        $zeile = $breite * ($farbBytes + $bytesJeKanal);
        $farbe = '';
        $maske = '';
        for ($y = 0; $y < $hoehe; ++$y) {
            $aktuell = substr($pixel, $y * $zeile, $zeile);
            // Je Pixel erst die Farb-, dann die Alpha-Bytes
            $farbe .= (string) preg_replace('/(.{'.$farbBytes.'}).{'.$bytesJeKanal.'}/s', '$1', $aktuell);
            $maske .= (string) preg_replace('/.{'.$farbBytes.'}(.{'.$bytesJeKanal.'})/s', '$1', $aktuell);
        }

        return [$farbe, $maske];
    }

    private static function komprimiert(string $daten): string
    {
        return (string) gzcompress($daten);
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

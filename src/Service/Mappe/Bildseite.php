<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Macht aus einem Bild (JPG oder PNG) eine PDF mit genau einer Seite in A4 (#217, Konzept § 4.11): Hochformat für
 * hohe, Querformat für breite Bilder; das Bild füllt die Seite so weit, wie es ohne Verzerren geht, und steht in der
 * Mitte.
 *
 * Die PDF schreibt FPDF (`setasign/fpdf`, ADR 0010). Ein JPG übernimmt FPDF unverändert, ebenso ein deckendes PNG ohne
 * Zeilensprung mit höchstens 8 Bit je Kanal (nach einer Prüfung der Bilddaten). Jedes andere PNG geht vorher durch GD
 * (`ext-gd`), weil FPDF weder Zeilensprung noch 16 Bit je Kanal noch Alphawerte einer Palette kennt: GD liest jedes
 * PNG, das die Dokumentenablage annimmt, und schreibt es ohne Zeilensprung mit 8 Bit je Kanal in RGB neu, bei
 * möglicher Transparenz mit Alphakanal, den FPDF zur Maske (SMask) macht (Antwort des PO vom 15.12.2026, PR #228).
 * Hat so ein PNG mehr als MAX_PIXEL, verkleinert GD es dabei für die Seite (Antwort des PO vom 16.12.2026, PR #228,
 * Option C); die Datei in der Ablage und im ZIP bleibt unverändert. Die eigene Prüfung, welche PNGs FPDF direkt lesen
 * kann, und die Prüfung ihrer Bilddaten sind gewollt (Antwort des PO vom 16.12.2026, PR #228, Frage 2, Option A).
 */
final class Bildseite
{
    /**
     * Mehr Pixel bekommt die Seite bei einem PNG nicht, das GD neu schreiben muss (Zeilensprung, 16 Bit oder
     * Transparenz): Ein größeres verkleinert GD dabei auf höchstens so viele Pixel, im selben Seitenverhältnis
     * (Antwort des PO vom 16.12.2026, PR #228, Option C). 20 Megapixel sind A4 mit gut 450 dpi. Ein deckendes PNG, das
     * FPDF direkt liest, und ein JPG bleiben unverändert, gleich wie viele Pixel sie haben.
     */
    public const int MAX_PIXEL = 20_000_000;

    /**
     * Mehr Pixel liest GD nicht ein: Es hält je Pixel 4 Byte (ein Bild mit Palette dazu 1 Byte), daneben die verkleinerte
     * Fassung mit bis zu 80 MB. Bei 50 Megapixeln bleibt das mit den übrigen Dokumenten der Mappe unter `memory_limit`
     * (512M); darüber endete die Anfrage mit einem Fehler 500 statt mit einem Hinweis. So viele Pixel hat ein PNG unter
     * 10 MB mit Zeilensprung, 16 Bit oder Transparenz nur, wenn es sich ungewöhnlich stark packen lässt.
     * Die Ablehnung darüber ist eine Ausnahme zu „Abgelehnt wird es nicht“ (Antwort des PO vom 16.12.2026, PR #228,
     * Frage 1, Option C), bis ein Bildwerkzeug in einem eigenen Folge-Ticket jedes PNG verkleinern kann.
     */
    public const int MAX_PIXEL_GD = 50_000_000;

    /** A4 in Punkt (1/72 Zoll), wie FPDF es rechnet */
    private const float A4_KURZ = 595.28;

    private const float A4_LANG = 841.89;

    /**
     * @param string $mimeTyp image/jpeg oder image/png
     *
     * @throws BildNichtLesbar
     */
    public static function seite(string $inhalt, string $mimeTyp): string
    {
        [$daten, $typ, $breite, $hoehe] = match ($mimeTyp) {
            'image/jpeg' => self::jpg($inhalt),
            'image/png' => self::png($inhalt),
            default => throw new \InvalidArgumentException('Kein Bildtyp der Dokumentenablage: '.$mimeTyp),
        };

        // FPDF liest Bilder nur aus Dateien
        $pfad = tempnam(sys_get_temp_dir(), 'mappe-bild-');
        if (false === $pfad) {
            throw new \RuntimeException('Keine temporäre Datei für ein Bild der Bewerbungsmappe.');
        }
        try {
            file_put_contents($pfad, $daten);
            unset($daten);

            return self::pdf($pfad, $typ, $breite, $hoehe);
        } finally {
            @unlink($pfad);
        }
    }

    /**
     * @return array{string, string, int, int} Daten, Bildtyp für FPDF, Breite, Höhe
     */
    private static function jpg(string $inhalt): array
    {
        $info = @getimagesizefromstring($inhalt);
        if (false === $info || \IMAGETYPE_JPEG !== $info[2] || $info[0] < 1 || $info[1] < 1) {
            throw new BildNichtLesbar('Das Bild ist kein lesbares JPG.');
        }
        if (!\in_array($info['channels'] ?? 3, [1, 3, 4], true)) {
            throw new BildNichtLesbar('Das JPG hat eine unbekannte Zahl von Farbkanälen.');
        }

        return [$inhalt, 'JPG', $info[0], $info[1]];
    }

    /**
     * Schreibt das PNG mit GD neu: ohne Zeilensprung, 8 Bit je Kanal in RGB, mit Alphakanal nur, wenn das Bild
     * Transparenz haben kann (Alphakanal oder tRNS); sonst ohne, damit keine überflüssige Maske entsteht.
     *
     * @return array{string, string, int, int} Daten, Bildtyp für FPDF, Breite, Höhe
     */
    private static function png(string $inhalt): array
    {
        $info = @getimagesizefromstring($inhalt);
        if (false === $info || \IMAGETYPE_PNG !== $info[2] || $info[0] < 1 || $info[1] < 1) {
            throw new BildNichtLesbar('Das Bild ist kein lesbares PNG.');
        }
        if (self::kannFpdfDirektLesen($inhalt)) {
            self::bilddatenPruefen($inhalt, $info[0], $info[1]);

            return [$inhalt, 'PNG', $info[0], $info[1]];
        }
        if ($info[0] * $info[1] > self::MAX_PIXEL_GD) {
            throw new BildNichtLesbar(\sprintf('Das PNG ist zu groß, um es in die PDF zu übernehmen (über %d Megapixel mit Zeilensprung, 16 Bit oder Transparenz). Speichere es kleiner oder als JPG.', intdiv(self::MAX_PIXEL_GD, 1_000_000)));
        }
        [$breite, $hoehe] = self::zielgroesse($info[0], $info[1]);

        // Ein beschädigtes PNG meldet libpng als Warnung, das Ergebnis ist dann false
        $bild = @imagecreatefromstring($inhalt);
        if (false === $bild) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }
        $transparent = self::kannTransparentSein($inhalt);
        if ($transparent && imagecolortransparent($bild) >= 0) {
            // Eine durchsichtige Farbe (tRNS bei Grau oder RGB) kennt GD nur als Farbschlüssel, den imagepng mit
            // Alphakanal übergeht. imagecopyresized lässt Pixel in dieser Farbe aus, auf der durchsichtigen Fläche
            // bleiben sie durchsichtig; verkleinert wird dabei ohne Mitteln, denn gemittelt fiele der Farbschlüssel weg.
            $flaeche = self::flaeche($breite, $hoehe);
            imagecopyresized($flaeche, $bild, 0, 0, 0, 0, $breite, $hoehe, $info[0], $info[1]);
            $bild = $flaeche;
        } elseif ($breite !== $info[0]) {
            // Liest auch eine Palette samt Transparenz richtig (gdImageGetTrueColorPixel)
            $flaeche = self::flaeche($breite, $hoehe);
            imagecopyresampled($flaeche, $bild, 0, 0, 0, 0, $breite, $hoehe, $info[0], $info[1]);
            $bild = $flaeche;
        } elseif (!imageistruecolor($bild)) {
            imagepalettetotruecolor($bild);
        }
        unset($flaeche);
        imageinterlace($bild, false);
        imagealphablending($bild, false);
        imagesavealpha($bild, $transparent);
        ob_start();
        $geschrieben = imagepng($bild);
        $daten = (string) ob_get_clean();
        unset($bild);
        if (!$geschrieben || '' === $daten) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }

        return [$daten, 'PNG', $breite, $hoehe];
    }

    /**
     * Breite und Höhe der Seite für ein PNG, das GD neu schreibt: unverändert bis MAX_PIXEL, sonst im selben
     * Seitenverhältnis so verkleinert, dass es höchstens MAX_PIXEL sind.
     *
     * @return array{int<1, max>, int<1, max>}
     */
    private static function zielgroesse(int $breite, int $hoehe): array
    {
        if ($breite * $hoehe <= self::MAX_PIXEL) {
            return [max(1, $breite), max(1, $hoehe)];
        }
        $faktor = sqrt(self::MAX_PIXEL / ($breite * $hoehe));

        return [max(1, (int) floor($breite * $faktor)), max(1, (int) floor($hoehe * $faktor))];
    }

    /**
     * Leere, ganz durchsichtige Fläche in Echtfarben, auf die GD ohne Überblenden kopiert.
     *
     * @param int<1, max> $breite
     * @param int<1, max> $hoehe
     */
    private static function flaeche(int $breite, int $hoehe): \GdImage
    {
        $flaeche = imagecreatetruecolor($breite, $hoehe);
        if (false === $flaeche) {
            throw new \RuntimeException('GD legt keine Fläche für ein Bild der Bewerbungsmappe an.');
        }
        imagealphablending($flaeche, false);
        imagefill($flaeche, 0, 0, (int) imagecolorallocatealpha($flaeche, 0, 0, 0, 127));

        return $flaeche;
    }

    /**
     * Ein deckendes PNG ohne Zeilensprung mit höchstens 8 Bit je Kanal in Graustufen, RGB oder mit Palette übernimmt
     * FPDF unverändert: Es kopiert die gepackten Bilddaten (IDAT) in die PDF, ohne sie zu entpacken. So braucht auch ein
     * großer Scan (A4 mit 600 dpi, rund 35 Megapixel) kaum mehr Arbeitsspeicher als die Datei selbst.
     */
    private static function kannFpdfDirektLesen(string $inhalt): bool
    {
        if (\strlen($inhalt) < 33 || 'IHDR' !== substr($inhalt, 12, 4)) {
            return false;
        }
        $bit = \ord($inhalt[24]);
        $farbtyp = \ord($inhalt[25]);
        $gueltig = match ($farbtyp) {
            0, 3 => \in_array($bit, [1, 2, 4, 8], true),
            2 => 8 === $bit,
            default => false,
        };

        return $gueltig
            && "\0\0" === substr($inhalt, 26, 2) // Kompression und Filter wie in der Norm
            && "\0" === $inhalt[28] // ohne Zeilensprung
            && !self::kannTransparentSein($inhalt);
    }

    /**
     * Prüft, ob sich die Bilddaten eines PNG, das FPDF unverändert übernimmt, vollständig entpacken lassen und genau
     * so viele Bytes ergeben, wie das Bild braucht. Entpackt wird stückweise und ohne das Ergebnis zu behalten, so dass
     * auch eine Datei, die sich stark entpacken lässt, den Arbeitsspeicher nicht füllt.
     *
     * @throws BildNichtLesbar
     */
    private static function bilddatenPruefen(string $inhalt, int $breite, int $hoehe): void
    {
        $kanaele = 2 === \ord($inhalt[25]) ? 3 : 1;
        $zeile = intdiv($breite * $kanaele * \ord($inhalt[24]) + 7, 8);
        $erwartet = $hoehe * (1 + $zeile);

        $kontext = inflate_init(\ZLIB_ENCODING_DEFLATE);
        if (false === $kontext) {
            throw new \RuntimeException('zlib lässt sich nicht starten.');
        }
        $entpackt = 0;
        $ende = false;
        $pos = 8;
        $laenge = \strlen($inhalt);
        while ($pos + 8 <= $laenge) {
            $chunk = unpack('Nlaenge', $inhalt, $pos);
            \assert(\is_array($chunk) && \is_int($chunk['laenge']));
            $typ = substr($inhalt, $pos + 4, 4);
            $daten = $pos + 8;
            if ($daten + $chunk['laenge'] + 4 > $laenge) {
                break;
            }
            if ('IEND' === $typ) {
                $ende = true;
                break;
            }
            if ('IDAT' === $typ) {
                // In Stücken von 8 KB: Mehr als rund das Tausendfache entpackt Deflate aus einem Stück nicht
                for ($i = 0; $i < $chunk['laenge']; $i += 8192) {
                    $stueck = substr($inhalt, $daten + $i, min(8192, $chunk['laenge'] - $i));
                    $ausgabe = @inflate_add($kontext, $stueck, \ZLIB_SYNC_FLUSH);
                    if (false === $ausgabe) {
                        throw new BildNichtLesbar('Das PNG ist beschädigt.');
                    }
                    $entpackt += \strlen($ausgabe);
                    if ($entpackt > $erwartet) {
                        throw new BildNichtLesbar('Das PNG ist beschädigt.');
                    }
                }
            }
            $pos = $daten + $chunk['laenge'] + 4;
        }

        if (!$ende || $entpackt !== $erwartet || \ZLIB_STREAM_END !== inflate_get_status($kontext)) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }
    }

    /**
     * Farbtyp mit Alphakanal (4 oder 6, Byte 25 im IHDR) oder ein Chunk tRNS vor den Bilddaten.
     */
    private static function kannTransparentSein(string $inhalt): bool
    {
        if (\in_array(\ord($inhalt[25] ?? "\0"), [4, 6], true)) {
            return true;
        }
        $trns = strpos($inhalt, 'tRNS');
        $idat = strpos($inhalt, 'IDAT');

        return false !== $trns && (false === $idat || $trns < $idat);
    }

    private static function pdf(string $pfad, string $typ, int $breite, int $hoehe): string
    {
        $quer = $breite > $hoehe;
        $seiteBreite = $quer ? self::A4_LANG : self::A4_KURZ;
        $seiteHoehe = $quer ? self::A4_KURZ : self::A4_LANG;
        $faktor = min($seiteBreite / $breite, $seiteHoehe / $hoehe);
        $w = $breite * $faktor;
        $h = $hoehe * $faktor;

        try {
            $pdf = new \FPDF($quer ? 'L' : 'P', 'pt', 'A4');
            // Unkomprimiert bleibt nur der Inhalt der Seite (eine Zeile); die Bilddaten sind es ohnehin
            $pdf->SetCompression(false);
            $pdf->SetAutoPageBreak(false);
            $pdf->SetMargins(0, 0);
            $pdf->AddPage();
            $pdf->Image($pfad, max(0.0, ($seiteBreite - $w) / 2), max(0.0, ($seiteHoehe - $h) / 2), $w, $h, $typ);

            $ausgabe = $pdf->Output('S');
        } catch (\Exception $e) {
            // FPDF meldet jeden Fehler als \Exception („FPDF error: …“), etwa bei einem unvollständigen JPG
            throw new BildNichtLesbar('JPG' === $typ ? 'Das Bild ist kein lesbares JPG.' : 'Das PNG ist beschädigt.', previous: $e);
        }
        if (!\is_string($ausgabe)) {
            throw new \LogicException('FPDF liefert mit Output(\'S\') keinen Text.');
        }

        return $ausgabe;
    }
}

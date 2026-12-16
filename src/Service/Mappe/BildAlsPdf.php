<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Macht aus einem Bild (JPG oder PNG) eine PDF mit genau einer Seite in A4 (#217, Konzept § 4.11): Hochformat für
 * hohe, Querformat für breite Bilder; das Bild füllt die Seite so weit, wie es ohne Verzerren geht, und steht in der
 * Mitte.
 *
 * Die PDF schreibt FPDF (`setasign/fpdf`, ADR 0010). Ein JPG übernimmt FPDF unverändert. Ein PNG geht vorher durch GD
 * (`ext-gd`), weil FPDF weder Zeilensprung noch 16 Bit je Kanal noch Alphawerte einer Palette kennt: GD liest jedes
 * PNG, das die Dokumentenablage annimmt, und schreibt es ohne Zeilensprung mit 8 Bit je Kanal in RGB neu, bei
 * möglicher Transparenz mit Alphakanal, den FPDF zur Maske (SMask) macht (Antwort des PO vom 15.12.2026, PR #228).
 */
final class BildAlsPdf
{
    /**
     * Mehr Pixel nimmt die Mappe bei einem PNG nicht an: GD hält je Pixel 4 Byte, FPDF trennt danach Farbe und Alpha in
     * weiteren Kopien. Bei 20 Megapixeln (A4 mit gut 450 dpi) bleibt eine Anfrage deutlich unter `memory_limit` (512M).
     */
    public const int MAX_PIXEL = 20_000_000;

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
        if ($info[0] * $info[1] > self::MAX_PIXEL) {
            throw new BildNichtLesbar(\sprintf('Das PNG ist zu groß, um es in die PDF zu übernehmen (über %d Megapixel). Speichere es kleiner oder als JPG.', intdiv(self::MAX_PIXEL, 1_000_000)));
        }

        // Ein beschädigtes PNG meldet libpng als Warnung, das Ergebnis ist dann false
        $bild = @imagecreatefromstring($inhalt);
        if (false === $bild) {
            throw new BildNichtLesbar('Das PNG ist beschädigt.');
        }
        if (!imageistruecolor($bild)) {
            imagepalettetotruecolor($bild);
        }
        $transparent = self::kannTransparentSein($inhalt);
        if ($transparent && imagecolortransparent($bild) >= 0) {
            // Eine durchsichtige Farbe (tRNS bei Grau oder RGB) kennt GD nur als Farbschlüssel, den imagepng mit
            // Alphakanal übergeht. imagecopy lässt Pixel in dieser Farbe aus, auf der durchsichtigen Fläche bleiben
            // sie durchsichtig.
            $flaeche = imagecreatetruecolor($info[0], $info[1]);
            imagealphablending($flaeche, false);
            imagefill($flaeche, 0, 0, (int) imagecolorallocatealpha($flaeche, 0, 0, 0, 127));
            imagecopy($flaeche, $bild, 0, 0, 0, 0, $info[0], $info[1]);
            $bild = $flaeche;
        }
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

        return [$daten, 'PNG', $info[0], $info[1]];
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

<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Service\StelleHinzufuegen\Seitentext;
use DirectoryTree\ImapEngine\FileMessage;

/**
 * Was der Jobfinder von einer Mail an eine Alert-Adresse aufhebt, wenn er keine Stelle darin erkennt (#250):
 * Absender, Betreff und den Text ohne HTML. Hat die Mail einen Textteil, zählt der; sonst wird der HTML-Teil zu Text
 * (wie bei „Stelle per URL“, Seitentext), ohne Bilder, Skripte und Formulare.
 */
final readonly class Mailinhalt
{
    /** Höchstlänge des aufgehobenen Texts in Zeichen; der Rest fällt weg */
    public const int MAX_TEXT = 100_000;

    /** Höchstlänge von Absender und Betreff in Zeichen */
    private const int MAX_ZEILE = 500;

    /**
     * @param string|null $text null, wenn sich die Mail nicht lesen ließ
     */
    private function __construct(
        public string $absender,
        public string $betreff,
        public ?string $text,
    ) {
    }

    /**
     * Liest eine rohe Mail. Scheitert das Lesen, bleiben Absender und Betreff leer und der Text null.
     */
    public static function ausRoh(string $roh): self
    {
        try {
            $mail = new FileMessage($roh);
            $text = $mail->text();
            if (null === $text || '' === trim($text)) {
                $html = $mail->html();
                $text = null === $html ? '' : Seitentext::ausHtml($html, 'UTF-8');
            }

            return new self(
                self::zeile($mail->from()?->email() ?? ''),
                self::zeile($mail->subject() ?? ''),
                self::kuerzen(self::gueltigesUtf8($text), self::MAX_TEXT),
            );
        } catch (\Throwable) {
            return new self('', '', null);
        }
    }

    /**
     * Nur Absender und Betreff aus den Kopfzeilen, etwa bei einer Mail, die zu groß zum Lesen ist.
     */
    public static function ausKopf(string $kopf): self
    {
        try {
            $mail = new FileMessage(rtrim($kopf)."\r\n\r\n");

            return new self(self::zeile($mail->from()?->email() ?? ''), self::zeile($mail->subject() ?? ''), null);
        } catch (\Throwable) {
            return new self('', '', null);
        }
    }

    private static function zeile(string $wert): string
    {
        $wert = preg_replace('/\s+/u', ' ', self::gueltigesUtf8($wert)) ?? '';

        return self::kuerzen(trim($wert), self::MAX_ZEILE);
    }

    private static function gueltigesUtf8(string $wert): string
    {
        return mb_check_encoding($wert, 'UTF-8') ? $wert : mb_convert_encoding($wert, 'UTF-8', 'UTF-8');
    }

    private static function kuerzen(string $wert, int $laenge): string
    {
        return mb_strlen($wert) > $laenge ? mb_substr($wert, 0, $laenge).'…' : $wert;
    }
}

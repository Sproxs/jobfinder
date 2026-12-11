<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

use App\Service\Llm\Kalendertag;

/**
 * Der Abruf einer Seite für „Stelle per URL“ ist gescheitert oder hat kaum Text ergeben. Die Meldung ist für den
 * Jobsuchenden gedacht.
 */
final class SeitenabrufFehlgeschlagen extends \RuntimeException
{
    public static function ungueltigeUrl(): self
    {
        return new self('Bitte gib einen vollständigen Link mit http:// oder https:// an.');
    }

    public static function nichtErlaubt(): self
    {
        return new self('Diese Adresse ruft der Jobfinder nicht ab: Sie liegt in einem internen Netz, ist nicht auffindbar oder nutzt weder http noch https.');
    }

    public static function zuVieleWeiterleitungen(): self
    {
        return new self('Die Seite leitet zu oft weiter.');
    }

    public static function zeitUeberschritten(float $sekunden): self
    {
        return new self(\sprintf('Die Seite hat nicht innerhalb von %d Sekunden geantwortet.', (int) $sekunden));
    }

    public static function zuGross(int $bytes): self
    {
        return new self(\sprintf('Die Seite ist größer als %d MB.', intdiv($bytes, 1024 * 1024)));
    }

    public static function httpStatus(int $status): self
    {
        return new self(\sprintf('Die Seite antwortet mit HTTP %d.', $status));
    }

    public static function keineWebseite(string $inhaltstyp): self
    {
        return new self(\sprintf('Unter dem Link liegt keine Webseite, sondern eine Datei vom Typ „%s“.', $inhaltstyp));
    }

    public static function kaumText(): self
    {
        return new self('Auf der Seite steht kaum Text, vermutlich lädt sie die Anzeige erst per JavaScript.');
    }

    public static function zuVieleAbrufe(\DateTimeImmutable $wiederAb): self
    {
        $uhrzeit = $wiederAb->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('H:i');

        return new self(\sprintf('Höchstens %d Links pro Stunde ruft der Jobfinder für dich ab; der nächste geht ab %s Uhr.', UrlVorausfuellen::ABRUFE_PRO_STUNDE, $uhrzeit));
    }

    public static function nichtErreichbar(): self
    {
        return new self('Die Seite ließ sich nicht abrufen. Ist der Link richtig?');
    }
}

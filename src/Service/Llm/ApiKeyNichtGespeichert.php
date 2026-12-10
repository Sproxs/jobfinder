<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Ein API-Key wurde nicht gespeichert. Die Meldung ist für den Jobsuchenden gedacht und nennt nie den Key.
 */
final class ApiKeyNichtGespeichert extends \RuntimeException
{
    public static function ohneServerSchluessel(): self
    {
        return new self('Auf diesem Server fehlt LLM_KEY_SCHLUESSEL, deshalb lässt sich kein API-Key speichern. Der Betreiber ergänzt ihn mit bin/wizard-server.sh (README).');
    }

    public static function leer(): self
    {
        return new self('Bitte einen API-Key eingeben.');
    }

    public static function ungueltigeZeichen(): self
    {
        return new self('Das ist kein API-Key: Er darf keine Leerzeichen oder Zeilenumbrüche enthalten und höchstens '.ApiKeyHinterlegung::HOECHSTLAENGE.' Zeichen lang sein. Nichts gespeichert.');
    }

    public static function zuVielePruefungen(\DateTimeImmutable $wiederAb): self
    {
        $uhrzeit = $wiederAb->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('H:i');

        return new self(\sprintf('Höchstens %d Prüfungen pro Stunde. Nichts gespeichert; der nächste Versuch geht ab %s Uhr.', ApiKeyHinterlegung::PRUEFUNGEN_PRO_STUNDE, $uhrzeit));
    }

    /**
     * @param string $einzelheiten Meldung des Anbieters, schon ohne Key
     */
    public static function abgelehnt(LlmFehlergrund $grund, string $einzelheiten): self
    {
        if ($grund->istVoruebergehend()) {
            return new self('Anthropic ist gerade nicht erreichbar ('.$einzelheiten.'). Der API-Key wurde nicht gespeichert; bitte später erneut versuchen.');
        }

        return new self('Anthropic hat den API-Key abgelehnt ('.$einzelheiten.'). Nichts gespeichert.');
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Kandidatenprofil;

use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;

/**
 * Verschlüsselt Lebenslauf und Prioritäten des Kandidatenprofils (#152) mit demselben Verfahren und Schlüssel wie
 * den API-Key (`sodium_crypto_secretbox` mit LLM_KEY_SCHLUESSEL, ADR 0006, K1): Jedes Verschlüsseln nimmt eine neue
 * Nonce.
 *
 * Ein verschlüsselter Wert trägt das Präfix `verschluesselt:v1:`. Ein Wert ohne das Präfix ist Altbestand von vor
 * #152 (Klartext): Er wird unverändert gelesen und beim nächsten Schreiben, von der Migration oder von
 * `app:kandidatenprofil:verschluesseln` verschlüsselt.
 */
final readonly class KandidatenprofilVerschluesselung
{
    public const string PRAEFIX = 'verschluesselt:v1:';

    public function __construct(private ApiKeyVerschluesselung $verschluesselung)
    {
    }

    /**
     * Ob ein gültiger LLM_KEY_SCHLUESSEL gesetzt ist; ohne ihn lassen sich Lebenslauf und Prioritäten nicht speichern.
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    public static function istVerschluesselt(string $gespeichert): bool
    {
        return str_starts_with($gespeichert, self::PRAEFIX);
    }

    /**
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL
     */
    public function verschluesseln(#[\SensitiveParameter] string $klartext): string
    {
        return self::PRAEFIX.$this->verschluesselung->verschluesseln($klartext);
    }

    /**
     * @throws KandidatenprofilNichtEntschluesselbar bei falschem oder fehlendem Server-Schlüssel und bei
     *                                               verfälschtem Wert
     */
    public function entschluesseln(string $gespeichert): string
    {
        if (!self::istVerschluesselt($gespeichert)) {
            return $gespeichert;
        }

        try {
            return $this->verschluesselung->entschluesseln(substr($gespeichert, \strlen(self::PRAEFIX)));
        } catch (ApiKeyNichtEntschluesselbar $e) {
            throw new KandidatenprofilNichtEntschluesselbar($e->getMessage(), previous: $e);
        }
    }
}

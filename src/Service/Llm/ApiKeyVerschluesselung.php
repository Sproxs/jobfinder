<?php

declare(strict_types=1);

namespace App\Service\Llm;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Verschlüsselt den API-Key eines Jobsuchenden mit libsodium (`sodium_crypto_secretbox`, ADR 0006, K1).
 *
 * Schlüssel ist LLM_KEY_SCHLUESSEL (32 Byte, base64) aus `.env.local`, unabhängig von APP_SECRET. Jedes
 * Verschlüsseln nimmt eine neue zufällige Nonce; gespeichert wird base64(Nonce ‖ Geheimtext). Die Authentifizierung
 * von secretbox erkennt einen falschen Schlüssel und jeden verfälschten Wert; dann gibt es einen eigenen Fehler,
 * nie Klartext.
 */
final readonly class ApiKeyVerschluesselung
{
    /** Der Server-Schlüssel als 32 Byte, leer ohne gültigen LLM_KEY_SCHLUESSEL */
    private string $schluessel;

    public function __construct(
        #[Autowire(env: 'LLM_KEY_SCHLUESSEL')]
        #[\SensitiveParameter]
        string $serverSchluessel,
    ) {
        $roh = base64_decode(trim($serverSchluessel), true);
        $this->schluessel = \is_string($roh) && \SODIUM_CRYPTO_SECRETBOX_KEYBYTES === \strlen($roh) ? $roh : '';
    }

    /**
     * Ob ein gültiger LLM_KEY_SCHLUESSEL gesetzt ist; ohne ihn lässt sich kein API-Key speichern.
     */
    public function istEingerichtet(): bool
    {
        return '' !== $this->schluessel;
    }

    /**
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL
     */
    public function verschluesseln(#[\SensitiveParameter] string $apiKey): string
    {
        $schluessel = $this->schluessel;
        if ('' === $schluessel) {
            throw new ServerSchluesselFehlt();
        }

        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($apiKey, $nonce, $schluessel));
    }

    /**
     * @throws ApiKeyNichtEntschluesselbar bei falschem oder fehlendem Server-Schlüssel und bei verfälschtem Wert
     */
    public function entschluesseln(string $verschluesselt): string
    {
        $schluessel = $this->schluessel;
        if ('' === $schluessel) {
            throw new ApiKeyNichtEntschluesselbar('LLM_KEY_SCHLUESSEL fehlt oder ist ungültig');
        }

        $roh = base64_decode($verschluesselt, true);
        if (!\is_string($roh) || \strlen($roh) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new ApiKeyNichtEntschluesselbar('kein verschlüsselter Wert');
        }

        $klartext = sodium_crypto_secretbox_open(
            substr($roh, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($roh, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $schluessel,
        );
        if (false === $klartext) {
            throw new ApiKeyNichtEntschluesselbar('falscher LLM_KEY_SCHLUESSEL oder verfälschter Wert');
        }

        return $klartext;
    }
}

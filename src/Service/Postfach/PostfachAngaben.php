<?php

declare(strict_types=1);

namespace App\Service\Postfach;

/**
 * Geprüfte Angaben zum eigenen Postfach (#301), ohne das App-Passwort: Adresse, Server und Port.
 *
 * Erlaubt sind nur die beiden Ports für verschlüsselten Versand: 465 (TLS von Anfang an) und 587 (STARTTLS, Pflicht).
 * Der Server ist ein Name, keine IP-Adresse: Seine Adresse prüft die Postfachhinterlegung selbst, und das Zertifikat
 * wird gegen diesen Namen geprüft.
 */
final readonly class PostfachAngaben
{
    /** Port mit TLS von Anfang an (SMTPS) */
    public const int PORT_TLS = 465;

    /** Port mit STARTTLS; ohne STARTTLS bricht die Verbindung ab */
    public const int PORT_STARTTLS = 587;

    public const array PORTS = [self::PORT_TLS, self::PORT_STARTTLS];

    /** Vorausgefüllt für Gmail */
    public const string GMAIL_SERVER = 'smtp.gmail.com';

    public const int GMAIL_PORT = self::PORT_TLS;

    public const int ADRESSE_HOECHSTLAENGE = 254;

    private function __construct(
        public string $adresse,
        /** klein und als ASCII (Umlaut-Domains als Punycode) */
        public string $server,
        public int $port,
    ) {
    }

    /**
     * @throws PostfachNichtGespeichert bei ungültigen Angaben
     */
    public static function aus(string $adresse, string $server, string $port): self
    {
        $adresse = trim($adresse);
        if ('' === $adresse || mb_strlen($adresse) > self::ADRESSE_HOECHSTLAENGE || false === filter_var($adresse, \FILTER_VALIDATE_EMAIL)) {
            throw PostfachNichtGespeichert::ungueltigeAdresse();
        }

        $server = self::servername($server);
        if (null === $server) {
            throw PostfachNichtGespeichert::ungueltigerServer();
        }

        $port = trim($port);
        if (!\in_array($port, array_map(strval(...), self::PORTS), true)) {
            throw PostfachNichtGespeichert::ungueltigerPort();
        }

        return new self($adresse, $server, (int) $port);
    }

    /**
     * Ob der Server von Anfang an TLS spricht (465); sonst ist STARTTLS Pflicht (587).
     */
    public function tlsVonAnfangAn(): bool
    {
        return self::PORT_TLS === $this->port;
    }

    /**
     * Ein Hostname aus mindestens zwei Teilen, dessen letzter Teil keine Zahl ist (also keine IPv4-Adresse); IPv6 und
     * alles mit anderen Zeichen fällt ohnehin heraus.
     */
    private static function servername(string $eingabe): ?string
    {
        $name = rtrim(mb_strtolower(trim($eingabe)), '.');
        if ('' === $name) {
            return null;
        }
        $ascii = idn_to_ascii($name, \IDNA_DEFAULT | \IDNA_USE_STD3_RULES | \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46);
        if (false === $ascii || \strlen($ascii) > 253) {
            return null;
        }
        if (1 !== preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?=[a-z0-9-]*[a-z])[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $ascii)) {
            return null;
        }

        return $ascii;
    }
}

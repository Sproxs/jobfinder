<?php

declare(strict_types=1);

/*
 * Mailserver-Ersatz mit TLS für SmtpPostfachpruefungMitTlsTest (#301): spricht auf „465“ TLS von Anfang an, auf „587“
 * erst unverschlüsselt und nach STARTTLS verschlüsselt, mit dem Zertifikat aus der PEM-Datei. AUTH bietet er nur an,
 * wenn das letzte Argument „mit-auth“ ist; ohne AUTH nimmt er die Mail trotzdem an, wie ein offener Server für die
 * eigene Domain. Lauscht auf einem freien Port an 127.0.0.1, schreibt ihn in die Port-Datei und jede empfangene Zeile
 * in die Protokoll-Datei; bedient Verbindungen, bis der Test den Prozess beendet.
 *
 * Aufruf: php smtp-mit-tls.php <Port-Datei> <Protokoll-Datei> <PEM-Datei> <465|587> <mit-auth|ohne-auth>
 */

$portDatei = $argv[1] ?? '';
$protokoll = $argv[2] ?? '';
$pem = $argv[3] ?? '';
$modus = $argv[4] ?? '';
$auth = $argv[5] ?? '';
if ('' === $portDatei || '' === $protokoll || '' === $pem || !in_array($modus, ['465', '587'], true) || !in_array($auth, ['mit-auth', 'ohne-auth'], true)) {
    fwrite(\STDERR, "Aufruf: php smtp-mit-tls.php <Port-Datei> <Protokoll-Datei> <PEM-Datei> <465|587> <mit-auth|ohne-auth>\n");
    exit(2);
}

$kontext = stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false]]);
$schema = '465' === $modus ? 'tls' : 'tcp';
$server = stream_socket_server($schema.'://127.0.0.1:0', $fehlercode, $fehler, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, $kontext);
if (false === $server) {
    fwrite(\STDERR, "Kein Socket: {$fehler}\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
file_put_contents($portDatei, false === $name ? '' : substr($name, strrpos($name, ':') + 1));

while (true) {
    $verbindung = @stream_socket_accept($server, 30);
    if (false === $verbindung) {
        exit(0);
    }
    $verschluesselt = '465' === $modus;
    fwrite($verbindung, "220 attrappe ESMTP\r\n");
    $inDaten = false;
    while (false !== ($zeile = fgets($verbindung))) {
        file_put_contents($protokoll, $zeile, \FILE_APPEND);
        if ($inDaten) {
            if (".\r\n" === $zeile) {
                $inDaten = false;
                fwrite($verbindung, "250 angenommen\r\n");
            }
            continue;
        }
        $befehl = strtoupper(substr(trim($zeile), 0, 8));
        if ('STARTTLS' === $befehl && !$verschluesselt) {
            fwrite($verbindung, "220 los\r\n");
            if (true !== stream_socket_enable_crypto($verbindung, true, \STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                break;
            }
            $verschluesselt = true;
            continue;
        }
        $befehl = substr($befehl, 0, 4);
        $antwort = match ($befehl) {
            'EHLO' => "250-attrappe\r\n"
                .($verschluesselt ? '' : "250-STARTTLS\r\n")
                .($verschluesselt && 'mit-auth' === $auth ? "250-AUTH PLAIN\r\n" : '')
                ."250 8BITMIME\r\n",
            'AUTH' => "235 angemeldet\r\n",
            'DATA' => "354 weiter\r\n",
            'QUIT' => "221 tschuess\r\n",
            default => "250 OK\r\n",
        };
        if ('DATA' === $befehl) {
            $inDaten = true;
        }
        fwrite($verbindung, $antwort);
        if ('QUIT' === $befehl) {
            break;
        }
    }
    fclose($verbindung);
}

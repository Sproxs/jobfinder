<?php

declare(strict_types=1);

/*
 * Mailserver-Ersatz für SmtpPostfachpruefungTest (#301): spricht SMTP nur unverschlüsselt, bietet kein STARTTLS, aber
 * AUTH an und schreibt jede empfangene Zeile in eine Datei. Lauscht auf einem freien Port an 127.0.0.1 und schreibt
 * ihn in die Port-Datei; bedient Verbindungen, bis der Test den Prozess beendet.
 *
 * Aufruf: php smtp-ohne-tls.php <Port-Datei> <Protokoll-Datei>
 */

$portDatei = $argv[1] ?? '';
$protokoll = $argv[2] ?? '';
if ('' === $portDatei || '' === $protokoll) {
    fwrite(\STDERR, "Aufruf: php smtp-ohne-tls.php <Port-Datei> <Protokoll-Datei>\n");
    exit(2);
}

$server = stream_socket_server('tcp://127.0.0.1:0', $fehlercode, $fehler);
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
    fwrite($verbindung, "220 attrappe ESMTP\r\n");
    while (false !== ($zeile = fgets($verbindung))) {
        file_put_contents($protokoll, $zeile, \FILE_APPEND);
        $befehl = strtoupper(substr(trim($zeile), 0, 4));
        $antwort = match ($befehl) {
            'EHLO' => "250-attrappe\r\n250 AUTH LOGIN PLAIN\r\n",
            'AUTH' => "235 angemeldet\r\n",
            'DATA' => "354 weiter\r\n",
            'QUIT' => "221 tschuess\r\n",
            default => "250 OK\r\n",
        };
        fwrite($verbindung, $antwort);
        if ('QUIT' === $befehl) {
            break;
        }
    }
    fclose($verbindung);
}

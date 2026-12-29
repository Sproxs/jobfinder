<?php

declare(strict_types=1);

namespace App\Service\Postfach;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Die abgesicherte SMTP-Verbindung zum Postfach des Jobsuchenden, gemeinsam für Testmail (#301) und Versand der
 * Bewerbungen (#303):
 *
 * - verbunden wird genau mit der geprüften öffentlichen IP (kein zweites DNS, kein DNS-Rebinding); das Zertifikat wird
 *   gegen den Servernamen geprüft (`peer_name`), ein falsches oder selbst signiertes bricht ab;
 * - Port 465 spricht TLS von Anfang an, auf 587 ist STARTTLS Pflicht (`requireTls`): Unverschlüsselt geht nichts
 *   raus, auch nicht die Anmeldung;
 * - angemeldet wird nur mit LOGIN oder PLAIN, also über die verschlüsselte Verbindung, mit der Adresse als Benutzername;
 *   ob die Anmeldung gelang, sagt istAngemeldet() (Symfony würde ohne AUTH-Angebot unangemeldet schicken);
 * - ohne Logger und ohne Event-Dispatcher: Das Gespräch mit dem Server (darin steht das App-Passwort in base64) und
 *   seine Meldungen landen nirgends.
 */
final class SmtpVerbindung
{
    public const float ZEITLIMIT_SEKUNDEN = 10.0;

    /**
     * @param string|null $zertifizierungsstellen PEM-Datei mit den vertrauten Zertifizierungsstellen; null heißt die des Systems
     *
     * @return array{EsmtpTransport, list<MitgezaehlteAnmeldung>}
     */
    public static function aufbauen(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip, int $port, ?string $zertifizierungsstellen): array
    {
        $anmeldungen = [new MitgezaehlteAnmeldung(new LoginAuthenticator()), new MitgezaehlteAnmeldung(new PlainAuthenticator())];
        $transport = new EsmtpTransport(
            str_contains($ip, ':') ? '['.$ip.']' : $ip,
            $port,
            $angaben->tlsVonAnfangAn(),
            authenticators: $anmeldungen,
        );
        $transport->setRequireTls(true);
        $transport->setAutoTls(true);
        $transport->setUsername($angaben->adresse);
        $transport->setPassword($passwort);
        $stream = $transport->getStream();
        \assert($stream instanceof SocketStream);
        $stream->setTimeout(self::ZEITLIMIT_SEKUNDEN);
        $stream->setStreamOptions(['ssl' => [
            'peer_name' => $angaben->server,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
        ] + (null === $zertifizierungsstellen ? [] : ['cafile' => $zertifizierungsstellen])]);

        return [$transport, $anmeldungen];
    }

    /**
     * @param list<MitgezaehlteAnmeldung> $anmeldungen
     */
    public static function istAngemeldet(array $anmeldungen): bool
    {
        return [] !== array_filter($anmeldungen, static fn (MitgezaehlteAnmeldung $a): bool => $a->istAngemeldet());
    }

    public static function beenden(EsmtpTransport $transport): void
    {
        try {
            $transport->stop();
        } catch (TransportExceptionInterface) {
            // Die Mail ist schon raus oder gescheitert; ein Fehler beim QUIT ändert daran nichts
        }
    }

    /**
     * Ordnet Fehler beim Verbinden, beim TLS und bei der Anmeldung ein, nur nach der Art der Meldung von Symfony.
     */
    public static function grundBeimVerbinden(TransportExceptionInterface $e): PostfachFehlergrund
    {
        $meldung = $e->getMessage();

        return match (true) {
            str_starts_with($meldung, 'Failed to authenticate'), str_starts_with($meldung, 'Failed to find an authenticator') => PostfachFehlergrund::AnmeldungAbgelehnt,
            // Nicht nach „ssl“ allein suchen: „ssl://“ steht auch in jeder Meldung über eine fehlende Verbindung auf 465
            1 === preg_match('/TLS required|STARTTLS|certificate|SSL operation|crypto|handshake/i', $meldung) => PostfachFehlergrund::NichtVerschluesselt,
            default => PostfachFehlergrund::NichtErreichbar,
        };
    }
}

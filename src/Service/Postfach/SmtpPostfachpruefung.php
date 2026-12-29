<?php

declare(strict_types=1);

namespace App\Service\Postfach;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;

/**
 * Testmail über den Mailserver des Jobsuchenden (#301), mit Symfonys SMTP-Transport, aber abgesichert:
 *
 * - verbunden wird genau mit der geprüften öffentlichen IP (kein zweites DNS, kein DNS-Rebinding); das Zertifikat wird
 *   gegen den Servernamen geprüft (`peer_name`), ein falsches oder selbst signiertes bricht ab;
 * - Port 465 spricht TLS von Anfang an, auf 587 ist STARTTLS Pflicht (`requireTls`): Unverschlüsselt geht nichts
 *   raus, auch nicht die Anmeldung;
 * - angemeldet wird nur mit LOGIN oder PLAIN, also über die verschlüsselte Verbindung, mit der Adresse als Benutzername;
 *   ohne gelungene Anmeldung geht keine Mail raus: Bietet der Server nach TLS kein AUTH an, würde Symfony unangemeldet
 *   schicken; das fängt MitgezaehlteAnmeldung ab (AnmeldungAbgelehnt);
 * - ohne Logger und ohne Event-Dispatcher: Das Gespräch mit dem Server (darin steht das App-Passwort in base64) und
 *   seine Meldungen landen nirgends; nach außen geht nur der Grund (PostfachFehlergrund).
 */
#[AsAlias(Postfachpruefung::class)]
final readonly class SmtpPostfachpruefung implements Postfachpruefung
{
    public const float ZEITLIMIT_SEKUNDEN = 10.0;

    /**
     * @param string|null $zertifizierungsstellen PEM-Datei mit den vertrauten Zertifizierungsstellen; null heißt die des
     *                                            Systems. Nur Tests geben eine eigene an, für ihren Mailserver-Ersatz mit TLS.
     */
    public function __construct(private ?string $zertifizierungsstellen = null)
    {
    }

    public function testmailSchicken(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip): void
    {
        $this->testmailUeber($angaben, $passwort, $ip, $angaben->port);
    }

    /**
     * Wie testmailSchicken(), aber über einen anderen Port als den der Angaben; ob TLS von Anfang an oder STARTTLS,
     * richtet sich weiter nach den Angaben. Nur für Tests gegen einen Mailserver-Ersatz auf einem freien Port.
     *
     * @throws PostfachPruefungGescheitert
     */
    public function testmailUeber(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip, int $port): void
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
        ] + (null === $this->zertifizierungsstellen ? [] : ['cafile' => $this->zertifizierungsstellen])]);

        try {
            $transport->start();
        } catch (TransportExceptionInterface $e) {
            throw new PostfachPruefungGescheitert(self::grundBeimVerbinden($e));
        }

        try {
            if ([] === array_filter($anmeldungen, static fn (MitgezaehlteAnmeldung $a): bool => $a->istAngemeldet())) {
                // Der Server hat nach TLS kein AUTH angeboten: Eine angenommene Mail bewiese nichts über das App-Passwort
                throw new PostfachPruefungGescheitert(PostfachFehlergrund::AnmeldungAbgelehnt);
            }
            $transport->send(self::testmail($angaben->adresse));
        } catch (TransportExceptionInterface) {
            throw new PostfachPruefungGescheitert(PostfachFehlergrund::MailAbgelehnt);
        } finally {
            try {
                $transport->stop();
            } catch (TransportExceptionInterface) {
                // Die Testmail ist schon raus oder gescheitert; ein Fehler beim QUIT ändert daran nichts
            }
        }
    }

    public static function testmail(string $adresse): Email
    {
        return (new Email())
            ->from($adresse)
            ->to($adresse)
            ->subject('Testmail vom Jobfinder')
            ->text("Diese Mail hat der Jobfinder über dein eigenes Postfach verschickt, um den Zugang zu prüfen.\n\nKommt sie an, ist das Postfach im Jobfinder gespeichert. Du musst nichts weiter tun.\n");
    }

    /**
     * Ordnet Fehler beim Verbinden, beim TLS und bei der Anmeldung ein, nur nach der Art der Meldung von Symfony.
     */
    private static function grundBeimVerbinden(TransportExceptionInterface $e): PostfachFehlergrund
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

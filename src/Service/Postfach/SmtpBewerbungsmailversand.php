<?php

declare(strict_types=1);

namespace App\Service\Postfach;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;

/**
 * Versand einer Bewerbung über den Mailserver des Jobsuchenden (#303), abgesichert wie die Testmail (SmtpVerbindung):
 * nur verschlüsselt, nur zur geprüften IP, nur nach gelungener Anmeldung, ohne Logger.
 *
 * Scheitert Verbinden, TLS oder Anmeldung, hat der Server die Mail nicht bekommen (`vielleichtAngekommen` false).
 * Scheitert erst das Übergeben der Mail, ist unklar, ob sie ankam; dann wiederholt der Versand sie sofort einmal (vom PO
 * am 30.12.2026 entschieden, ändert Festlegung 4 insoweit), danach nicht mehr. Lässt sich die Empfängeradresse gar nicht übergeben (Umlaute im Lokalteil ohne SMTPUTF8; Symfony prüft das vor MAIL FROM),
 * ging sicher nichts raus (BewerbungsadresseAbgelehnt).
 */
#[AsAlias(Bewerbungsmailversand::class)]
final readonly class SmtpBewerbungsmailversand implements Bewerbungsmailversand
{
    /**
     * @param string|null $zertifizierungsstellen PEM-Datei mit den vertrauten Zertifizierungsstellen; null heißt die des
     *                                            Systems. Nur Tests geben eine eigene an, für ihren Mailserver-Ersatz mit TLS.
     */
    public function __construct(private ?string $zertifizierungsstellen = null)
    {
    }

    public function verschicken(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip, Email $mail): void
    {
        $this->verschickenUeber($angaben, $passwort, $ip, $angaben->port, $mail);
    }

    /**
     * Wie verschicken(), aber über einen anderen Port als den der Angaben. Nur für Tests gegen einen Mailserver-Ersatz.
     *
     * @throws BewerbungsmailGescheitert
     * @throws BewerbungsadresseAbgelehnt
     */
    public function verschickenUeber(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip, int $port, Email $mail): void
    {
        [$transport, $anmeldungen] = SmtpVerbindung::aufbauen($angaben, $passwort, $ip, $port, $this->zertifizierungsstellen);

        try {
            $transport->start();
        } catch (TransportExceptionInterface $e) {
            throw new BewerbungsmailGescheitert(SmtpVerbindung::grundBeimVerbinden($e), false);
        }

        try {
            if (!SmtpVerbindung::istAngemeldet($anmeldungen)) {
                // Ohne Anmeldung geht nichts raus, auch wenn der Server die Mail annähme
                throw new BewerbungsmailGescheitert(PostfachFehlergrund::AnmeldungAbgelehnt, false);
            }
            try {
                $transport->send($mail);
            } catch (InvalidArgumentException $e) {
                // Wirft Symfony vor dem ersten Befehl zur Mail (MAIL FROM): Der Server hat nichts bekommen
                throw new BewerbungsadresseAbgelehnt($e);
            } catch (TransportExceptionInterface) {
                throw new BewerbungsmailGescheitert(PostfachFehlergrund::MailAbgelehnt, true);
            }
        } finally {
            SmtpVerbindung::beenden($transport);
        }
    }
}

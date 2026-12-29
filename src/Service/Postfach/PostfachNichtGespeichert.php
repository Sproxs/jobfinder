<?php

declare(strict_types=1);

namespace App\Service\Postfach;

/**
 * Das Postfach wurde nicht gespeichert; die Meldung ist für die Seite gedacht. Sie nennt nie das App-Passwort und
 * keine Antwort des Mailservers (die kann den Benutzernamen enthalten).
 */
final class PostfachNichtGespeichert extends \RuntimeException
{
    public static function ungueltigeAdresse(): self
    {
        return new self('Bitte eine gültige E-Mail-Adresse angeben. Nichts gespeichert.');
    }

    public static function ungueltigerServer(): self
    {
        return new self('Der Server ist ein Name wie smtp.gmail.com, keine IP-Adresse. Nichts gespeichert.');
    }

    public static function ungueltigerPort(): self
    {
        return new self(\sprintf('Der Port ist %d (verschlüsselt von Anfang an) oder %d (STARTTLS). Nichts gespeichert.', PostfachAngaben::PORT_TLS, PostfachAngaben::PORT_STARTTLS));
    }

    public static function passwortLeer(): self
    {
        return new self('Bitte das App-Passwort eingeben. Nichts gespeichert.');
    }

    public static function passwortUngueltig(): self
    {
        return new self('Das App-Passwort enthält Zeichen, die kein Mailserver annimmt, oder ist zu lang. Nichts gespeichert.');
    }

    public static function ohneServerSchluessel(): self
    {
        return new self('Auf diesem Server lässt sich kein Postfach speichern, weil der Schlüssel für die Verschlüsselung fehlt (LLM_KEY_SCHLUESSEL). Nichts gespeichert.');
    }

    public static function zuVielePruefungen(\DateTimeImmutable $ab): self
    {
        return new self(\sprintf(
            'Höchstens %d Testmails pro Stunde. Die nächste geht ab %s Uhr. Nichts gespeichert.',
            Postfachhinterlegung::PRUEFUNGEN_PRO_STUNDE,
            $ab->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('H:i'),
        ));
    }

    public static function serverNichtGefunden(): self
    {
        return new self('Den Server gibt es nicht. Bitte den Namen prüfen. Nichts gespeichert.');
    }

    public static function serverNichtOeffentlich(): self
    {
        return new self('Der Server liegt nicht im öffentlichen Internet. Erlaubt sind nur öffentliche Mailserver. Nichts gespeichert.');
    }

    public static function pruefungGescheitert(PostfachFehlergrund $grund): self
    {
        return new self(match ($grund) {
            PostfachFehlergrund::AnmeldungAbgelehnt => 'Der Mailserver hat die Anmeldung abgelehnt oder bietet keine an. Bitte Adresse, App-Passwort und Server prüfen. Nichts gespeichert.',
            PostfachFehlergrund::NichtVerschluesselt => 'Der Mailserver bietet keine verschlüsselte Verbindung an, oder sein Zertifikat passt nicht zum Namen. Nichts gespeichert.',
            PostfachFehlergrund::NichtErreichbar => 'Der Mailserver ist unter diesem Namen und Port nicht erreichbar. Bitte Server und Port prüfen. Nichts gespeichert.',
            PostfachFehlergrund::MailAbgelehnt => 'Die Anmeldung hat geklappt, aber der Mailserver hat die Testmail nicht angenommen. Nichts gespeichert.',
        });
    }
}

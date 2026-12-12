<?php

declare(strict_types=1);

namespace App\Tests;

use App\Message\PasswortMailSenden;
use App\MessageHandler\PasswortMailSendenMessageHandler;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Mime\Email;

/**
 * Spielt den Worker für die Mails „Passwort zurücksetzen“: verarbeitet die Messages `PasswortMailSenden`, die im
 * Transport `async` warten. Erst dabei entstehen Token und Mail; die Mails stehen danach in getMailerMessages().
 */
trait PasswortMailsVerschicken
{
    /**
     * @return int Zahl der verarbeiteten Messages
     */
    protected function passwortMailsVerschicken(): int
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $handler = self::getContainer()->get(PasswortMailSendenMessageHandler::class);

        // all() statt get(): Mit PostgreSQL wartet get() nach einem leeren Abruf auf eine Benachrichtigung.
        $anzahl = 0;
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof PasswortMailSenden) {
                $handler($nachricht);
                $async->ack($umschlag);
                ++$anzahl;
            }
        }

        return $anzahl;
    }

    /**
     * Lässt den Worker die wartenden Mails verschicken und liefert das Token aus dem Link der zuletzt verschickten.
     */
    protected function tokenAusPasswortMail(): string
    {
        $this->passwortMailsVerschicken();
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(Email::class, $mail);
        if (1 !== preg_match('#http://localhost:8080/passwort-zuruecksetzen/([A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer)) {
            self::fail('Kein Link zum Zurücksetzen in der Mail.');
        }

        return $treffer[1];
    }
}

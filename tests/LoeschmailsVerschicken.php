<?php

declare(strict_types=1);

namespace App\Tests;

use App\Message\LoeschmailSenden;
use App\MessageHandler\LoeschmailSendenMessageHandler;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Mime\Email;

/**
 * Spielt den Worker für die Mails zum Löschantrag (#139): verarbeitet die Messages `LoeschmailSenden`, die im
 * Transport `async` warten. Erst dabei entstehen Token und Mail; die Mails stehen danach in getMailerMessages().
 */
trait LoeschmailsVerschicken
{
    /**
     * @return int Zahl der verarbeiteten Messages
     */
    protected function loeschmailsVerschicken(): int
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $handler = self::getContainer()->get(LoeschmailSendenMessageHandler::class);

        // all() statt get(): Mit PostgreSQL wartet get() nach einem leeren Abruf auf eine Benachrichtigung.
        $anzahl = 0;
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof LoeschmailSenden) {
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
    protected function tokenAusLoeschmail(): string
    {
        $this->loeschmailsVerschicken();
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(Email::class, $mail);
        if (1 !== preg_match('#http://localhost:8080/konto-loeschung-abbrechen/([A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer)) {
            self::fail('Kein Link „Löschung abbrechen“ in der Mail.');
        }

        return $treffer[1];
    }
}

<?php

declare(strict_types=1);

namespace App\Tests;

use App\Message\BestaetigungsmailSenden;
use App\MessageHandler\BestaetigungsmailSendenMessageHandler;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Spielt den Worker für Bestätigungsmails: verarbeitet die Messages `BestaetigungsmailSenden`, die im Transport
 * `async` warten. Erst dabei entstehen Token und Mail; die Mails stehen danach in getMailerMessages().
 */
trait BestaetigungsmailsVerschicken
{
    /**
     * @return int Zahl der verarbeiteten Messages
     */
    protected function bestaetigungsmailsVerschicken(): int
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $handler = self::getContainer()->get(BestaetigungsmailSendenMessageHandler::class);

        // all() statt get(): Mit PostgreSQL wartet get() nach einem leeren Abruf auf eine Benachrichtigung.
        // Andere Messages bleiben unberührt im Transport.
        $anzahl = 0;
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof BestaetigungsmailSenden) {
                $handler($nachricht);
                $async->ack($umschlag);
                ++$anzahl;
            }
        }

        return $anzahl;
    }

    /**
     * Lässt den Worker die wartenden Bestätigungsmails verschicken und prüft, wie viele Mails seit dem Start des
     * Kernels (im WebTestCase: seit der letzten Anfrage) verschickt wurden. Keine davon lag im Transport.
     */
    protected function assertBestaetigungsmails(int $anzahl): void
    {
        $this->bestaetigungsmailsVerschicken();

        self::assertEmailCount($anzahl);
        self::assertQueuedEmailCount(0);
    }
}

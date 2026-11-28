<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Liest die Messages, die im Transport `async` warten, ohne sie zu verarbeiten.
 */
trait AsyncNachrichten
{
    /**
     * @template T of object
     *
     * @param class-string<T> $klasse
     *
     * @return list<T> in keiner festen Reihenfolge
     */
    protected function asyncNachrichten(string $klasse): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);

        $nachrichten = [];
        foreach ($async->all() as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof $klasse) {
                $nachrichten[] = $nachricht;
            }
        }

        return $nachrichten;
    }
}

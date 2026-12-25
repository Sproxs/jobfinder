<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Hält an der Message TagesmailSenden fest, dass der Mailserver die Tagesmail in einem Versuch angenommen hat, auch
 * wenn danach das Vermerken scheiterte (#269). Der Stempel reist mit den Wiederholungen und in den Failure-Transport,
 * so zählt das Konto als verschickt, selbst wenn ein späterer Versuch an etwas anderem scheitert.
 */
final readonly class TagesmailAngenommenStamp implements StampInterface
{
    public function __construct(
        public \DateTimeImmutable $am,
    ) {
    }
}

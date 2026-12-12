<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Mail zum Löschantrag mit dem Link „Löschung abbrechen“ verschicken (#139, Konzept § 4.1). Wie bei der
 * Bestätigungsmail trägt die Message nur die ID des Links: Das Token entsteht erst im Worker und steht so nie im
 * Transport, auch nicht nach gescheitertem Versand im Failure-Transport.
 */
final readonly class LoeschmailSenden
{
    public function __construct(
        public int $kontoLinkId,
    ) {
    }
}

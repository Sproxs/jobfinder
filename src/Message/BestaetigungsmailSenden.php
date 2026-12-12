<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Bestätigungsmail für einen Bestätigungslink verschicken (#137, Konzept § 4.1). Die Message trägt nur die ID
 * des Links: Das Token entsteht erst im Worker und steht so nie im Transport, auch nicht nach gescheitertem
 * Versand im Failure-Transport.
 */
final readonly class BestaetigungsmailSenden
{
    public function __construct(
        public int $kontoLinkId,
    ) {
    }
}

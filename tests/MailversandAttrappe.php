<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Konto\Mailversand;

/**
 * Mailversand mit festem Zustand, unabhängig von `MAILER_DSN` der Testumgebung (dort `null://null`). In den Tests
 * gilt er als eingerichtet; die Mails fängt der Mailer der Testumgebung ab (getMailerMessages()).
 */
final readonly class MailversandAttrappe implements Mailversand
{
    public function __construct(private bool $eingerichtet = true)
    {
    }

    public function istEingerichtet(): bool
    {
        return $this->eingerichtet;
    }
}

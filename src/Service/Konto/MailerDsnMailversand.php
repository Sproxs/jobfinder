<?php

declare(strict_types=1);

namespace App\Service\Konto;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Liest an `MAILER_DSN` ab, ob der Mailversand eingerichtet ist: Der null-Transport (Platzhalter `null://null` aus
 * `.env`) verschickt nichts, jeder andere Transport gilt als eingerichtet. Ob der Mailserver die Mail annimmt, prüft
 * das nicht; scheitert der Versand, wiederholt ihn der Worker.
 */
final readonly class MailerDsnMailversand implements Mailversand
{
    public function __construct(
        #[Autowire('%env(MAILER_DSN)%')]
        #[\SensitiveParameter]
        private string $dsn,
    ) {
    }

    public function istEingerichtet(): bool
    {
        $dsn = strtolower(trim($this->dsn));

        return '' !== $dsn && !str_starts_with($dsn, 'null://');
    }
}

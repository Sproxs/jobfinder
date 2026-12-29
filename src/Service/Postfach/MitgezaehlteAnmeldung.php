<?php

declare(strict_types=1);

namespace App\Service\Postfach;

use Symfony\Component\Mailer\Transport\Smtp\Auth\AuthenticatorInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * Hält fest, ob die Anmeldung am Mailserver gelungen ist (#301). Symfonys EsmtpTransport meldet sich nur an, wenn der
 * Server AUTH anbietet, und schickt sonst unangemeldet; SmtpPostfachpruefung fragt deshalb nach dem Verbinden hier
 * nach, statt sich darauf zu verlassen.
 */
final class MitgezaehlteAnmeldung implements AuthenticatorInterface
{
    private bool $angemeldet = false;

    public function __construct(private readonly AuthenticatorInterface $verfahren)
    {
    }

    public function authenticate(EsmtpTransport $client): void
    {
        $this->verfahren->authenticate($client);
        $this->angemeldet = true;
    }

    public function getAuthKeyword(): string
    {
        return $this->verfahren->getAuthKeyword();
    }

    public function istAngemeldet(): bool
    {
        return $this->angemeldet;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Konto;

/**
 * Ergebnis von „Zulassen“ oder „Ablehnen“ (#198): für wen, und ob eine Mail an den Jobsuchenden rausging.
 */
final readonly class ZulassungErgebnis
{
    public function __construct(
        public string $email,
        public bool $mailVerschickt,
    ) {
    }
}

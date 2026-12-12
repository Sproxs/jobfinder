<?php

declare(strict_types=1);

namespace App\Service\Konto;

/**
 * Ob der Jobfinder Mails verschicken kann. Ohne eingerichteten Mailversand nimmt er keinen Löschantrag an, denn der
 * Link „Löschung abbrechen“ käme nie an (#139, Entscheidung des PO vom 12.12.2026).
 */
interface Mailversand
{
    public function istEingerichtet(): bool;
}

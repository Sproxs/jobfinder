<?php

declare(strict_types=1);

namespace App\Service\Konto;

/**
 * Ohne eingerichteten Mailversand nimmt der Jobfinder keinen Löschantrag an (#139, Entscheidung des PO vom
 * 12.12.2026): Die Mail mit dem Link „Löschung abbrechen“ käme nie an, und in der Löschfrist ließe sich die Löschung
 * nicht mehr aufhalten.
 */
final class MailversandFehlt extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Der Mailversand ist auf diesem Jobfinder nicht eingerichtet. Ohne die Mail mit dem Link „Löschung abbrechen“ kannst du dein Konto deshalb gerade nicht löschen. Bitte wende dich an den Admin. Nichts geändert.');
    }
}

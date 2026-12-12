<?php

declare(strict_types=1);

namespace App\Service\Konto;

/**
 * Der letzte Admin kann sein Konto nicht löschen (Konzept § 4.1): Sonst gäbe es niemanden mehr für die Statusseite
 * und den Schalter „Registrierung offen/zu“.
 */
final class LetzterAdmin extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Du bist der einzige Admin dieses Jobfinders und kannst dein Konto deshalb nicht löschen.');
    }
}

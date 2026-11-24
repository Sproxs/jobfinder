<?php

declare(strict_types=1);

namespace App\Service;

final class EmailBereitsRegistriert extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Mit dieser E-Mail-Adresse ist schon jemand registriert.');
    }
}

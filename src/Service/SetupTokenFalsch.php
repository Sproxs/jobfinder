<?php

declare(strict_types=1);

namespace App\Service;

final class SetupTokenFalsch extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Das Setup-Token stimmt nicht.');
    }
}

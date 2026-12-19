<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

final class AdzunaZugangFehlt extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('ADZUNA_APP_ID und ADZUNA_APP_KEY sind nicht gesetzt; sie gehören per bin/wizard-server.sh in .env.local.');
    }
}

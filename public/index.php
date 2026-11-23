<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): Kernel {
    $environment = $context['APP_ENV'] ?? null;
    if (!is_string($environment)) {
        throw new LogicException('APP_ENV ist nicht gesetzt.');
    }

    return new Kernel($environment, (bool) ($context['APP_DEBUG'] ?? false));
};

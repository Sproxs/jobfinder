<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Nur für Tests: scheitert bei jedem Versuch und zählt die Versuche.
 */
#[AsMessageHandler]
final class ScheiterndeTestMessageHandler
{
    public static int $versuche = 0;

    public function __invoke(ScheiterndeTestMessage $message): void
    {
        ++self::$versuche;

        throw new \RuntimeException('Absichtlich gescheitert');
    }
}

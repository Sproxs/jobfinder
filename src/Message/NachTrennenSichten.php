<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Sichten nach dem Trennen (Konzept § 4.4 Punkt 3): die alte Stelle nach den Regeln fürs neue Sichten, die neue
 * Stelle wie eine neu angelegte. Eine wiederholte Zustellung ändert nichts mehr.
 */
final readonly class NachTrennenSichten
{
    public function __construct(
        public int $alteStelleId,
        public int $neueStelleId,
    ) {
    }
}

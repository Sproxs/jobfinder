<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Die Namensauflösung für „Stelle per URL“ hat ihr Zeitlimit überschritten und wurde abgebrochen.
 */
final class NamensaufloesungZeitUeberschritten extends \RuntimeException
{
    public function __construct(string $host, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf('Die Namensauflösung von „%s“ hat zu lange gedauert.', $host), 0, $previous);
    }
}

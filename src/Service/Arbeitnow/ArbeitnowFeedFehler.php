<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

/**
 * Eine Seite des Arbeitnow-Feeds ließ sich nicht abrufen oder lesen. Der Lauf bricht das Blättern ab; die bis dahin
 * gelesenen Anzeigen bleiben (Konzept § 4.3).
 */
final class ArbeitnowFeedFehler extends \RuntimeException
{
}

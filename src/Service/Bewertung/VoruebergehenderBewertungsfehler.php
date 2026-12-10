<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

/**
 * Ein Treffer ließ sich wegen eines vorübergehenden Fehlers des Anbieters (keine Verbindung, Ratenlimit,
 * Serverfehler) nicht bewerten. Der Handler wirft sie, damit der Messenger die Message wiederholt (3×, danach
 * Failure-Transport); alle anderen Fehler wiederholt er nicht.
 */
final class VoruebergehenderBewertungsfehler extends \RuntimeException
{
}

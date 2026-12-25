<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Das Alert-Postfach ist nicht erreichbar oder lehnt eine Aktion ab. Die Meldung nennt weder Zugangsdaten noch
 * Adressen oder Mailinhalte, sie darf ins Log und in den QuellenLauf.
 */
final class PostfachNichtErreichbar extends \RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

/**
 * Start-Adresse oder Start-Token wurden nicht gespeichert (#322); die Meldung ist für den Jobsuchenden.
 */
final class AboStartNichtGespeichert extends \RuntimeException
{
}

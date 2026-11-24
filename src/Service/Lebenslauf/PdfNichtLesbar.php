<?php

declare(strict_types=1);

namespace App\Service\Lebenslauf;

/**
 * Das PDF ließ sich nicht öffnen: beschädigt, verschlüsselt oder in einem Aufbau, den der Parser nicht kennt.
 */
final class PdfNichtLesbar extends \RuntimeException
{
    public function __construct(\Throwable $ursache)
    {
        parent::__construct('Das PDF konnte nicht gelesen werden: '.$ursache->getMessage(), previous: $ursache);
    }
}

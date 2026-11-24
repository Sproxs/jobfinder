<?php

declare(strict_types=1);

namespace App\Service\Lebenslauf;

/**
 * Das PDF ist lesbar, enthält aber keinen Text, z. B. weil es eingescannt ist.
 */
final class PdfOhneText extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Das PDF enthält keinen auslesbaren Text.');
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * qpdf kann eines oder mehrere PDFs nicht lesen, etwa weil sie beschädigt oder mit einem Passwort geschützt sind.
 */
final class PdfNichtLesbar extends \RuntimeException
{
    /**
     * @param list<int> $positionen die nicht lesbaren PDFs als Position in der übergebenen Liste, ab 0
     */
    public function __construct(public readonly array $positionen, string $meldung)
    {
        parent::__construct($meldung);
    }
}

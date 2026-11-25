<?php

declare(strict_types=1);

namespace App\Service\Ba;

/**
 * Eine BA-Anzeige ohne Referenznummer, Firma oder Titel lässt sich nicht normalisieren.
 */
final class UnbrauchbareBaAnzeige extends \RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

/**
 * Eine Arbeitnow-Anzeige, die nicht übernommen wird: ohne `slug`, Firma oder Titel, oder ohne Ort und nicht remote
 * (Konzept § 4.3, ADR 0003). Der QuellenLauf zählt sie als übersprungen.
 */
final class UnbrauchbareArbeitnowAnzeige extends \RuntimeException
{
}

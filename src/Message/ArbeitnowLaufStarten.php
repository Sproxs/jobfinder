<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Arbeitnow-Lauf (Konzept § 3 Schritte 1–3, § 4.3): vom Scheduler 2× täglich angestoßen oder per `app:arbeitnow:lauf`.
 * Legt den QuellenLauf an und schickt ArbeitnowAnzeigenAbrufen.
 */
final readonly class ArbeitnowLaufStarten
{
}

<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Regulärer BA-Lauf (Konzept § 3 Schritte 1–3, § 4.3), vom Scheduler alle BA_LAUF_INTERVALL angestoßen
 * oder per `app:ba:lauf`. Baut die Abfragen und schickt pro Abfrage eine BaAbfrageSuchen.
 */
final readonly class BaLaufStarten
{
}

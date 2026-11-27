<?php

declare(strict_types=1);

namespace App\Message;

use App\Entity\QuellenLaufArt;

/**
 * BA-Lauf (Konzept § 3 Schritte 1–3, § 4.3): regulär vom Scheduler alle BA_LAUF_INTERVALL angestoßen
 * oder per `app:ba:lauf`, als Voll-Abgleich wöchentlich (BA_VOLL_ABGLEICH_ZEITPLAN) oder per
 * `app:ba:voll-abgleich`. Baut die Abfragen und schickt pro Abfrage eine BaAbfrageSuchen.
 */
final readonly class BaLaufStarten
{
    public function __construct(
        public QuellenLaufArt $art = QuellenLaufArt::Regulaer,
    ) {
    }
}

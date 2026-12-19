<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\VorschlagZumTrennen;

/**
 * Was die Detailansicht eines Treffers zu den Vorschlägen zum Trennen zeigt (#234).
 */
final readonly class VorschlaegeAmTreffer
{
    /**
     * @param array<int, VorschlagZumTrennen> $nachAnzeige  die Vorschläge des Jobsuchenden zu Anzeigen, die an der
     *                                                      Stelle hängen, nach ID der Anzeige
     * @param list<VorschlagZumTrennen>       $abgetrennt   seine Vorschläge, nach denen ein Admin die Anzeige von dieser
     *                                                      Stelle abgetrennt hat
     * @param list<int>                       $vorschlagbar IDs der Anzeigen, an denen er „Ist eigene Stelle?“ sieht
     */
    public function __construct(
        public array $nachAnzeige = [],
        public array $abgetrennt = [],
        public array $vorschlagbar = [],
    ) {
    }
}

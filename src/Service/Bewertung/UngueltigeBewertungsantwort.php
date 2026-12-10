<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

/**
 * Die Antwort des LLM auf eine Bewertung passt nicht zu den Regeln aus Konzept § 4.6; die Meldung nennt das Feld.
 * Aus einer solchen Antwort entsteht keine Bewertung.
 */
final class UngueltigeBewertungsantwort extends \RuntimeException
{
}

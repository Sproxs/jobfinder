<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Die Antwort des LLM auf „Vorausfüllen“ passt nicht zum Schema (fehlende oder unbekannte Felder, falsche Typen).
 */
final class UngueltigeVorausfuellantwort extends \RuntimeException
{
}

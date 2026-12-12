<?php

declare(strict_types=1);

namespace App\Service\Kandidatenprofil;

/**
 * Ein gespeicherter Lebenslauf oder gespeicherte Prioritäten lassen sich nicht entschlüsseln: Der Server-Schlüssel
 * LLM_KEY_SCHLUESSEL fehlt, ist ein anderer als beim Speichern, oder der Wert ist verfälscht. Die Meldung enthält
 * nie den Wert.
 */
final class KandidatenprofilNichtEntschluesselbar extends \RuntimeException
{
}

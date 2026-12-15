<?php

declare(strict_types=1);

namespace App\Service\Ansprechpartner;

/**
 * Ein gespeicherter Ansprechpartner lässt sich nicht entschlüsseln: Der Server-Schlüssel LLM_KEY_SCHLUESSEL fehlt, ist
 * ein anderer als beim Speichern, oder ein Wert ist verfälscht. Die Meldung enthält nie Angaben des Ansprechpartners.
 */
final class AnsprechpartnerNichtEntschluesselbar extends \RuntimeException
{
}

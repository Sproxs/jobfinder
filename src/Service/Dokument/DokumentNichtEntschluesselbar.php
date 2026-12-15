<?php

declare(strict_types=1);

namespace App\Service\Dokument;

/**
 * Ein gespeichertes Dokument lässt sich nicht entschlüsseln: Der Server-Schlüssel LLM_KEY_SCHLUESSEL fehlt, ist ein
 * anderer als beim Hochladen, oder der Wert ist verfälscht. Die Meldung enthält nie Inhalt oder Namen.
 */
final class DokumentNichtEntschluesselbar extends \RuntimeException
{
}

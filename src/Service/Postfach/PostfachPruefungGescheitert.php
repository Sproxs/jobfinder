<?php

declare(strict_types=1);

namespace App\Service\Postfach;

/**
 * Die Testmail ging nicht raus. Die Meldung nennt nur den Grund, nie das App-Passwort oder die Antwort des Servers.
 */
final class PostfachPruefungGescheitert extends \RuntimeException
{
    public function __construct(public readonly PostfachFehlergrund $grund)
    {
        parent::__construct('Testmail an das eigene Postfach gescheitert: '.$grund->value);
    }
}

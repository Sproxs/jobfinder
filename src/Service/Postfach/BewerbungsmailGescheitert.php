<?php

declare(strict_types=1);

namespace App\Service\Postfach;

/**
 * Die Bewerbung ging nicht (sicher) raus. `vielleichtAngekommen` sagt, ob der Mailserver die Mail schon bekommen haben
 * kann: Scheitert erst das Übergeben der Mail, ist das unklar. Dann wird sie sofort einmal wiederholt (vom PO am
 * 30.12.2026 entschieden, ändert Festlegung 4 insoweit); scheitert auch die Wiederholung, wird sie nicht mehr wiederholt.
 * Die Meldung nennt nur den Grund, nie das App-Passwort oder die Antwort des Servers.
 */
final class BewerbungsmailGescheitert extends \RuntimeException
{
    public function __construct(public readonly PostfachFehlergrund $grund, public readonly bool $vielleichtAngekommen)
    {
        parent::__construct('Bewerbung über das eigene Postfach gescheitert: '.$grund->value.($vielleichtAngekommen ? ' (vielleicht angekommen)' : ''));
    }
}

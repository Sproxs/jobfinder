<?php

declare(strict_types=1);

namespace App\Service\Postfach;

/**
 * Die Empfängeradresse lässt sich dem Mailserver nicht übergeben, bevor etwas rausging (etwa Umlaute im Lokalteil, und
 * der Server kennt kein SMTPUTF8, #303). Sicher ist nichts angekommen; ein neuer Versuch an dieselbe Adresse scheitert
 * wieder. Die Meldung nennt die Adresse nicht.
 */
final class BewerbungsadresseAbgelehnt extends \RuntimeException
{
    public function __construct(?\Throwable $vorher = null)
    {
        parent::__construct('Die Empfängeradresse lässt sich dem Mailserver nicht übergeben.', 0, $vorher);
    }
}

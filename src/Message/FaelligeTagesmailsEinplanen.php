<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Stündliche Prüfung der Tagesmail (Konzept § 4.8, #260): Der Scheduler reicht sie zur vollen Stunde an den Worker
 * weiter, der für jedes fällige Konto eine eigene Message TagesmailSenden einstellt (Tagesmailversand::faelligeEinplanen()).
 */
final readonly class FaelligeTagesmailsEinplanen
{
}

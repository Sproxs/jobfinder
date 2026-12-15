<?php

declare(strict_types=1);

namespace App\Service\Dokument;

/**
 * Ein Dokument wird nicht gespeichert: falscher Dateityp oder über den Grenzen je Datei oder Konto. Die Meldung ist
 * für den Jobsuchenden bestimmt.
 */
final class DokumentAbgelehnt extends \RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Ein Bild lässt sich nicht als PDF-Seite einbetten: beschädigt oder in einer Form, die die Mappe nicht kennt (etwa ein
 * PNG mit Zeilensprung). Die Meldung ist für den Jobsuchenden bestimmt.
 */
final class BildNichtLesbar extends \RuntimeException
{
}

<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Ein Bild lässt sich nicht als PDF-Seite einbetten: beschädigt, unvollständig oder entpackt über 128 MB groß. Die Meldung ist für den Jobsuchenden bestimmt.
 */
final class BildNichtLesbar extends \RuntimeException
{
}

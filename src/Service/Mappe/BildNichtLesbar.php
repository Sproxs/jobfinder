<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Ein Bild lässt sich nicht als PDF-Seite einbetten: beschädigt, unvollständig oder bei einem PNG, das GD neu schreiben muss, über 50 Megapixel groß (darunter verkleinert die Mappe es, siehe BildAlsPdf). Die Meldung ist für den Jobsuchenden bestimmt.
 */
final class BildNichtLesbar extends \RuntimeException
{
}

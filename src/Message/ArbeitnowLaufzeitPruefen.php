<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Tägliche Prüfung der Laufzeit von Arbeitnow-Anzeigen (#232, Konzept § 4.3 „Verschwunden“): Der Scheduler reicht sie
 * an den Worker weiter. Eine Arbeitnow-Anzeige gilt ARBEITNOW_LAUFZEIT_TAGE nach ihrem ersten Erscheinen als
 * verschwunden; abgefragt wird Arbeitnow dafür nicht.
 */
final readonly class ArbeitnowLaufzeitPruefen
{
}

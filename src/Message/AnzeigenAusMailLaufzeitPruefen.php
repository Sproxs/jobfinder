<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Tägliche Prüfung der Laufzeit von Anzeigen aus Mails (#254, Konzept § 4.3 „Laufzeit“): Der Scheduler reicht sie an
 * den Worker weiter. Eine Anzeige aus einer Mail gilt ALERT_MAIL_LAUFZEIT_TAGE nach der letzten Mail, die sie nennt,
 * als verschwunden; ihre Stelle wird für den Empfänger neu gesichtet.
 */
final readonly class AnzeigenAusMailLaufzeitPruefen
{
}

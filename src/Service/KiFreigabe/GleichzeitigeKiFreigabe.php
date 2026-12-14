<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

/**
 * Zwei Admins wollten demselben Jobsuchenden gleichzeitig die KI freigeben (ADR 0008); der andere war schneller,
 * diese Freigabe ist nicht gespeichert und es ging keine Mail raus.
 */
final class GleichzeitigeKiFreigabe extends \RuntimeException
{
    public function __construct(?\Throwable $vorher = null)
    {
        parent::__construct('Gerade hat ein anderer Admin diesem Konto die KI freigegeben; deine Freigabe ist nicht gespeichert. Die Kontenliste zeigt jetzt, wer freigegeben hat.', 0, $vorher);
    }
}

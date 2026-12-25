<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use Psr\Log\AbstractLogger;

/**
 * Logger für Tests: sammelt jeden Eintrag als Text, Platzhalter ersetzt, mit dem Kontext als JSON dahinter.
 */
final class LogSammler extends AbstractLogger
{
    /** @var list<string> */
    public array $eintraege = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $text = (string) $message;
        foreach ($context as $schluessel => $wert) {
            $text = str_replace('{'.$schluessel.'}', \is_scalar($wert) ? (string) $wert : '', $text);
        }
        $this->eintraege[] = $text.' '.json_encode($context);
    }
}

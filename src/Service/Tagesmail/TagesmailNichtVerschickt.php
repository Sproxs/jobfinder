<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Der Mailserver hat die Tagesmail nicht angenommen (#260). Der Worker wiederholt die Message; nichts gilt als geprüft.
 *
 * Die Meldung nennt nur die ID des Kontos und die Meldung des Mailservers ohne E-Mail-Adressen; die ursprüngliche
 * Ausnahme hängt bewusst nicht an (kein `previous`), denn sie landet samt Protokoll des SMTP-Dialogs im Log und im
 * Failure-Transport.
 */
final class TagesmailNichtVerschickt extends \RuntimeException
{
    public function __construct(int $jobsuchenderId, \Throwable $grund)
    {
        parent::__construct(\sprintf(
            'Die Tagesmail für Konto %d wurde nicht verschickt (%s): %s',
            $jobsuchenderId,
            $grund::class,
            self::ohneAdressen($grund->getMessage()),
        ));
    }

    /**
     * Ersetzt alles, was wie eine E-Mail-Adresse aussieht, durch „[Adresse]“.
     */
    public static function ohneAdressen(string $text): string
    {
        return (string) preg_replace('/[^\s<>"\'(),;:\[\]]+@[^\s<>"\'(),;:\[\]]+/u', '[Adresse]', $text);
    }
}

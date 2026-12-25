<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Eine Mail im Alert-Postfach, bevor ihr Inhalt gelesen ist: Kennung im Postfach, Größe und Kopfzeilen.
 */
final readonly class PostfachEingang
{
    /**
     * @param int    $uid     Kennung der Mail im Postfach (IMAP-UID)
     * @param int    $groesse Größe der ganzen Mail in Byte
     * @param string $kopf    die Kopfzeilen der Mail, roh
     */
    public function __construct(
        public int $uid,
        public int $groesse,
        public string $kopf,
    ) {
    }
}

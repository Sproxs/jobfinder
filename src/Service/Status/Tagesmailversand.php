<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Versand der Tagesmails für die Statusseite (Konzept § 4.8, #269): nur Zahlen, keine Adressen, Namen oder Inhalte
 * (ADR 0007, E4). Probemails, Vorschauen und andere Mails zählen nicht mit.
 */
final readonly class Tagesmailversand
{
    public function __construct(
        /** Alle Konten mit eingeschalteter Tagesmail, auch unbestätigte, wartende und solche in der Löschfrist */
        public int $mitTagesmail = 0,
        /** Konten, deren Tagesmail der Mailserver heute (Europe/Berlin) angenommen hat */
        public int $heuteVerschickt = 0,
        /** Konten, deren Tagesmail heute auch nach allen Wiederholungen scheiterte und danach nicht mehr rausging */
        public int $heuteGescheitert = 0,
    ) {
    }
}

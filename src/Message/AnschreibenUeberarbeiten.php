<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ein Anschreiben per Anweisung überarbeiten (Konzept § 4.11, #216): geht an den Worker, wenn der Jobsuchende in der
 * Detailansicht „Ändere so: …“ ausfüllt und „Überarbeiten“ wählt.
 *
 * Trägt wie AnschreibenEntwerfen nur IDs und den Zeitpunkt der Anforderung, damit eine wiederholte Zustellung oder eine
 * überholte Anforderung nichts überarbeitet. Die Anweisung liegt verschlüsselt am Anschreiben, nicht in der Message
 * (Entscheidung des PO vom 17.12.2026): Die Message bleibt bis zur Verarbeitung in der Datenbank und eine gescheiterte
 * im Failure-Transport, der nicht mit dem Konto gelöscht wird.
 */
final readonly class AnschreibenUeberarbeiten
{
    public function __construct(
        public int $sichtungId,
        public \DateTimeImmutable $angefordertAm,
    ) {
    }
}

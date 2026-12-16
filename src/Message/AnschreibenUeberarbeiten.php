<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ein Anschreiben per Anweisung überarbeiten (Konzept § 4.11, #216): geht an den Worker, wenn der Jobsuchende in der
 * Detailansicht „Ändere so: …“ ausfüllt und „Überarbeiten“ wählt.
 *
 * Trägt wie AnschreibenEntwerfen den Zeitpunkt der Anforderung, damit eine wiederholte Zustellung oder eine überholte
 * Anforderung nichts überarbeitet. Die Anweisung steht nur verschlüsselt darin (Verfahren und Server-Schlüssel wie der
 * Text), denn die Message liegt bis zur Verarbeitung in der Datenbank und eine gescheiterte bleibt dort.
 */
final readonly class AnschreibenUeberarbeiten
{
    public function __construct(
        public int $sichtungId,
        public \DateTimeImmutable $angefordertAm,
        /** Die Anweisung, verschlüsselt */
        public string $anweisungVerschluesselt,
    ) {
    }
}

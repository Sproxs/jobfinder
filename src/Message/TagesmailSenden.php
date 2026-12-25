<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ein Durchlauf der Tagesmail für ein Konto (Konzept § 4.8, #260). Je Konto eine eigene Message, damit ein Fehler bei
 * einem Konto die anderen nicht aufhält. Sie trägt nur die ID des Kontos: Adresse und Inhalt der Mail entstehen erst
 * im Worker und stehen so nie im Transport, auch nicht nach gescheitertem Versand im Failure-Transport.
 */
final readonly class TagesmailSenden
{
    public function __construct(
        public int $jobsuchenderId,
    ) {
    }
}

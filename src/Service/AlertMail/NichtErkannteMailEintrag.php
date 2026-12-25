<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Eine nicht erkannte Mail, entschlüsselt für die Einstellungen ihres Jobsuchenden.
 */
final readonly class NichtErkannteMailEintrag
{
    /**
     * @param string|null $text           Text der Mail; null, wenn er nicht gelesen wurde
     * @param bool        $entschluesselt false, wenn sich die Angaben nicht entschlüsseln ließen; dann sind sie leer
     */
    public function __construct(
        public int $id,
        public string $absender,
        public string $betreff,
        public \DateTimeImmutable $empfangenAm,
        public ?string $text,
        public string $fehler,
        public bool $entschluesselt,
    ) {
    }
}

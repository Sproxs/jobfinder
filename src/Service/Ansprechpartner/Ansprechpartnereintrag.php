<?php

declare(strict_types=1);

namespace App\Service\Ansprechpartner;

/**
 * Ein Ansprechpartner zum Anzeigen, entschlüsselt (#213). Ist er nicht entschlüsselbar, sind alle Angaben null.
 */
final readonly class Ansprechpartnereintrag
{
    public function __construct(
        public int $id,
        public ?string $name,
        public ?string $rolle,
        public ?string $email,
        public ?string $telefon,
        /** Von der KI aus dem Anzeigentext übernommen (#331) */
        public bool $ausAnzeige = false,
    ) {
    }

    public function istEntschluesselbar(): bool
    {
        return null !== $this->name;
    }

    /**
     * `mailto:`-Link zur E-Mail-Adresse; null ohne Adresse.
     */
    public function emailLink(): ?string
    {
        return null === $this->email ? null : 'mailto:'.$this->email;
    }

    /**
     * `tel:`-Link zur Telefonnummer: nur Ziffern, mit führendem Plus, wenn die Nummer damit beginnt; null ohne Nummer.
     */
    public function telefonLink(): ?string
    {
        if (null === $this->telefon) {
            return null;
        }
        $ziffern = (string) preg_replace('/\D/', '', $this->telefon);
        if ('' === $ziffern) {
            return null;
        }

        return 'tel:'.(str_starts_with(ltrim($this->telefon), '+') ? '+' : '').$ziffern;
    }
}

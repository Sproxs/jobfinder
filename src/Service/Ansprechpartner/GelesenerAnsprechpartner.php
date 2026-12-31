<?php

declare(strict_types=1);

namespace App\Service\Ansprechpartner;

/**
 * Eine Person, die die KI beim Lesen des Anzeigentexts als Ansprechpartner genannt hat (#331, Konzept § 4.11, F11, F12),
 * im Klartext und schon geprüft (LlmTextwahl::auswerten()): Der Name steht wörtlich im Text, E-Mail und Telefon nur, wenn
 * auch sie dort stehen. Steht verschlüsselt mit der Textlesung an der Anzeige (Textlesungsablage) und wird zum
 * Ansprechpartner eines Treffers (AnsprechpartnerAusAnzeige).
 */
final readonly class GelesenerAnsprechpartner
{
    public function __construct(
        public string $name,
        public ?string $rolle = null,
        public ?string $email = null,
        public ?string $telefon = null,
    ) {
    }

    /**
     * @return array{name: string, rolle: ?string, email: ?string, telefon: ?string}
     */
    public function alsArray(): array
    {
        return ['name' => $this->name, 'rolle' => $this->rolle, 'email' => $this->email, 'telefon' => $this->telefon];
    }

    /**
     * Aus der gespeicherten Form (alsArray()); null, wenn sie nicht passt.
     */
    public static function ausArray(mixed $daten): ?self
    {
        if (!\is_array($daten) || !\is_string($daten['name'] ?? null) || '' === $daten['name']) {
            return null;
        }
        $felder = [];
        foreach (['rolle', 'email', 'telefon'] as $feld) {
            $wert = $daten[$feld] ?? null;
            if (null !== $wert && !\is_string($wert)) {
                return null;
            }
            $felder[] = $wert;
        }

        return new self($daten['name'], ...$felder);
    }
}

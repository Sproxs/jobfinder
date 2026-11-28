<?php

declare(strict_types=1);

namespace App\Service\Ba;

/**
 * Eine Abfrage an die BA-Jobsuche (v6), gebaut aus einem Keyword eines Suchprofils (Konzept § 4.3).
 *
 * Mit Ort (dem Wohnort) fragt sie im Umkreis ab, ohne Ort deutschlandweit („nur remote“ oder kein gefundener
 * Wohnort). Einen
 * Homeoffice-Filter gibt es nicht, weil `arbeitszeit=ho` bei der BA nichts mehr liefert (docs/quellen.md).
 */
final readonly class BaAbfrage
{
    /** `angebotsart=1`: nur Arbeit, keine Ausbildung, kein Praktikum */
    private const int ANGEBOTSART_ARBEIT = 1;

    public function __construct(
        public string $was,
        public ?string $wo,
        public ?int $umkreisKm,
        public bool $vermittlerAusschliessen,
    ) {
        if ('' === trim($was)) {
            throw new \InvalidArgumentException('Eine BA-Abfrage braucht ein Keyword.');
        }
        if ((null === $wo) !== (null === $umkreisKm)) {
            throw new \InvalidArgumentException('Ort und Umkreis gibt es in einer BA-Abfrage nur zusammen.');
        }
        if (null !== $wo && '' === trim($wo)) {
            throw new \InvalidArgumentException('Der Ort einer BA-Abfrage darf nicht leer sein.');
        }
        if (null !== $umkreisKm && $umkreisKm <= 0) {
            throw new \InvalidArgumentException('Der Umkreis einer BA-Abfrage muss größer als 0 km sein.');
        }
    }

    public static function deutschlandweit(string $was, bool $vermittlerAusschliessen): self
    {
        return new self($was, null, null, $vermittlerAusschliessen);
    }

    public function istDeutschlandweit(): bool
    {
        return null === $this->wo;
    }

    /**
     * Suchparameter ohne `page` und `size`.
     *
     * @param int|null $veroeffentlichtseit nur Anzeigen der letzten n Tage (regulärer Lauf); null = alle aktiven (Voll-Abgleich)
     *
     * @return array<string, string|int>
     */
    public function parameter(?int $veroeffentlichtseit = null): array
    {
        $parameter = ['was' => $this->was];
        if (null !== $this->wo && null !== $this->umkreisKm) {
            $parameter['wo'] = $this->wo;
            $parameter['umkreis'] = $this->umkreisKm;
        }
        $parameter['angebotsart'] = self::ANGEBOTSART_ARBEIT;
        if ($this->vermittlerAusschliessen) {
            $parameter['zeitarbeit'] = 'false';
            $parameter['pav'] = 'false';
        }
        if (null !== $veroeffentlichtseit) {
            if ($veroeffentlichtseit < 1) {
                throw new \InvalidArgumentException(\sprintf('veroeffentlichtseit muss mindestens 1 Tag sein, nicht %d.', $veroeffentlichtseit));
            }
            $parameter['veroeffentlichtseit'] = $veroeffentlichtseit;
        }

        return $parameter;
    }

    /**
     * Gleich für Abfragen, die bei der BA dasselbe liefern; Groß/Kleinschreibung von Keyword und Ort zählt nicht.
     */
    public function schluessel(): string
    {
        return implode("\n", [
            mb_strtolower($this->was),
            null === $this->wo ? '' : mb_strtolower($this->wo),
            (string) $this->umkreisKm,
            $this->vermittlerAusschliessen ? 'ohne-vermittler' : 'mit-vermittlern',
        ]);
    }

    /**
     * Lesbar für Quellenläufe und Logs, z. B. „PHP“ in München (25 km), ohne Vermittler.
     */
    public function bezeichnung(): string
    {
        $text = '„'.$this->was.'“ '.(null === $this->wo ? 'deutschlandweit' : \sprintf('in %s (%d km)', $this->wo, $this->umkreisKm));

        return $this->vermittlerAusschliessen ? $text.', ohne Vermittler' : $text;
    }
}

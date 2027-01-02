<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Weitere Versuche nach einem vorübergehenden Ausfall einer Seite der Firma (#366, K6): Scheitert ein Abruf an Zeitlimit,
 * Nichterreichbarkeit, HTTP 429 oder 5xx (SeitenabrufFehlgeschlagen::$voruebergehend) und fand die Suche keine Adresse,
 * ruft der Jobfinder dieselben Seiten nach etwa einer Stunde und noch einmal nach einem Tag ab, ohne neue Websuche.
 * Steht an der Originalanzeige und an der Suche auf der Webseite der Firma.
 */
final readonly class Abrufwiederholung
{
    /** Höchstens so viele weitere Versuche nach einem Ausfall */
    public const int HOECHSTENS = 2;

    /** Abstand vor dem ersten und dem zweiten weiteren Versuch */
    private const array ABSTAENDE = ['+1 hour', '+1 day'];

    /**
     * @param int                 $versuche wie viele weitere Versuche nach einem Ausfall schon liefen
     * @param ?\DateTimeImmutable $erneutAb ab wann der nächste fällig ist; null = keiner geplant
     */
    public function __construct(
        public int $versuche = 0,
        public ?\DateTimeImmutable $erneutAb = null,
    ) {
    }

    public static function keine(): self
    {
        return new self(0, null);
    }

    /** Der Abruf ist vorübergehend gescheitert: der nächste Versuch, solange noch einer übrig ist */
    public function nachAusfall(\DateTimeImmutable $am): self
    {
        $abstand = self::ABSTAENDE[$this->versuche] ?? null;

        return new self($this->versuche, null === $abstand ? null : $am->modify($abstand));
    }

    /** Der Abruf ging ohne vorübergehenden Ausfall aus (gelesen, verboten, anderer Fehler): kein Versuch mehr geplant */
    public function ohneAusfall(): self
    {
        return new self($this->versuche, null);
    }

    /** Ein weiterer Versuch beginnt */
    public function versucht(): self
    {
        return new self(min(self::HOECHSTENS, $this->versuche + 1), null);
    }

    public function istFaelligAm(\DateTimeImmutable $jetzt): bool
    {
        return null !== $this->erneutAb && $this->erneutAb <= $jetzt;
    }

    /**
     * @return array{versuche: int, erneut_ab: ?string}
     */
    public function alsDaten(): array
    {
        return ['versuche' => $this->versuche, 'erneut_ab' => $this->erneutAb?->format(\DateTimeInterface::ATOM)];
    }

    /** Aus gespeicherten Daten; vor #366 gab es keine, dann keine Wiederholung */
    public static function ausDaten(mixed $daten): self
    {
        if (!\is_array($daten)) {
            return self::keine();
        }
        $versuche = \is_int($daten['versuche'] ?? null) ? max(0, min(self::HOECHSTENS, $daten['versuche'])) : 0;
        $erneutAb = \is_string($daten['erneut_ab'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['erneut_ab']) : null;

        return new self($versuche, $erneutAb instanceof \DateTimeImmutable ? $erneutAb : null);
    }
}

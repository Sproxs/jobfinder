<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Die Auswahl der Bewerbungsadresse unter den Adressen der Originalanzeige durch die KI (Korrektur zu #300, Konzept
 * § 4.12, Festlegungen 1 und 3): welche Adresse sie gewählt hat oder ob die Auswahl aussteht. Steht verschlüsselt mit
 * dem Ergebnis des Abrufs an der Anzeige (Originalanzeigenablage).
 */
final readonly class Adressauswahl
{
    /** Längste Begründung, die gespeichert wird */
    public const int BEGRUENDUNG_MAX = 300;

    public function __construct(
        public Auswahlstand $stand,
        /** Gewählt: die Adresse, die die KI gewählt hat; null = keine eindeutige (oder verworfen) */
        public ?string $adresse = null,
        /** Gewählt: kurze Begründung der KI */
        public ?string $begruendung = null,
        /** Offen: der Treffer, für dessen Konto die Auswahl läuft (sein Weg, sein Tageslimit, sein Abo) */
        public ?int $sichtungId = null,
        /** Offen: seit wann sie wartet; Teil der Kennung des Abo-Auftrags */
        public ?\DateTimeImmutable $seit = null,
        /** Offen: nach einem Fehler der Anfrage (LlmFehlergrund::Anfrage) frühestens dann wieder über den API-Key */
        public ?\DateTimeImmutable $erneutAb = null,
    ) {
    }

    public static function regeln(): self
    {
        return new self(Auswahlstand::Regeln);
    }

    public static function gewaehlt(?string $adresse, string $begruendung): self
    {
        return new self(Auswahlstand::Gewaehlt, $adresse, mb_substr(trim($begruendung), 0, self::BEGRUENDUNG_MAX));
    }

    public static function offen(int $sichtungId, \DateTimeImmutable $seit, ?\DateTimeImmutable $erneutAb = null): self
    {
        // Auf ganze Sekunden, wie die Kennung des Abo-Auftrags und die Ablage ihn führen
        return new self(Auswahlstand::Offen, sichtungId: $sichtungId, seit: self::aufSekunden($seit), erneutAb: null === $erneutAb ? null : self::aufSekunden($erneutAb));
    }

    public static function gescheitert(): self
    {
        return new self(Auswahlstand::Gescheitert);
    }

    public function istOffen(): bool
    {
        return Auswahlstand::Offen === $this->stand;
    }

    /**
     * Ob der Ersatz-Lauf sie jetzt über den API-Key versuchen darf: offen und nicht nach einem Fehler der Anfrage
     * zurückgestellt.
     */
    public function istFaelligAm(\DateTimeImmutable $jetzt): bool
    {
        return $this->istOffen() && (null === $this->erneutAb || $this->erneutAb <= $jetzt);
    }

    /**
     * Die Adressen der Originalanzeige nach dieser Auswahl: nach den Regeln unverändert, sonst ist höchstens die gewählte
     * eine Adresse zum Bewerben.
     */
    public function anwenden(Adressergebnis $adressen): Adressergebnis
    {
        return match ($this->stand) {
            Auswahlstand::Regeln => $adressen,
            Auswahlstand::Gewaehlt => $adressen->nachAuswahl($this->adresse),
            Auswahlstand::Offen, Auswahlstand::Gescheitert => $adressen->nachAuswahl(null),
        };
    }

    /**
     * Hinweis für die Detailansicht; null nach den Regeln (keine KI beteiligt).
     */
    public function hinweis(): ?string
    {
        $begruendung = null === $this->begruendung || '' === $this->begruendung ? '' : ' Begründung: '.rtrim($this->begruendung, '.').'.';

        return match ($this->stand) {
            Auswahlstand::Regeln => null,
            Auswahlstand::Gewaehlt => null === $this->adresse
                ? 'Die KI hat unter den Adressen der Originalanzeige keine eindeutige Bewerbungsadresse gefunden.'.$begruendung
                : 'Die KI hat '.$this->adresse.' unter den Adressen der Originalanzeige gewählt.'.$begruendung,
            Auswahlstand::Offen => 'Die KI wählt die Bewerbungsadresse unter den Adressen der Originalanzeige noch aus; bis dahin gilt keine von ihnen.',
            Auswahlstand::Gescheitert => 'Die Auswahl der Bewerbungsadresse durch die KI ist gescheitert; aus der Originalanzeige gilt keine Adresse.',
        };
    }

    private static function aufSekunden(\DateTimeImmutable $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit->format('Y-m-d H:i:s'), $zeit->getTimezone());
    }
}

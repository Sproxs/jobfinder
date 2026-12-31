<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Service\Ansprechpartner\GelesenerAnsprechpartner;

/**
 * Die Auswahl der Bewerbungsadresse durch die KI (Konzept § 4.12, Festlegungen 1 und 3): welche Adresse sie gewählt hat
 * oder ob die Auswahl aussteht. Zwei Orte: unter den Adressen der Originalanzeige (Korrektur zu #300; steht verschlüsselt
 * mit dem Ergebnis des Abrufs an der Anzeige, Originalanzeigenablage) und beim Lesen des ganzen Anzeigentexts (#326;
 * dann auch mit Fundstelle und ob die Anzeige eine Bewerbung per Mail ausschließt, Textlesungsablage).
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
        /** Gewählt im Anzeigentext (#326): Die Anzeige schließt eine Bewerbung per Mail aus; dann gilt keine Adresse */
        public bool $mailAusgeschlossen = false,
        /** Gewählt im Anzeigentext (#326): die Zeile des Texts, in der die gewählte Adresse steht */
        public ?string $fundstelle = null,
        /**
         * Im Anzeigentext (#331): die Personen, die die KI als Ansprechpartner nannte, geprüft und nach F11 sortiert,
         * höchstens 3; null = der Text wurde nicht nach Personen gelesen (vor #331 oder offen).
         *
         * @var list<GelesenerAnsprechpartner>|null
         */
        public ?array $personen = null,
    ) {
    }

    public static function regeln(): self
    {
        return new self(Auswahlstand::Regeln);
    }

    /**
     * @param list<GelesenerAnsprechpartner>|null $personen im Anzeigentext (#331); null = nicht nach Personen gelesen
     */
    public static function gewaehlt(?string $adresse, string $begruendung, bool $mailAusgeschlossen = false, ?string $fundstelle = null, ?array $personen = null): self
    {
        return new self(
            Auswahlstand::Gewaehlt,
            $mailAusgeschlossen ? null : $adresse,
            mb_substr(trim($begruendung), 0, self::BEGRUENDUNG_MAX),
            mailAusgeschlossen: $mailAusgeschlossen,
            fundstelle: $mailAusgeschlossen || null === $adresse ? null : $fundstelle,
            personen: $personen,
        );
    }

    /**
     * Dieselbe Auswahl mit den Personen aus dem Anzeigentext (#331).
     *
     * @param list<GelesenerAnsprechpartner> $personen
     */
    public function mitPersonen(array $personen): self
    {
        return new self($this->stand, $this->adresse, $this->begruendung, $this->sichtungId, $this->seit, $this->erneutAb, $this->mailAusgeschlossen, $this->fundstelle, $personen);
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
     * Die Adressen des Anzeigentexts nach dem Lesen durch die KI (#326, Konzept § 4.12): Nennen die festen Regeln schon
     * eine Bewerbungsadresse oder verlangt die Anzeige das Portal, bleibt es dabei. Schließt die Anzeige laut KI eine
     * Bewerbung per Mail aus, gilt das wie „Portal verlangt“: keine Bewerbungsadresse, auch nicht aus der Originalanzeige.
     * Sonst wird die gewählte Adresse die einzige zum Bewerben (als Wahl der KI kenntlich), andere zum Bewerben gelten als
     * unklar. Offen, gescheitert oder „keine“ ändern nichts. Ob die Adresse im Text steht und keinem festen anderen Zweck
     * dient, hat LlmTextwahl::auswerten() vor dem Speichern geprüft.
     */
    public function anwendenImText(Adressergebnis $regeln): Adressergebnis
    {
        if (Auswahlstand::Gewaehlt !== $this->stand || $regeln->portalVerlangt || Adressstand::Bewerbungsadresse === $regeln->stand()) {
            return $regeln;
        }
        if ($this->mailAusgeschlossen) {
            return new Adressergebnis($regeln->funde, true, $regeln->bewerbungslink);
        }
        $gewaehlt = $this->adresse;
        if (null === $gewaehlt) {
            return $regeln;
        }
        $dabei = false;
        $funde = [];
        foreach ($regeln->funde as $fund) {
            if ($fund->adresse === $gewaehlt) {
                $dabei = true;
                $funde[] = new Adressfund($fund->adresse, Adresseinordnung::ZumBewerben, $fund->fundstelle, $fund->freemail, $fund->fundort, true);
            } else {
                $funde[] = Adresseinordnung::ZumBewerben === $fund->einordnung
                    ? new Adressfund($fund->adresse, Adresseinordnung::Unklar, $fund->fundstelle, $fund->freemail, $fund->fundort)
                    : $fund;
            }
        }
        if (!$dabei) {
            $funde[] = new Adressfund($gewaehlt, Adresseinordnung::ZumBewerben, $this->fundstelle ?? $gewaehlt, Bewerbungsadresssuche::istFreemail($gewaehlt), Fundort::Anzeigentext, true);
        }

        return new Adressergebnis($funde, false, $regeln->bewerbungslink);
    }

    /**
     * Hinweis zum Lesen des Anzeigentexts für die Detailansicht (#326); null nach den Regeln (keine KI beteiligt).
     */
    public function hinweisImText(): ?string
    {
        $begruendung = null === $this->begruendung || '' === $this->begruendung ? '' : ' Begründung: '.rtrim($this->begruendung, '.').'.';

        return match ($this->stand) {
            Auswahlstand::Regeln => null,
            Auswahlstand::Gewaehlt => match (true) {
                $this->mailAusgeschlossen => 'Die KI hat den Anzeigentext gelesen: Die Anzeige schließt eine Bewerbung per Mail aus, deshalb gilt keine Bewerbungsadresse.'.$begruendung,
                null === $this->adresse => 'Die KI hat im Anzeigentext keine eindeutige Bewerbungsadresse gefunden.'.$begruendung,
                default => 'Die KI hat '.$this->adresse.' im Anzeigentext als Bewerbungsadresse gewählt.'.$begruendung,
            },
            Auswahlstand::Offen => 'Die KI liest den Anzeigentext noch nach einer Bewerbungsadresse; bis dahin wird eine Bewerbung nur vorbereitet.',
            Auswahlstand::Gescheitert => 'Das Lesen des Anzeigentexts durch die KI ist gescheitert; es gelten die festen Regeln.',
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

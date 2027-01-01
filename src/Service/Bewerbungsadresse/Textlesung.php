<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Service\Ansprechpartner\GelesenerAnsprechpartner;

/**
 * Was die KI beim Lesen eines Anzeigentexts gesagt hat oder dass es aussteht (#326, #331, Konzept § 4.12, § 4.11), samt
 * Prüfsumme des gelesenen Texts: Es gilt nur für genau diesen Text. Steht verschlüsselt an der Anzeige
 * (Textlesungsablage).
 *
 * Zwei Ergebnisse aus einer Antwort (F9): die Bewerbungsadresse (adressauswahl()) und die Ansprechpartner (personen()).
 * Ein Text, den die KI vor #331 nur nach der Adresse gelesen hat, wird einmal nachgelesen (nachlesen()); seine Adresse
 * bleibt dabei, wie sie war ($bisher), damit sich an Versand und Detailansicht nichts ändert. Solange das Nachlesen
 * aussteht, ist $auswahl offen (für Abo-Auftrag, Ersatz und Übernahme), die Adresse aber die bisherige.
 *
 * Kennzeichen „nur wegen der Ansprechpartner“ ($nurAnsprechpartner, Entscheidung des PO vom 01.01.2027, Frage 2): Die
 * Lesung begann nicht für einen passenden Treffer bei ausgeschriebener Stelle ohne Adresse nach den Regeln (das Lesen aus
 * #326), sondern nur für eine Bewerbung oder bei einer Adresse oder dem Portal nach den Regeln. Dann gilt ihre Adresse
 * nicht (E3), und solange sie offen ist, sperrt sie die Adresse aus der Originalanzeige nicht. Sieht später ein
 * passender Treffer bei ausgeschriebener Stelle denselben Text, fällt das Kennzeichen weg (fuerAdresse()), und die
 * Adresse aus derselben Antwort gilt ab dann wie in #326, ohne neuen Call. Geht eine Lesung aus #326 nur noch für eine
 * Bewerbung weiter (Übernahme, Ersatz, Abo), bekommt sie das Kennzeichen (nurFuerAnsprechpartner()).
 */
final readonly class Textlesung
{
    public function __construct(
        /** SHA-256 des gelesenen Texts (Textlesungsablage::pruefsumme()) */
        public string $textPruefsumme,
        public Adressauswahl $auswahl,
        /** Beim Nachlesen (#331): die Adresse aus dem Lesen vor #331; sie gilt, solange es aussteht, und danach */
        public ?Adressauswahl $bisher = null,
        /** Die Lesung begann nur wegen der Ansprechpartner (#331); ihre Adresse gilt nicht, siehe oben */
        public bool $nurAnsprechpartner = false,
    ) {
    }

    /**
     * Ein neues Ergebnis. Ist es fertig, aber ohne Personen (etwa gescheitert), gilt der Text als gelesen, ohne
     * Ansprechpartner, und wird nicht erneut gelesen.
     */
    public static function neu(string $textPruefsumme, Adressauswahl $auswahl, bool $nurAnsprechpartner = false): self
    {
        return new self($textPruefsumme, self::fertig($auswahl), nurAnsprechpartner: $nurAnsprechpartner);
    }

    /**
     * Das Ergebnis eines Calls oder einer Übernahme: Wird nachgelesen und ist es fertig, bleibt die bisherige Adresse,
     * von der Antwort zählen nur die Personen.
     */
    public function mitAuswahl(Adressauswahl $auswahl): self
    {
        if ($auswahl->istOffen()) {
            return new self($this->textPruefsumme, $auswahl, $this->bisher, $this->nurAnsprechpartner);
        }
        if (null !== $this->bisher) {
            return new self($this->textPruefsumme, $this->bisher->mitPersonen($auswahl->personen ?? []), nurAnsprechpartner: $this->nurAnsprechpartner);
        }

        return new self($this->textPruefsumme, self::fertig($auswahl), nurAnsprechpartner: $this->nurAnsprechpartner);
    }

    /**
     * Dieselbe Lesung mit dem Kennzeichen „nur wegen der Ansprechpartner“: Sie geht nur noch für eine Bewerbung weiter
     * (Übernahme, Ersatz oder Abo für eine Lesung aus #326, deren Treffer nicht mehr passt), ihre Adresse gilt nicht (E3).
     */
    public function nurFuerAnsprechpartner(): self
    {
        return new self($this->textPruefsumme, $this->auswahl, $this->bisher, true);
    }

    /**
     * Dieselbe Lesung ohne das Kennzeichen „nur wegen der Ansprechpartner“: Ein passender Treffer bei ausgeschriebener
     * Stelle sieht den Text, ab dann gilt ihre Adresse wie in #326.
     */
    public function fuerAdresse(): self
    {
        return new self($this->textPruefsumme, $this->auswahl, $this->bisher);
    }

    /**
     * Ob die Lesung nur wegen der Ansprechpartner läuft (#331): mit Kennzeichen oder als Nachlesen, bei dem die Adresse
     * ohnehin die bisherige bleibt. Für sie gilt über den API-Key höchstens das halbe Tageslimit für Anschreiben
     * (Entscheidung des PO vom 01.01.2027, Frage 1).
     */
    public function nurWegenAnsprechpartnern(): bool
    {
        return $this->nurAnsprechpartner || null !== $this->bisher;
    }

    /**
     * Ob der Text vor #331 nur nach der Adresse gelesen wurde und für die Ansprechpartner einmal nachgelesen werden muss.
     */
    public function mussNachlesen(): bool
    {
        return null === $this->bisher && !$this->auswahl->istOffen() && null === $this->auswahl->personen;
    }

    /**
     * Das Nachlesen (#331) mit dem Ergebnis des neuen Calls (offen oder fertig); die Adresse bleibt die bisherige.
     */
    public function nachlesen(Adressauswahl $auswahl): self
    {
        if ($auswahl->istOffen()) {
            return new self($this->textPruefsumme, $auswahl, $this->auswahl, $this->nurAnsprechpartner);
        }

        return new self($this->textPruefsumme, $this->auswahl->mitPersonen($auswahl->personen ?? []), nurAnsprechpartner: $this->nurAnsprechpartner);
    }

    /**
     * Die Bewerbungsadresse, wie die KI sie im Text gewählt hat; beim Nachlesen die bisherige.
     */
    public function adressauswahl(): Adressauswahl
    {
        return $this->bisher ?? $this->auswahl;
    }

    /**
     * Die Adresse, wenn sie zählt: null, wenn schon die festen Regeln eine Bewerbungsadresse oder das Portal melden oder
     * die Lesung das Kennzeichen „nur wegen der Ansprechpartner“ trägt; dann ändert ihre Adresse nichts (#331, E3).
     */
    public function adressauswahlNach(Adressergebnis $regeln): ?Adressauswahl
    {
        return $this->nurAnsprechpartner || $regeln->portalVerlangt || Adressstand::Bewerbungsadresse === $regeln->stand() ? null : $this->adressauswahl();
    }

    /**
     * Die Ansprechpartner aus dem Text; null, solange er nicht danach gelesen ist (offen oder vor #331).
     *
     * @return list<GelesenerAnsprechpartner>|null
     */
    public function personen(): ?array
    {
        return null !== $this->bisher || $this->auswahl->istOffen() ? null : $this->auswahl->personen;
    }

    public function giltFuer(?string $text): bool
    {
        return null !== $text && Textlesungsablage::pruefsumme($text) === $this->textPruefsumme;
    }

    private static function fertig(Adressauswahl $auswahl): Adressauswahl
    {
        return $auswahl->istOffen() || null !== $auswahl->personen ? $auswahl : $auswahl->mitPersonen([]);
    }
}

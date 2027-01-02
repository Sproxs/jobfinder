<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Bewerbungsadresse eines Treffers, wie der Jobsuchende sie sieht (#299): die im Anzeigentext oder in der Originalanzeige
 * der Firma (#300) erkannte und seine eigene Angabe, die vorgeht.
 */
final readonly class TrefferAdresse
{
    /**
     * @param ?string             $eigene                eigene Adresse, entschlüsselt; null bei entfernter oder ohne eigene Angabe
     * @param bool                $eigeneAngabe          der Jobsuchende hat die Adresse geändert oder entfernt
     * @param bool                $nichtEntschluesselbar die eigene Adresse lässt sich nicht entschlüsseln
     * @param ?Originalanzeige    $originalanzeige       der Abruf der Originalanzeige (#300); null = nicht abgerufen
     * @param ?Adressauswahl      $textlesung            was die KI beim Lesen des Anzeigentexts sagte (#326); null = nicht gelesen
     * @param bool                $textlesungStehtAus    das Lesen durch die KI steht aus, auch wenn es noch nicht begonnen hat
     *                                                   (#326, F1): Bis dahin gilt keine Adresse aus der Originalanzeige
     * @param ?Webseitensuche     $webseite              die Suche auf der Webseite der Firma (#327), wie der Jobsuchende sie
     *                                                   sieht (solange eine Wiederholung aussteht, die bisherige, #366);
     *                                                   null = nicht gesucht
     * @param bool                $wirdErneutGesucht     eine Wiederholung der Suche steht aus (#366, Regel 6)
     * @param bool                $erneutSuchen          „Erneut suchen“ geht gerade (#366, Regel 4)
     * @param ?\DateTimeImmutable $erneutAm              wann zuletzt „Erneut suchen“ gedrückt wurde
     */
    public function __construct(
        public Adressergebnis $erkannt,
        public ?string $eigene,
        public bool $eigeneAngabe,
        public bool $nichtEntschluesselbar = false,
        public ?Originalanzeige $originalanzeige = null,
        public ?Adressauswahl $textlesung = null,
        public bool $textlesungStehtAus = false,
        public ?Webseitensuche $webseite = null,
        public bool $wirdErneutGesucht = false,
        public bool $erneutSuchen = false,
        public ?\DateTimeImmutable $erneutAm = null,
    ) {
    }

    /**
     * Die Seite der Firma, auf der die geltende Adresse steht, wenn sie von der Webseite stammt (#327); sonst null.
     */
    public function webseitenfund(): ?string
    {
        if ($this->eigeneAngabe || Fundort::Webseite !== $this->erkannt->bewerbungsadresse()?->fundort) {
            return null;
        }

        return $this->webseite?->fundseite();
    }

    /** Die Adresse, die gilt: die eigene, sonst die erkannte; null = keine (auch nach „Entfernen“) */
    public function wirksam(): ?string
    {
        return $this->eigeneAngabe ? $this->eigene : $this->erkannt->bewerbungsadresse()?->adresse;
    }

    public function istEntfernt(): bool
    {
        return $this->eigeneAngabe && null === $this->eigene && !$this->nichtEntschluesselbar;
    }

    public function istFreemail(): bool
    {
        $adresse = $this->wirksam();

        return null !== $adresse && Bewerbungsadresssuche::istFreemail($adresse);
    }

    /**
     * Der Link zum Bewerben ohne Mail: aus Text und Originalanzeige, sonst von der Webseite der Firma (#300, #365).
     */
    public function bewerbungslink(): ?string
    {
        return $this->erkannt->bewerbungslink ?? $this->originalanzeige?->adressen->bewerbungslink ?? $this->webseite?->bewerbungslink;
    }

    /**
     * Die allgemeinen Adressen (info@, kontakt@ …), die der Jobsuchende übernehmen kann (#365, Regel 2, K2), mit ihrer
     * Seite: von der Webseite der Firma (nur Domains, deren Seiten den Firmennamen nennen), dann aus der Originalanzeige
     * (ohne Adressen eines Jobportals). Nur ohne geltende Adresse und ohne eigene Adresse, nicht solange die KI den
     * Anzeigentext noch liest und nie, wenn Mail ausgeschlossen ist oder ein Portal verlangt wird.
     *
     * @return list<AllgemeineAdresse>
     */
    public function allgemeineAdressen(): array
    {
        if (null !== $this->wirksam() || $this->nichtEntschluesselbar || $this->textlesungStehtAus || $this->portalVerlangt()) {
            return [];
        }
        $suche = new Bewerbungsadresssuche();
        $angebot = [];
        if (null !== $this->webseite && Webseitenstand::Abgerufen === $this->webseite->stand) {
            foreach ($this->webseite->adressen->funde as $fund) {
                $seite = $this->webseite->fundseiten[$fund->adresse] ?? null;
                if (null !== $seite && !isset($angebot[$fund->adresse]) && $suche->istAllgemeineAdresse($fund)) {
                    $angebot[$fund->adresse] = new AllgemeineAdresse($fund->adresse, $seite, Fundort::Webseite);
                }
            }
        }
        if (null !== $this->originalanzeige && Abrufergebnis::Gelesen === $this->originalanzeige->ergebnis) {
            foreach ($this->originalanzeige->adressenDerFirma()->funde as $fund) {
                if (!isset($angebot[$fund->adresse]) && $suche->istAllgemeineAdresse($fund)) {
                    $angebot[$fund->adresse] = new AllgemeineAdresse($fund->adresse, $this->originalanzeige->link, Fundort::Originalanzeige, $this->originalanzeige->fundort());
                }
            }
        }

        return array_values($angebot);
    }

    /**
     * Warum der Treffer keine Bewerbungsadresse hat (#365, Regel 1); null, wenn eine gilt (oder sich die eigene nicht
     * entschlüsseln lässt). Erst, womit der Jobsuchende weiterkommt: Formular, dann allgemeine Adresse.
     *
     * @param bool $ausgeschrieben ob die Stelle noch ausgeschrieben ist; sonst wird die Webseite der Firma nicht mehr
     *                             gesucht
     */
    public function grundOhneAdresse(bool $ausgeschrieben): ?Adressgrund
    {
        if (null !== $this->wirksam() || $this->nichtEntschluesselbar) {
            return null;
        }

        return match (true) {
            null !== $this->bewerbungslink() || $this->portalVerlangt() => Adressgrund::Formular,
            [] !== $this->allgemeineAdressen() => Adressgrund::AllgemeineAdresse,
            $this->istEntfernt() => Adressgrund::Entfernt,
            $this->sucheLaeuft($ausgeschrieben) => Adressgrund::SucheLaeuft,
            $this->nichtErreichbar() => Adressgrund::NichtErreichbar,
            default => Adressgrund::NichtsGefunden,
        };
    }

    /** Anzeige, Originalanzeige oder Webseite der Firma verlangen ein Portal oder Formular oder schließen Mail aus */
    private function portalVerlangt(): bool
    {
        return $this->erkannt->portalVerlangt || true === $this->webseite?->adressen->portalVerlangt;
    }

    /**
     * Die KI liest den Text noch, eine Auswahl steht aus, oder die Webseite der Firma wird noch gesucht oder abgerufen
     * (auch, solange sie bei ausgeschriebener Stelle noch gar nicht gesucht wurde).
     */
    private function sucheLaeuft(bool $ausgeschrieben): bool
    {
        return $this->textlesungStehtAus
            || true === $this->originalanzeige?->auswahl->istOffen()
            || true === $this->webseite?->istOffen()
            || (null === $this->webseite && $ausgeschrieben);
    }

    /**
     * Keine Seite der Webseite der Firma war lesbar (nicht erreichbar oder von der Firma nicht erlaubt), oder die
     * Originalanzeige war es nicht und die Webseite gab keine Seite her.
     */
    private function nichtErreichbar(): bool
    {
        $seiten = $this->webseite->seiten ?? [];
        $keineGelesen = [] === array_filter($seiten, static fn (Webseite $seite): bool => $seite->istGelesen());
        $originalGescheitert = null !== $this->originalanzeige && Abrufergebnis::Gelesen !== $this->originalanzeige->ergebnis;

        return ([] !== $seiten && $keineGelesen) || ($originalGescheitert && $keineGelesen);
    }
}

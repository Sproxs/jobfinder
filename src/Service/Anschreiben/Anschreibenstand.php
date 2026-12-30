<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

/**
 * Das Anschreiben eines Treffers, wie die Detailansicht es zeigt (Konzept § 4.11).
 */
final readonly class Anschreibenstand
{
    public function __construct(
        /** Der entschlüsselte Text; null = noch keiner oder nicht entschlüsselbar */
        public ?string $text,
        /** False, wenn sich ein gespeicherter Text nicht entschlüsseln lässt */
        public bool $entschluesselbar,
        /** Ob gerade ein Entwurf im Worker läuft */
        public bool $entwurfLaeuft,
        /** Warum der letzte Entwurf scheiterte */
        public ?string $entwurfFehler,
        /** Modell des letzten KI-Schritts */
        public ?string $modell,
        public ?\DateTimeImmutable $entworfenAm,
        public ?\DateTimeImmutable $geaendertAm,
        /** Warum „Anschreiben entwerfen“ gerade aus ist; null = es geht */
        public ?string $sperrgrund,
        /** Ob der Sperrgrund mit den Einstellungen behoben wird (API-Key, Tageslimit) */
        public bool $sperrgrundInEinstellungen,
        /** Ob sich ein Text speichern lässt (Server-Schlüssel da, Text entschlüsselbar) */
        public bool $speicherbar,
        /** Calls für Anschreiben, die heute noch gehen, und das Tageslimit dafür */
        public int $restHeute,
        public int $tageslimit,
        /** Ob es eine vorige Fassung gibt, die „Rückgängig“ wiederherstellt (#216) */
        public bool $hatVorigeFassung = false,
        /** Ob Entwurf und Überarbeitung über das Anthropic-Konto des Betreibers laufen (KI-Freigabe, #288) */
        public bool $ueberBetreiber = false,
        /** Ob gerade eine automatische Bewerbung vorbereitet wird; solange ist der Text gesperrt (§ 4.12, #302) */
        public bool $vorbereitungLaeuft = false,
        /** Ob der angeforderte Entwurf oder die Überarbeitung auf die geplante Aufgabe im Claude-Abo wartet (#306) */
        public bool $wartetAufAbo = false,
        /** Ob Entwurf und Überarbeitung über das Claude-Abo laufen (Einstellung „Anschreiben schreiben über“, #306) */
        public bool $ueberAbo = false,
    ) {
    }

    /**
     * Ob der Text gerade nicht zu ändern ist, weil die KI daran schreibt: Entwurf, Überarbeitung oder Vorbereitung.
     */
    public function kiSchreibt(): bool
    {
        return $this->entwurfLaeuft || $this->vorbereitungLaeuft;
    }

    public function hatText(): bool
    {
        return null !== $this->text && '' !== trim($this->text);
    }
}

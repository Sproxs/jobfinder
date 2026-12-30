<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Was die Tagesmail zum automatischen Bewerben meldet (Konzept § 4.8, § 4.12, #305): die seit der letzten Tagesmail
 * verschickten Bewerbungen, die seitdem neu wartenden und, solange der Versand eingeschaltet ist und pausiert, den Grund
 * der Pause.
 *
 * Verschickte und neu wartende lösen auch allein eine Mail aus; die Pause nur, wenn sie seit der letzten Tagesmail
 * begonnen hat (sonst stünde sie jeden Tag allein in einer Mail). Mit anderem Inhalt steht sie in jeder Mail.
 */
final readonly class Tagesmailbewerbungen
{
    /**
     * @param list<Tagesmailbewerbung> $verschickt älteste zuerst
     * @param list<Tagesmailbewerbung> $wartend    älteste zuerst
     */
    public function __construct(
        public array $verschickt,
        public array $wartend,
        /** Warum der Versand pausiert; null = er pausiert nicht oder ist aus */
        public ?string $pausiert,
        /** Ob die Pause seit der letzten Tagesmail begonnen hat */
        public bool $pauseNeu,
        /** Link zum Abschnitt „Automatisch bewerben“ der Seite „Bewerbungen“, beginnt mit `DEFAULT_URI` */
        public string $bewerbungenLink,
        /** Link zum eigenen Postfach in den Einstellungen, beginnt mit `DEFAULT_URI` */
        public string $postfachLink,
    ) {
    }

    public function anzahlVerschickt(): int
    {
        return \count(array_filter($this->verschickt, static fn (Tagesmailbewerbung $bewerbung): bool => !$bewerbung->probelauf));
    }

    public function anzahlImProbelauf(): int
    {
        return \count($this->verschickt) - $this->anzahlVerschickt();
    }

    /**
     * Ob die Bewerbungen allein eine Tagesmail auslösen.
     */
    public function loestMailAus(): bool
    {
        return [] !== $this->verschickt || [] !== $this->wartend || (null !== $this->pausiert && $this->pauseNeu);
    }

    /**
     * Ob die Mail einen Abschnitt zum automatischen Bewerben hat.
     */
    public function hatInhalt(): bool
    {
        return [] !== $this->verschickt || [] !== $this->wartend || null !== $this->pausiert;
    }
}

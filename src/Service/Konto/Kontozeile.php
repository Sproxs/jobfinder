<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\KiFreigabeStand;
use App\Entity\KiFunktion;
use App\Service\Llm\ApiKeyZustand;

/**
 * Ein Konto in der Kontenliste des Admins (#195) samt KI-Freigabe (#196) und ihrer Anfrage (#197). Enthält nur den Zustand der API-Keys, nie
 * einen Key oder Teile davon.
 */
final readonly class Kontozeile
{
    public function __construct(
        public int $id,
        public string $email,
        public \DateTimeImmutable $registriertAm,
        /** Kalendertag in Europe/Berlin; null = unbekannt */
        public ?\DateTimeImmutable $zuletztAktiv,
        public bool $istAdmin,
        /** Zustand des eigenen Keys */
        public ApiKeyZustand $apiKey,
        /** LLM-Calls heute (Kalendertag in Europe/Berlin, alle Zwecke) */
        public int $callsHeute,
        /** LLM-Calls heute und an den 29 Kalendertagen davor */
        public int $callsDreissigTage,
        /** Das Konto des angemeldeten Admins: für das eigene Konto gibt es keinen Schalter */
        public bool $istEigenesKonto = false,
        public KiFreigabeStand $kiFreigabe = KiFreigabeStand::Aus,
        /** E-Mail des freigebenden Admins; null ohne offene Freigabe */
        public ?string $freigegebenVon = null,
        /** Ob der angemeldete Admin die offene Freigabe erteilt hat (nur er kann sie ändern) */
        public bool $freigabeVonMir = false,
        /** Tageslimit der offenen Freigabe, wie der Admin es festgelegt hat */
        public ?int $freigabeTageslimit = null,
        /** Kleinerer Wert, den der Jobsuchende gesetzt hat */
        public ?int $freigabeGesenktAuf = null,
        /** LLM-Calls über den Key eines Admins heute, ohne Anschreiben */
        public int $callsUeberAdminHeute = 0,
        /** LLM-Calls über den Key eines Admins heute und an den 29 Kalendertagen davor, ohne Anschreiben */
        public int $callsUeberAdminDreissigTage = 0,
        /** @var array<string, KiFreigabeStand> Zustand je Funktion der KI-Freigabe (#287): Wert der KiFunktion → Zustand */
        public array $funktionen = [],
        /** Seit wann eine offene Anfrage der KI-Freigabe besteht (#197); null ohne offene */
        public ?\DateTimeImmutable $angefragtAm = null,
        /** Wann ein Admin die letzte Anfrage abgelehnt hat (#197); null ohne Ablehnung */
        public ?\DateTimeImmutable $abgelehntAm = null,
        /** Tageslimit für Anschreiben der offenen Freigabe, wie der Admin es festgelegt hat (#288) */
        public ?int $freigabeTageslimitAnschreiben = null,
        /** Kleinerer Wert für Anschreiben, den der Jobsuchende gesetzt hat */
        public ?int $freigabeAnschreibenGesenktAuf = null,
        /** Anschreiben-Calls über den Key eines Admins heute */
        public int $callsAnschreibenUeberAdminHeute = 0,
        /** Anschreiben-Calls über den Key eines Admins heute und an den 29 Kalendertagen davor */
        public int $callsAnschreibenUeberAdminDreissigTage = 0,
        /** Seit wann das automatische Bewerben für das Konto freigegeben ist (#301); null = nicht freigegeben */
        public ?\DateTimeImmutable $automatischBewerbenFreigegebenAm = null,
    ) {
    }

    /**
     * Zustand einer Funktion der KI-Freigabe; aus, wenn sie nicht freigegeben ist.
     */
    public function funktionsstand(KiFunktion $funktion): KiFreigabeStand
    {
        return $this->funktionen[$funktion->value] ?? KiFreigabeStand::Aus;
    }

    /**
     * Ob eine offene Anfrage besteht, die der angemeldete Admin freigeben oder ablehnen kann (nicht das eigene Konto).
     */
    public function hatOffeneAnfrage(): bool
    {
        return null !== $this->angefragtAm && !$this->istEigenesKonto;
    }

    /**
     * Ob der angemeldete Admin den Schalter für dieses Konto bedienen darf: nicht das eigene Konto und keine
     * offene Freigabe eines anderen Admins.
     */
    public function istSchaltbar(): bool
    {
        return !$this->istEigenesKonto && (KiFreigabeStand::Aus === $this->kiFreigabe || $this->freigabeVonMir);
    }
}

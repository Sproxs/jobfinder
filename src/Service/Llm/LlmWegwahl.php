<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeStand;
use App\Entity\KiFunktion;
use App\Repository\KiFreigabeRepository;

/**
 * Wählt den API-Key für die LLM-Calls eines Jobsuchenden (ADR 0008, Entscheidung „Vorrang“ des PO vom 14.12.2026):
 * Ein gültiger eigener Key geht für jede Funktion immer vor. Der Key des freigebenden Admins springt nur ein, solange
 * der Jobsuchende keinen gültigen eigenen hat (fehlt, ungültig, nicht entschlüsselbar), und nur für eine Funktion, die
 * in seiner KI-Freigabe freigegeben ist und der er zugestimmt hat (#287). Fehlt der Key des Admins, ist er ungültig
 * oder nicht entschlüsselbar oder ist der Admin in der Löschfrist, ruht die Freigabe für alle Funktionen zugleich:
 * kein Call, kein Fehler.
 *
 * Gewählt wird bei jedem Aufruf neu aus der Datenbank; Messages tragen nur IDs.
 */
final readonly class LlmWegwahl
{
    public function __construct(
        private ApiKeyZugang $zugang,
        private KiFreigabeRepository $freigaben,
    ) {
    }

    /**
     * @param KiFunktion|null $funktion wofür der Call ist; null = über jede aktive Funktion (nur die Testanfrage)
     */
    public function weg(Jobsuchender $jobsuchender, ?KiFunktion $funktion): LlmWeg
    {
        $eigenerKey = $this->zugang->zustand($jobsuchender);
        $freigabe = $this->freigaben->vonJobsuchendem($jobsuchender);
        if (null !== $freigabe && $freigabe->istBeendet()) {
            $freigabe = null;
        }
        $stand = $this->stand($freigabe, $funktion);

        if ($eigenerKey->istBereit()) {
            return LlmWeg::eigenerKey($eigenerKey, $stand, $freigabe, $jobsuchender, $funktion);
        }
        if (KiFreigabeStand::Aktiv === $stand && null !== $freigabe) {
            return LlmWeg::ueberFreigabe($eigenerKey, $freigabe, $funktion);
        }

        return LlmWeg::keiner($eigenerKey, $stand, $freigabe, $funktion);
    }

    /**
     * Zustand einer Freigabe für eine Funktion, unabhängig vom eigenen Key des Jobsuchenden. Ohne Funktion der Zustand
     * der ganzen Freigabe: aktiv bzw. ruht, sobald einer Funktion zugestimmt ist, sonst wartet sie auf Zustimmung.
     */
    public function stand(?KiFreigabe $freigabe, ?KiFunktion $funktion = null): KiFreigabeStand
    {
        if (null === $freigabe || $freigabe->istBeendet() || (null !== $funktion && !$freigabe->hatFunktion($funktion))) {
            return KiFreigabeStand::Aus;
        }
        $zugestimmt = null === $funktion ? [] !== $freigabe->zugestimmteFunktionen() : $freigabe->istZugestimmtFuer($funktion);
        if (!$zugestimmt) {
            return KiFreigabeStand::WartetAufZustimmung;
        }
        $admin = $freigabe->getAdmin();
        if (null === $admin || $admin->istInLoeschfrist() || !$this->zugang->zustand($admin)->istBereit()) {
            return KiFreigabeStand::Ruht;
        }

        return KiFreigabeStand::Aktiv;
    }

    /**
     * Zustand jeder Funktion der Freigabe, für Kontenliste und Einstellungen.
     *
     * @return array<string, KiFreigabeStand> Wert der KiFunktion → Zustand, alle Funktionen
     */
    public function staende(?KiFreigabe $freigabe): array
    {
        $staende = [];
        foreach (KiFunktion::cases() as $funktion) {
            $staende[$funktion->value] = $this->stand($freigabe, $funktion);
        }

        return $staende;
    }
}

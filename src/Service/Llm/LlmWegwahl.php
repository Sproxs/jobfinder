<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeStand;
use App\Repository\KiFreigabeRepository;

/**
 * Wählt den API-Key für die LLM-Calls eines Jobsuchenden (ADR 0008, Entscheidung „Vorrang“ des PO vom 14.12.2026):
 * Ein gültiger eigener Key geht immer vor. Der Key des freigebenden Admins springt nur ein, solange der Jobsuchende
 * keinen gültigen eigenen hat (fehlt, ungültig, nicht entschlüsselbar), und nur bei einer KI-Freigabe, der der
 * Jobsuchende zugestimmt hat. Fehlt der Key des Admins, ist er ungültig oder nicht entschlüsselbar oder ist der Admin
 * in der Löschfrist, ruht die Freigabe: kein Call, kein Fehler.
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

    public function weg(Jobsuchender $jobsuchender): LlmWeg
    {
        $eigenerKey = $this->zugang->zustand($jobsuchender);
        $freigabe = $this->freigaben->vonJobsuchendem($jobsuchender);
        if (null !== $freigabe && $freigabe->istBeendet()) {
            $freigabe = null;
        }
        $stand = $this->stand($freigabe);

        if ($eigenerKey->istBereit()) {
            return LlmWeg::eigenerKey($eigenerKey, $stand, $freigabe, $jobsuchender);
        }
        if (KiFreigabeStand::Aktiv === $stand && null !== $freigabe) {
            return LlmWeg::ueberFreigabe($eigenerKey, $freigabe);
        }

        return LlmWeg::keiner($eigenerKey, $stand, $freigabe);
    }

    /**
     * Zustand einer Freigabe, unabhängig vom eigenen Key des Jobsuchenden.
     */
    public function stand(?KiFreigabe $freigabe): KiFreigabeStand
    {
        if (null === $freigabe || $freigabe->istBeendet()) {
            return KiFreigabeStand::Aus;
        }
        if (!$freigabe->istZugestimmt()) {
            return KiFreigabeStand::WartetAufZustimmung;
        }
        $admin = $freigabe->getAdmin();
        if (null === $admin || $admin->istInLoeschfrist() || !$this->zugang->zustand($admin)->istBereit()) {
            return KiFreigabeStand::Ruht;
        }

        return KiFreigabeStand::Aktiv;
    }
}

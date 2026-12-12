<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use App\Repository\KandidatenprofilRepository;
use App\Repository\SichtungRepository;
use App\Service\Ba\NaechsterRegulaererLauf;
use App\Service\Heartbeat\LetzterHeartbeat;
use App\Service\Llm\ApiKeyZugang;

/**
 * Stellt „Erste Schritte“ für die leere Trefferliste zusammen.
 */
final readonly class ErsteSchritteAbfrage
{
    public function __construct(
        private SichtungRepository $sichtungen,
        private KandidatenprofilRepository $kandidatenprofile,
        private ApiKeyZugang $apiKeyZugang,
        private NaechsterRegulaererLauf $naechsterLauf,
        private LetzterHeartbeat $heartbeat,
    ) {
    }

    /**
     * Null, sobald der Jobsuchende einen Treffer hat (egal in welchem Stand): Dann ist eine leere Liste nur ein
     * leeres Filterergebnis.
     *
     * @param list<Suchprofil> $suchprofile die eigenen Suchprofile
     */
    public function abfragen(Jobsuchender $jobsuchender, array $suchprofile): ?ErsteSchritte
    {
        if ($this->sichtungen->hatTreffer($jobsuchender)) {
            return null;
        }

        $kandidatenprofil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);

        return new ErsteSchritte(
            $jobsuchender->istWohnortBekannt(),
            null !== $kandidatenprofil && '' !== trim($kandidatenprofil->getLebenslauf()),
            [] !== $suchprofile,
            [] !== array_filter($suchprofile, static fn (Suchprofil $suchprofil): bool => $suchprofil->istAktiv()),
            $this->apiKeyZugang->zustand($jobsuchender),
            !$this->heartbeat->istUeberfaellig(),
            $this->naechsterLauf->zeitpunkt(),
            $this->naechsterLauf->intervall(),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Stelle;
use App\Entity\Suchprofil;

/**
 * Prüft eine Stelle gegen die harten Kriterien eines Suchprofils (Konzept § 4.5), ohne LLM (ADR 0002).
 * Bisher nur Keywords und Ausschluss-Keywords; Ort, Gehalt, Vermittlerstellen, Firmen und Branchen
 * kommen mit #41 und #42 dazu.
 */
final class Suchprofilpruefung
{
    private readonly Keywordregel $keywordregel;

    public function __construct()
    {
        $this->keywordregel = new Keywordregel();
    }

    /**
     * Prüft die Stelle gegen alle übergebenen (aktiven, gespeicherten) Suchprofile eines Jobsuchenden.
     * Treffer heißt: mindestens eines bestanden.
     *
     * @param list<Suchprofil> $suchprofile
     */
    public function sichtungsergebnis(array $suchprofile, Stelle $stelle): Sichtungsergebnis
    {
        $bestanden = [];
        $filtergruende = [];

        foreach ($suchprofile as $suchprofil) {
            $id = $suchprofil->getId() ?? throw new \LogicException('Nur gespeicherte Suchprofile können gesichtet werden.');
            $gruende = $this->gruende($suchprofil, $stelle);

            if ([] === $gruende) {
                $bestanden[] = $id;
            } else {
                $filtergruende[] = ['suchprofil_id' => $id, 'suchprofil' => $suchprofil->getName(), 'gruende' => $gruende];
            }
        }

        return new Sichtungsergebnis($bestanden, $filtergruende);
    }

    /**
     * Die Filtergründe, an denen die Stelle scheitert; leer = bestanden.
     *
     * @return list<string>
     */
    public function gruende(Suchprofil $suchprofil, Stelle $stelle): array
    {
        $gruende = [];

        if (null === $this->keywordregel->erstesTreffendes($suchprofil->getKeywords(), $stelle->getTitel(), $stelle->getBeschreibung())) {
            $gruende[] = 'Kein Keyword in Titel oder Beschreibung';
        }

        foreach ($this->keywordregel->treffende($suchprofil->getAusschlussKeywords(), $stelle->getTitel()) as $ausschluss) {
            $gruende[] = \sprintf('Ausschluss-Keyword „%s“ im Titel', $ausschluss);
        }

        return $gruende;
    }
}

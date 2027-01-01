<?php

declare(strict_types=1);

namespace App\Service\Ansprechpartner;

use App\Entity\Ansprechpartner;
use App\Entity\Sichtung;
use App\Repository\AnsprechpartnerRepository;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Macht die Personen, die die KI im Anzeigentext gelesen hat, zu Ansprechpartnern eines Treffers (#331, Konzept § 4.11,
 * F10, F12):
 *
 * - nur für Treffer von Konten, die für das automatische Bewerben freigegeben sind und nicht ruhen (F10);
 * - je Treffer einmal: Hat er schon einen Ansprechpartner, kommt keiner dazu; danach legt die KI dort nie wieder einen an
 *   (Sichtung::getAnsprechpartnerAusAnzeigeAm()), bearbeitete bleiben, gelöschte kommen nicht wieder;
 * - verschlüsselt wie von Hand angelegte (Ansprechpartnerverwaltung) und als „aus der Anzeige“ gekennzeichnet.
 *
 * Nennt der Text keine Person, bleibt der Treffer offen für einen späteren Text. Ohne LLM_KEY_SCHLUESSEL geschieht nichts.
 * Persistiert, flusht nicht.
 */
final readonly class AnsprechpartnerAusAnzeige
{
    public function __construct(
        private AnsprechpartnerRepository $ansprechpartner,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * @param list<GelesenerAnsprechpartner> $personen geprüft und sortiert (LlmTextwahl::auswerten())
     *
     * @return int wie viele Ansprechpartner angelegt wurden
     */
    public function uebernehmen(Sichtung $sichtung, array $personen): int
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if ([] === $personen || null !== $sichtung->getAnsprechpartnerAusAnzeigeAm() || !$this->verschluesselung->istEingerichtet()
            || !$jobsuchender->istAutomatischBewerbenFreigegeben() || $jobsuchender->ruht()) {
            return 0;
        }
        $jetzt = $this->uhr->now();
        $sichtung->ansprechpartnerAusAnzeigeBeruecksichtigt($jetzt);
        if ([] !== $this->ansprechpartner->vonSichtung($sichtung)) {
            return 0;
        }
        foreach ($personen as $person) {
            $this->entityManager->persist(new Ansprechpartner(
                $sichtung,
                $this->verschluesselung->verschluesseln($person->name),
                $this->verschluesseltOderNull($person->rolle),
                $this->verschluesseltOderNull($person->email),
                $this->verschluesseltOderNull($person->telefon),
                $jetzt,
                ausAnzeige: true,
            ));
        }

        return \count($personen);
    }

    private function verschluesseltOderNull(?string $klartext): ?string
    {
        return null === $klartext ? null : $this->verschluesselung->verschluesseln($klartext);
    }
}

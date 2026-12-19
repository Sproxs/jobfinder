<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Vorschlagsergebnis;
use App\Entity\VorschlagZumTrennen;
use App\Repository\AnzeigeRepository;
use App\Repository\VorschlagZumTrennenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Vorschläge zum Trennen (Glossar, Konzept § 4.4 Punkt 3, § 4.7, #234): Ein Jobsuchender ohne Admin-Rolle schlägt
 * an einer Anzeige seines Treffers vor, sie zu einer eigenen Stelle zu machen; ein Admin trennt (Trennen) oder lehnt
 * ab. Bis dahin bleibt alles, wie es ist.
 *
 * Vorschlagen lässt sich nur eine Anzeige, die auch der Admin sieht und trennen kann: keine manuelle Anzeige (die
 * sieht nur ihr Ersteller, ADR 0007, E6), und nur an einer Stelle mit mindestens zwei Anzeigen anderer Quellen.
 */
final readonly class VorschlaegeZumTrennen
{
    public function __construct(
        private VorschlagZumTrennenRepository $vorschlaege,
        private AnzeigeRepository $anzeigen,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private Trennen $trennen,
    ) {
    }

    public function darfVorschlagen(Anzeige $anzeige, Jobsuchender $jobsuchender): bool
    {
        return !$jobsuchender->istAdmin()
            && !$anzeige->istManuell()
            && \count($anzeige->getStelle()->getAnzeigen()) >= 2;
    }

    /**
     * Legt den Vorschlag an. Hat der Jobsuchende zu dieser Anzeige schon einen (offen oder entschieden), bleibt es bei
     * dem; einen abgelehnten kann er nicht erneut stellen.
     *
     * @return bool true, wenn der Vorschlag neu ist; false, wenn es schon einen gab (vonJobsuchendemZu())
     *
     * @throws VorschlagNichtMoeglich
     */
    public function vorschlagen(Anzeige $anzeige, Jobsuchender $jobsuchender): bool
    {
        if (null !== $this->vorschlaege->vonJobsuchendemZu($jobsuchender, $anzeige)) {
            return false;
        }
        if (!$this->darfVorschlagen($anzeige, $jobsuchender)) {
            throw new VorschlagNichtMoeglich('Diese Anzeige lässt sich nicht vorschlagen. Vorschlagen kann man nur eine Anzeige einer Quelle an einer Stelle mit mindestens zwei solchen Anzeigen.');
        }

        return $this->vorschlaege->anlegen($anzeige, $jobsuchender, $this->uhr->now());
    }

    public function vonJobsuchendemZu(Jobsuchender $jobsuchender, Anzeige $anzeige): ?VorschlagZumTrennen
    {
        return $this->vorschlaege->vonJobsuchendemZu($jobsuchender, $anzeige);
    }

    /**
     * Was der Jobsuchende an seinem Treffer sieht: seine Vorschläge zu den Anzeigen der Stelle, die nach seinem
     * Vorschlag abgetrennten Anzeigen und wo er „Ist eigene Stelle?“ bekommt. Admins schlagen nicht vor, sie trennen.
     */
    public function amTreffer(Sichtung $sichtung): VorschlaegeAmTreffer
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if ($jobsuchender->istAdmin()) {
            return new VorschlaegeAmTreffer();
        }

        $stelle = $sichtung->getStelle();
        $nachAnzeige = [];
        $abgetrennt = [];
        foreach ($this->vorschlaege->vonJobsuchendemAn($jobsuchender, $stelle) as $vorschlag) {
            if ($vorschlag->getAnzeige()->getStelle() === $stelle) {
                $nachAnzeige[(int) $vorschlag->getAnzeige()->getId()] = $vorschlag;
            } elseif (Vorschlagsergebnis::Getrennt === $vorschlag->getErgebnis()) {
                $abgetrennt[] = $vorschlag;
            }
        }

        $vorschlagbar = [];
        foreach ($sichtung->getStellenansicht()->getAnzeigen() as $anzeige) {
            if (!isset($nachAnzeige[(int) $anzeige->getId()]) && $this->darfVorschlagen($anzeige, $jobsuchender)) {
                $vorschlagbar[] = (int) $anzeige->getId();
            }
        }

        return new VorschlaegeAmTreffer($nachAnzeige, $abgetrennt, $vorschlagbar);
    }

    /**
     * Die offenen Vorschläge je Anzeige für die Statusseite, der älteste zuerst.
     *
     * @return list<OffenerVorschlag>
     */
    public function offene(): array
    {
        $offene = [];
        foreach ($this->vorschlaege->offeneJeAnzeige() as $zeile) {
            $anzeige = $this->anzeigen->find($zeile['anzeigeId']);
            if (null !== $anzeige) {
                $offene[] = new OffenerVorschlag($anzeige, $zeile['anzahl'], $zeile['aeltester']);
            }
        }

        return $offene;
    }

    /**
     * Ein Admin trennt die Anzeige wie in der Detailansicht (#233); offene Vorschläge zu ihr gelten danach als
     * getrennt (Trennen).
     *
     * @return Stelle die neue, eigene Stelle der Anzeige
     *
     * @throws TrennenNichtMoeglich
     */
    public function trennen(Anzeige $anzeige, Jobsuchender $admin): Stelle
    {
        return $this->trennen->trennen($anzeige, $admin);
    }

    /**
     * Ein Admin lehnt alle offenen Vorschläge zu dieser Anzeige ab; an der Stelle ändert sich nichts.
     *
     * @return int Zahl der abgelehnten Vorschläge
     */
    public function ablehnen(Anzeige $anzeige): int
    {
        $offene = $this->vorschlaege->offeneZu($anzeige);
        foreach ($offene as $vorschlag) {
            $vorschlag->entscheiden(Vorschlagsergebnis::Abgelehnt);
        }
        $this->entityManager->flush();

        return \count($offene);
    }
}

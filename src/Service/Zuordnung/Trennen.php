<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Vorschlagsergebnis;
use App\Message\NachTrennenSichten;
use App\Repository\SichtungRepository;
use App\Repository\VorschlagZumTrennenRepository;
use App\Service\Sichtung\ManuellAufnehmen;
use App\Service\Sichtung\Sichten;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Trennen (Konzept § 4.4 Punkt 3, #233): Ein Admin trennt eine Anzeige von ihrer Stelle, sofort und für alle. Die
 * Anzeige bekommt eine eigene Stelle mit ihren Angaben (Firma, Titel, Orte, Beschreibung usw.), die alte Stelle
 * berechnet Orte und unbekannte Angaben aus ihren verbliebenen Anzeigen neu (AngabenNachTrennen, Entscheidung 8 des PO);
 * Firma und Titel bleiben. Eine abgetrennte manuelle Anzeige wird an ihrer neuen Stelle Treffer ihres Erstellers.
 *
 * Bestehende Sichtungen und Treffer bleiben samt allem, was an ihnen hängt, an der alten Stelle; ihre Bewertungen
 * gelten als veraltet (Sichtung::istBewertungVeraltet()). Danach sichtet der Worker beide Stellen
 * (NachTrennenSichten).
 *
 * Manuelle Anzeigen anderer verraten sich dabei nicht (ADR 0007, E6): Der Admin trennt nur Anzeigen, die er sieht,
 * an einer Stelle, an der er mindestens zwei Anzeigen sieht; die Angaben, die für alle gelten, kommen nur aus
 * Anzeigen anderer Quellen; trennt er eine eigene manuelle Anzeige, ändert sich für andere nichts.
 *
 * Offene Vorschläge zum Trennen der Anzeige (VorschlaegeZumTrennen, #234) gelten danach als getrennt.
 */
final readonly class Trennen
{
    /** @var array<string, AnzeigeNeuLesen> nach Quelle */
    private array $leser;

    /**
     * @param iterable<AnzeigeNeuLesen> $leser
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SichtungRepository $sichtungen,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
        private Sichten $sichten,
        private ManuellAufnehmen $manuellAufnehmen,
        private VorschlagZumTrennenRepository $vorschlaege,
        #[AutowireIterator(AnzeigeNeuLesen::TAG)]
        iterable $leser,
    ) {
        $nachQuelle = [];
        foreach ($leser as $einer) {
            $nachQuelle[$einer->quelle()] = $einer;
        }
        $this->leser = $nachQuelle;
    }

    /**
     * Ob dieser Jobsuchende die Anzeige trennen darf: ein Admin, der die Anzeige sieht, an einer Stelle, an der er
     * mindestens zwei Anzeigen sieht.
     */
    public function darfTrennen(Anzeige $anzeige, Jobsuchender $jobsuchender): bool
    {
        return $jobsuchender->istAdmin()
            && $anzeige->darfSehen($jobsuchender)
            && \count($anzeige->getStelle()->fuer($jobsuchender)->getAnzeigen()) >= 2;
    }

    /**
     * @return Stelle die neue, eigene Stelle der Anzeige
     *
     * @throws TrennenNichtMoeglich
     */
    public function trennen(Anzeige $anzeige, Jobsuchender $admin): Stelle
    {
        if (!$this->darfTrennen($anzeige, $admin)) {
            throw new TrennenNichtMoeglich('Diese Anzeige lässt sich nicht trennen. Trennen kann nur ein Admin, und die Stelle braucht mindestens zwei Anzeigen.');
        }

        $alt = $anzeige->getStelle();
        $jetzt = $this->uhr->now();

        // Erst alles lesen, dann ändern: Lässt sich eine Anzeige nicht lesen, bleibt alles, wie es ist. Die
        // verbliebenen Anzeigen braucht nur die Neuberechnung der alten Stelle, also nicht bei einer privaten Anzeige.
        $gelesen = $anzeige->istPrivat() ? null : $this->lesen($anzeige);
        $verbliebene = [];
        if (null !== $gelesen) {
            foreach ($alt->getAnzeigen() as $andere) {
                if ($andere !== $anzeige) {
                    $verbliebene[] = $andere;
                }
            }
            // In der Reihenfolge, in der sie zur Stelle kamen
            usort($verbliebene, static fn (Anzeige $a, Anzeige $b): int => [$a->getAbgerufenAm(), $a->getId()] <=> [$b->getAbgerufenAm(), $b->getId()]);
            $verbliebene = array_map($this->lesen(...), $verbliebene);
        }

        $neu = null === $gelesen ? $this->stelleAusManuellerAnzeige($anzeige) : $this->stelleAusAnzeige($anzeige, $gelesen);
        $this->entityManager->persist($neu);
        $anzeige->abtrennen($neu);

        if (null === $gelesen) {
            // Eine private Anzeige trägt nichts zu den Angaben bei, die für alle gelten; nur ihre Orte gehen mit.
            $alt->orteDerAnzeigeAbgeben($anzeige, $neu);
        } else {
            AngabenNachTrennen::neuBerechnen($alt, $verbliebene, $jetzt);
            $alt->nachTrennenNeuBerechnen($jetzt);
        }

        foreach ($this->betroffeneSichtungen($alt, $anzeige) as $sichtung) {
            $sichtung->stelleGetrennt($jetzt);
        }
        // Offene Vorschläge zum Trennen dieser Anzeige sind damit erledigt, auch wenn der Admin ohne sie trennt (#234)
        foreach ($this->vorschlaege->offeneZu($anzeige) as $vorschlag) {
            $vorschlag->entscheiden(Vorschlagsergebnis::Getrennt);
        }

        $this->entityManager->flush();
        if (null === $gelesen) {
            // Eine manuelle Anzeige macht die Sichtung ihres Erstellers an ihrer neuen Stelle dauerhaft zum Treffer bei
            // „Neu“, wie beim Hinzufügen (§ 4.3); sein Treffer an der alten Stelle bleibt dort. Eine Anzeige aus einer
            // Mail wird für ihren Empfänger gesichtet wie beim Einlesen.
            $eigentuemer = $anzeige->getHinzugefuegtVon() ?? throw new \LogicException('Eine private Anzeige hat einen Jobsuchenden.');
            $sichtung = $this->sichten->stelleSichtenFuer($eigentuemer, $neu);
            if ($anzeige->istManuell()) {
                $this->manuellAufnehmen->aufnehmen($sichtung);
            }
        }
        $this->bus->dispatch(new NachTrennenSichten(
            $alt->getId() ?? throw new \LogicException('Die alte Stelle ist gespeichert.'),
            $neu->getId() ?? throw new \LogicException('Die neue Stelle ist gespeichert.'),
        ));

        return $neu;
    }

    /**
     * Wie beim Zuordnen einer neuen Stelle: Firma, Titel und Angaben aus der Anzeige, erstmals gesehen beim ersten
     * Abruf, zuletzt gesehen wie die Anzeige.
     */
    private function stelleAusAnzeige(Anzeige $anzeige, NormalisierteAnzeige $gelesen): Stelle
    {
        $stelle = new Stelle($gelesen->firma, $gelesen->titel, $anzeige->getAbgerufenAm());
        $stelle->gesehen($anzeige->getZuletztGesehen());
        AngabenErgaenzen::aus($stelle, $gelesen, $anzeige->getAbgerufenAm());
        if (!$anzeige->istAktiv()) {
            $stelle->alsNichtMehrAusgeschriebenMarkieren($anzeige->getVerschwundenSeit() ?? $anzeige->getZuletztGesehen());
        }

        return $stelle;
    }

    /**
     * Wie beim Zuordnen einer privaten Anzeige zu einer neuen Stelle: Firma und Titel der Anzeige stehen an der
     * Stelle (Fingerprint), für alle anderen ist sie von Anfang an nicht ausgeschrieben (§ 4.4 Punkt 4, B2).
     */
    private function stelleAusManuellerAnzeige(Anzeige $anzeige): Stelle
    {
        $stelle = new Stelle(
            $anzeige->getFirma() ?? $anzeige->getStelle()->getFirma(),
            $anzeige->getTitel() ?? $anzeige->getStelle()->getTitel(),
            $anzeige->getAbgerufenAm(),
        );
        $stelle->alsNichtMehrAusgeschriebenMarkieren($anzeige->getAbgerufenAm());

        return $stelle;
    }

    private function lesen(Anzeige $anzeige): NormalisierteAnzeige
    {
        $gelesen = ($this->leser[$anzeige->getQuelle()] ?? null)?->neuLesen($anzeige);
        if (null === $gelesen) {
            throw new TrennenNichtMoeglich(\sprintf('Die Anzeige %s der Quelle „%s“ lässt sich nicht neu lesen; deshalb bleibt die Stelle, wie sie ist.', $anzeige->getExterneId(), $anzeige->getQuelle()));
        }

        return $gelesen;
    }

    /**
     * Wessen Stelle sich geändert hat: Bei einer Anzeige anderer Quelle alle mit einer Sichtung der alten Stelle, bei
     * einer privaten Anzeige nur ihr Jobsuchender; für alle anderen ändert sich dann nichts (E6).
     *
     * @return list<Sichtung>
     */
    private function betroffeneSichtungen(Stelle $alt, Anzeige $anzeige): array
    {
        $kriterien = ['stelle' => $alt];
        if ($anzeige->istPrivat()) {
            $kriterien['jobsuchender'] = $anzeige->getHinzugefuegtVon();
        }

        return $this->sichtungen->findBy($kriterien);
    }
}

<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Versandmodus;
use App\Message\AutomatischeBewerbungAnstossen;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Repository\BewertungRepository;
use App\Service\Bewerbungsadresse\Abrufkontingent;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use App\Service\Bewerbungsadresse\PassenderTreffer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Welche Treffer automatisch vorbereitet werden (Konzept § 4.12, Ablauf 1 bis 3, #304), und das Anstoßen:
 *
 * - **Welche Treffer:** bei Konten, die freigegeben sind, nicht ruhen (Löschfrist, wartend) und den Versand eingeschaltet
 *   haben (Probelauf oder echt): Treffer bei „Neu“ mit Score der aktuellen Bewertung ab der Schwelle des Jobsuchenden und
 *   alle Treffer bei „Interessant“, ohne Mindest-Score. Nur ausgeschriebene Stellen, nur Treffer ohne automatische
 *   Bewerbung.
 * - **Ältere Treffer** (E6, F8 aus #325): Ein Treffer bei „Neu“, der vor dem Einschalten entstand (`trefferSeit` vor
 *   `versandEingeschaltetAm`), kommt erst in Frage, wenn er eine Bewerbungsadresse hat, erkannt oder eigene Angabe
 *   (Bewerbungsadressen::amTreffer()); sonst entstünden auf einen Schlag viele Anschreiben, die niemand verschicken kann.
 *   Neue Treffer werden auch ohne Adresse vorbereitet.
 * - **Reihenfolge** (Festlegung 6): „Interessant“ zuerst, danach der höhere Score (ohne Bewertung zuletzt), alte und neue
 *   Treffer zusammen.
 * - **Vorbereiten ohne Tagesgrenze:** Jeder ausgewählte Treffer wird angestoßen; nur das Tageslimit für Anschreiben hält
 *   die Vorbereitung an, der Rest folgt am nächsten Tag (AutomatischeBewerbungenFortsetzen, #302).
 * - **Adresse vor dem Text** (Ablauf 2): Vor dem Anstoßen wird die Originalanzeige abgerufen, wenn der Anzeigentext keine
 *   Bewerbungsadresse nennt (höchstens einmal je Anzeige, Originalanzeigenabruf); so ist die Suche fertig, bevor der
 *   Versand die Adresse braucht.
 * - **Nicht angestoßen** wird bei einem Konto, für das sich gerade nichts vorbereiten lässt
 *   (Bewerbungsvorbereitung::kontoSperrgrund(), etwa ohne gültigen eigenen API-Key), und für einen Treffer, an dessen
 *   Anschreiben die KI gerade schreibt; beides holt ein späterer Lauf nach.
 * - **Nach „Interessant“** stößt der Wechsel die Bewerbung sofort an (nachInteressant()), über eine eigene Message an den
 *   Worker.
 *
 * Ins Log kommen nur IDs und Zahlen.
 */
final readonly class Bewerbungsauswahl
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AutomatischeBewerbungRepository $bewerbungen,
        private AnschreibenRepository $anschreiben,
        private BewertungRepository $bewertungen,
        private Bewerbungsvorbereitung $vorbereitung,
        private Originalanzeigenabruf $originalanzeigen,
        private Bewerbungsadressen $adressen,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Ob das Konto gerade automatisch bewirbt: freigegeben, nicht ruhend, Versand eingeschaltet.
     */
    public static function kontoBewirbt(Jobsuchender $jobsuchender): bool
    {
        return $jobsuchender->istAutomatischBewerbenFreigegeben()
            && !$jobsuchender->ruht()
            && $jobsuchender->getVersand()->istEingeschaltet()
            && null !== $jobsuchender->getVersandEingeschaltetAm();
    }

    /**
     * Ob der Treffer automatisch vorbereitet wird (ohne Blick darauf, ob er schon eine automatische Bewerbung hat). Ein
     * Treffer bei „Neu“ von vor dem Einschalten nur mit Bewerbungsadresse (F8).
     *
     * @param ?int $score Score der aktuellen Bewertung; null = nicht bewertet
     */
    public function kommtInFrage(Sichtung $sichtung, ?int $score): bool
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if (!self::kontoBewirbt($jobsuchender) || !PassenderTreffer::ist($sichtung, $score) || !$sichtung->getStellenansicht()->istAusgeschrieben()) {
            return false;
        }
        if (Bewerbungsstand::Interessant === $sichtung->getBewerbungsstand()) {
            return true;
        }
        $trefferSeit = $sichtung->getTrefferSeit();
        if (null !== $trefferSeit && $trefferSeit >= $jobsuchender->getVersandEingeschaltetAm()) {
            return true;
        }

        return null !== $this->adressen->amTreffer($sichtung)->wirksam();
    }

    /**
     * Warum für das Konto gerade nichts vorbereitet wird, obwohl der Versand eingeschaltet ist; null, wenn es geht.
     */
    public function kontoSperrgrund(Jobsuchender $jobsuchender): ?string
    {
        return $this->vorbereitung->kontoSperrgrund($jobsuchender);
    }

    /**
     * Die Treffer, die jetzt angestoßen würden, in der Reihenfolge aus Festlegung 6.
     *
     * @return list<Sichtung>
     */
    public function auswaehlen(): array
    {
        /** @var list<Sichtung> $kandidaten */
        $kandidaten = $this->entityManager->createQuery(
            'SELECT s, j FROM '.Sichtung::class.' s JOIN s.jobsuchender j
             WHERE s.istTreffer = true AND s.bewerbungsstand IN (:offen)
               AND j.automatischBewerbenFreigegebenAm IS NOT NULL AND j.versand IN (:eingeschaltet) AND j.versandEingeschaltetAm IS NOT NULL
               AND NOT EXISTS (SELECT b.id FROM '.AutomatischeBewerbung::class.' b WHERE b.sichtung = s)
             ORDER BY s.id',
        )
            ->setParameter('offen', [Bewerbungsstand::Neu, Bewerbungsstand::Interessant])
            ->setParameter('eingeschaltet', [Versandmodus::Probelauf, Versandmodus::Echt])
            ->getResult();

        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $kandidaten));
        $scores = [];
        $ausgewaehlt = [];
        foreach ($kandidaten as $sichtung) {
            $score = ($bewertungen[(int) $sichtung->getId()] ?? null)?->getScore();
            if ($this->kommtInFrage($sichtung, $score)) {
                $ausgewaehlt[] = $sichtung;
                $scores[(int) $sichtung->getId()] = $score ?? -1;
            }
        }
        usort($ausgewaehlt, static fn (Sichtung $a, Sichtung $b): int => [Bewerbungsstand::Interessant === $b->getBewerbungsstand(), $scores[(int) $b->getId()], (int) $a->getId()]
            <=> [Bewerbungsstand::Interessant === $a->getBewerbungsstand(), $scores[(int) $a->getId()], (int) $b->getId()]);

        return $ausgewaehlt;
    }

    /**
     * Stößt für alle ausgewählten Treffer die Vorbereitung an, vorher die Suche in der Originalanzeige. Jeder Abruf
     * verbraucht einen aus dem Kontingent des Laufs; ist es erschöpft, endet die Auswahl, der Rest folgt beim nächsten.
     *
     * @return int so viele Vorbereitungen angestoßen
     */
    public function laufen(Abrufkontingent $kontingent): int
    {
        $angestossen = 0;
        /** @var array<int, ?string> $sperrgruende */
        $sperrgruende = [];
        foreach ($this->auswaehlen() as $sichtung) {
            $kontoId = (int) $sichtung->getJobsuchender()->getId();
            if (!\array_key_exists($kontoId, $sperrgruende)) {
                $sperrgruende[$kontoId] = $this->vorbereitung->kontoSperrgrund($sichtung->getJobsuchender());
            }
            if (null !== $sperrgruende[$kontoId]) {
                continue;
            }
            if ($kontingent->istErschoepft()) {
                break;
            }
            $ausgang = $this->anstossen($sichtung);
            if (null === $ausgang) {
                continue;
            }
            ++$angestossen;
            if ($ausgang) {
                $kontingent->verbrauchen();
            }
        }
        if ($angestossen > 0) {
            $this->logger->info('Automatisch bewerben: {anzahl} Vorbereitungen angestoßen.', ['anzahl' => $angestossen]);
        }

        return $angestossen;
    }

    /**
     * Nach einem Wechsel auf „Interessant“ (Bewerbungsstandwechsel): Bewirbt das Konto automatisch und hat der Treffer
     * noch keine automatische Bewerbung, geht sie sofort an den Worker (AutomatischeBewerbungAnstossen).
     */
    public function nachInteressant(Sichtung $sichtung): void
    {
        if (Bewerbungsstand::Interessant !== $sichtung->getBewerbungsstand()
            || !self::kontoBewirbt($sichtung->getJobsuchender())
            || null !== $this->bewerbungen->vonSichtung($sichtung)) {
            return;
        }
        $this->bus->dispatch(new AutomatischeBewerbungAnstossen((int) $sichtung->getId()));
    }

    /**
     * Stößt die Vorbereitung eines einzelnen Treffers an, wenn er noch in Frage kommt (im Worker nach „Interessant“).
     *
     * @return bool ob angestoßen
     */
    public function einzelnAnstossen(Sichtung $sichtung): bool
    {
        $score = ($this->bewertungen->aktuelleVonSichtungen([(int) $sichtung->getId()])[(int) $sichtung->getId()] ?? null)?->getScore();
        if (!$this->kommtInFrage($sichtung, $score)
            || null !== $this->bewerbungen->vonSichtung($sichtung)
            || null !== $this->vorbereitung->kontoSperrgrund($sichtung->getJobsuchender())) {
            return false;
        }

        return null !== $this->anstossen($sichtung);
    }

    /**
     * Sucht die Bewerbungsadresse in der Originalanzeige (wenn nötig) und stößt die Vorbereitung an.
     *
     * @return ?bool null = nicht angestoßen (die KI schreibt gerade am Anschreiben); sonst, ob dafür eine Seite der
     *               Firma angefragt wurde
     */
    private function anstossen(Sichtung $sichtung): ?bool
    {
        if (true === $this->anschreiben->vonSichtung($sichtung)?->entwurfLaeuft($this->uhr->now())) {
            return null;
        }
        $ausgang = $this->originalanzeigen->fuerTreffer($sichtung);
        $this->entityManager->flush();
        $this->vorbereitung->anstossen($sichtung);
        $this->logger->info('Automatische Bewerbung für Sichtung {sichtung} angestoßen.', ['sichtung' => $sichtung->getId()]);

        return $ausgang->istAbruf();
    }
}

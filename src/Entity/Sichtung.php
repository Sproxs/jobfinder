<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SichtungRepository;
use App\Service\Bewerbung\BeworbenAm;
use App\Service\Sichtung\Sichtungsaenderung;
use App\Service\Sichtung\Sichtungsergebnis;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ergebnis der Prüfung einer Stelle gegen die aktiven Suchprofile eines Jobsuchenden, mit den Gründen, an
 * denen sie gescheitert ist (Konzept § 4.5, § 5). Genau eine pro Jobsuchendem und Stelle. Ein Treffer trägt
 * den Bewerbungsstand; die Regeln beim neuen Sichten stecken in ergebnisUebernehmen().
 *
 * @phpstan-import-type Filtergrund from Sichtungsergebnis
 */
#[ORM\Entity(repositoryClass: SichtungRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_sichtung_jobsuchender_stelle', columns: ['jobsuchender_id', 'stelle_id'])]
#[ORM\Index(name: 'idx_sichtung_stelle', columns: ['stelle_id'])]
class Sichtung
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Stelle $stelle;

    #[ORM\Column]
    private bool $istTreffer = false;

    /** Per „trotzdem aufnehmen“ dauerhaft Treffer, egal was das Sichten ergibt */
    #[ORM\Column]
    private bool $manuellAufgenommen = false;

    /** @var list<int> IDs der Suchprofile, die die Stelle beim letzten Sichten bestanden hat */
    #[ORM\Column(type: Types::JSON)]
    private array $bestandeneSuchprofile = [];

    /** @var list<Filtergrund> pro gescheitertem Suchprofil */
    #[ORM\Column(type: Types::JSON)]
    private array $filtergruende = [];

    /** Luftlinie vom Wohnort zum nächstgelegenen Ort der Stelle in ganzen km; null ohne Wohnort oder Koordinaten */
    #[ORM\Column(nullable: true)]
    private ?int $entfernungKm = null;

    #[ORM\Column]
    private \DateTimeImmutable $gesichtetAm;

    /** Seit wann die Sichtung (zuletzt) Treffer ist; null = kein Treffer */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $trefferSeit = null;

    /**
     * Wann der Treffer für die Tagesmail geprüft wurde (Konzept § 4.8, #260); null = noch nicht. Jeder Treffer wird
     * einmal geprüft und kommt danach nie wieder in die Mail, auch nicht nach einer neuen Bewertung oder wenn er
     * zurückfällt und wieder Treffer wird. Gesetzt wird es per SQL (SichtungRepository::alsFuerTagesmailGeprueftVermerken).
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $tagesmailGeprueftAm = null;

    /**
     * Wann die Tagesmail zuletzt eine Funkstille an diesem Treffer gemeldet hat (Konzept § 4.8, #264); null = nie. Eine
     * Funkstille, die nach dieser Meldung geendet und neu begonnen hat, meldet die nächste Tagesmail
     * (Funkstille::zuMelden()). Gesetzt
     * wird es per SQL (SichtungRepository::funkstilleAlsGemeldetVermerken).
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $funkstilleGemeldetAm = null;

    /** Null, solange die Sichtung nie Treffer war. Bleibt stehen, wenn ein Treffer zurückfällt. */
    #[ORM\Column(length: 20, nullable: true, enumType: Bewerbungsstand::class)]
    private ?Bewerbungsstand $bewerbungsstand = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $standGeaendertAm = null;

    /** Optional und nur im Stand „Verworfen“ (Konzept § 4.5) */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $verwerfgrund = null;

    /** Freitext des Jobsuchenden zum Treffer, ohne Verlauf (Konzept § 4.5) */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notizen = null;

    /**
     * Wann ein Admin zuletzt eine Anzeige von der Stelle abgetrennt hat, die dieser Jobsuchende sieht (Konzept § 4.4
     * Punkt 3, #233); null = nie. Eine ältere Bewertung gilt dann als veraltet. Gilt je Jobsuchendem, damit das
     * Abtrennen einer manuellen Anzeige nur bei ihrem Ersteller etwas zeigt, nicht bei anderen (ADR 0007, E6).
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $stelleGetrenntAm = null;

    /**
     * Eigene Bewerbungsadresse des Jobsuchenden an diesem Treffer (#299, Konzept § 4.12): geht der im Anzeigentext
     * erkannten vor. Verschlüsselt wie Ansprechpartner (ADR 0006, ADR 0010 B3); null bei entfernter oder ohne eigene
     * Angabe. An eine eigene Adresse verschickt der Jobfinder wie an eine erkannte (vom PO am 30.12.2026 entschieden).
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bewerbungsadresse = null;

    /**
     * Wann der Jobsuchende die Bewerbungsadresse zuletzt geändert oder entfernt hat (#299); null = keine eigene Angabe,
     * es gilt die erkannte. Gesetzt bei leerer `bewerbungsadresse` = entfernt.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bewerbungsadresseGeaendertAm = null;

    /**
     * Eigenes Datum „Beworben am“ (#330, Konzept § 4.11): geht in der Tabelle der Bewerbungen dem automatischen aus
     * dem Verlauf vor (Anzeige und Sortierung); null = automatisch. Funkstille und 90-Tage-Regel rechnen weiter mit den
     * Standwechseln (F7). Entfällt, wenn der Treffer von „Neu“ oder „Gemerkt“ erneut zur Bewerbung wird.
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $beworbenAmEigen = null;

    /**
     * Wann die Ansprechpartner aus dem Anzeigentext für diesen Treffer berücksichtigt wurden (#331, F12); null = noch
     * nicht. Danach legt die KI hier nie wieder einen an: Bearbeitete bleiben, gelöschte kommen nicht wieder.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ansprechpartnerAusAnzeigeAm = null;

    /**
     * Wann der Jobsuchende „Bewerben“ getippt hat (#344, Konzept § 4.12); null = kein Wunsch. Dann bewirbt sich der
     * Jobfinder ohne Mindest-Score, vor den übrigen und ohne Abstand. Entfällt mit „Stoppen“ und wenn der Treffer
     * „Neu“ und „Gemerkt“ verlässt.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bewerbenGewuenschtAm = null;

    /**
     * Wann „Stoppen“ oder „Verwerfen“ eine noch nicht verschickte automatische Bewerbung angehalten hat (#344); null =
     * nicht gestoppt. Sie geht dann nicht raus, und die Automatik fasst den Treffer nicht mehr an, bis er „Bewerben“
     * tippt.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bewerbungGestopptAm = null;

    /**
     * Wann der Jobsuchende nach „Bewerben“ bestätigt hat, dass er sich trotz einer früheren Bewerbung an dieselbe Firma in
     * den letzten 90 Tagen bewirbt (#344); null = nicht bestätigt. Gilt nur für Bewerbungen vor diesem Zeitpunkt.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firmaBestaetigtAm = null;

    /** @var Collection<int, StandVerlauf> */
    #[ORM\OneToMany(targetEntity: StandVerlauf::class, mappedBy: 'sichtung', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['am' => 'ASC', 'id' => 'ASC'])]
    private Collection $verlauf;

    public function __construct(Jobsuchender $jobsuchender, Stelle $stelle, \DateTimeImmutable $gesichtetAm)
    {
        $this->jobsuchender = $jobsuchender;
        $this->stelle = $stelle;
        $this->gesichtetAm = $gesichtetAm;
        $this->verlauf = new ArrayCollection();
    }

    /**
     * Übernimmt das Ergebnis eines (neuen) Sichtens nach den Regeln aus Konzept § 4.5:
     * - Bestanden und noch kein Treffer: neuer Treffer auf „Neu“, mit Treffer-seit und Verlaufseintrag.
     * - Nicht bestanden, Treffer bei „Neu“ und nicht manuell aufgenommen: fällt zur Sichtung zurück,
     *   Stand und Verlauf bleiben.
     * - Ein Treffer ab „Gemerkt“ oder ein manuell aufgenommener bleibt Treffer; erfuelltSuchprofile()
     *   zeigt dann, dass er die Suchprofile nicht mehr erfüllt.
     */
    public function ergebnisUebernehmen(Sichtungsergebnis $ergebnis, \DateTimeImmutable $am): Sichtungsaenderung
    {
        $this->bestandeneSuchprofile = $ergebnis->bestandeneSuchprofile;
        $this->filtergruende = $ergebnis->filtergruende;
        $this->entfernungKm = $ergebnis->entfernungKm;
        $this->gesichtetAm = $am;

        if ($ergebnis->istBestanden() && !$this->istTreffer) {
            $this->zumTrefferMachen($am);

            return Sichtungsaenderung::NeuerTreffer;
        }

        if (!$ergebnis->istBestanden() && $this->istTreffer && !$this->manuellAufgenommen && Bewerbungsstand::Neu === $this->bewerbungsstand) {
            $this->istTreffer = false;
            $this->trefferSeit = null;

            return Sichtungsaenderung::Zurueckgefallen;
        }

        return Sichtungsaenderung::Keine;
    }

    /**
     * „Trotzdem aufnehmen“: Die Sichtung wird dauerhaft Treffer. Ein neuer Treffer startet bei „Neu“.
     */
    public function manuellAufnehmen(\DateTimeImmutable $am): void
    {
        $this->manuellAufgenommen = true;

        if (!$this->istTreffer) {
            $this->zumTrefferMachen($am);
        }
    }

    /**
     * Frei wechselbar zwischen allen Ständen; jeder Wechsel kommt in den Verlauf. Nur für Treffer.
     *
     * Einen Verwerfgrund gibt es nur beim Wechsel auf „Verworfen“, er ist optional (Ränder abgeschnitten, leer =
     * keiner). Erneutes Verwerfen ersetzt ihn ohne Verlaufseintrag; ein Wechsel weg von „Verworfen“ entfernt ihn.
     */
    public function standWechseln(Bewerbungsstand $nach, \DateTimeImmutable $am, ?string $verwerfgrund = null): void
    {
        if (!$this->istTreffer) {
            throw new \LogicException('Nur ein Treffer hat einen Bewerbungsstand.');
        }

        $verwerfgrund = null === $verwerfgrund ? '' : trim($verwerfgrund);
        if ('' !== $verwerfgrund && Bewerbungsstand::Verworfen !== $nach) {
            throw new \InvalidArgumentException('Einen Verwerfgrund gibt es nur beim Wechsel auf „Verworfen“.');
        }

        $this->standSetzen($nach, $am);
        $this->verwerfgrund = '' === $verwerfgrund ? null : $verwerfgrund;
    }

    /**
     * Notizen sind ein Freitextfeld ohne Verlauf (Konzept § 4.5): Der neue Text ersetzt den bisherigen. Ränder
     * werden abgeschnitten, leer = keine Notizen.
     */
    public function notizenSetzen(?string $notizen): void
    {
        $notizen = null === $notizen ? '' : trim($notizen);
        $this->notizen = '' === $notizen ? null : $notizen;
    }

    /**
     * Eigene Bewerbungsadresse setzen (verschlüsselt) oder mit null entfernen; beides geht der erkannten vor (#299).
     */
    public function bewerbungsadresseSetzen(?string $verschluesselt, \DateTimeImmutable $am): void
    {
        $this->bewerbungsadresse = $verschluesselt;
        $this->bewerbungsadresseGeaendertAm = $am;
    }

    /**
     * Eigene Angabe verwerfen: Es gilt wieder die im Anzeigentext erkannte Bewerbungsadresse (#299).
     */
    public function bewerbungsadresseZuruecksetzen(): void
    {
        $this->bewerbungsadresse = null;
        $this->bewerbungsadresseGeaendertAm = null;
    }

    /** Die eigene Bewerbungsadresse, verschlüsselt; null = entfernt oder keine eigene Angabe */
    public function getBewerbungsadresse(): ?string
    {
        return $this->bewerbungsadresse;
    }

    public function getBewerbungsadresseGeaendertAm(): ?\DateTimeImmutable
    {
        return $this->bewerbungsadresseGeaendertAm;
    }

    /**
     * Eigenes Datum „Beworben am“ setzen oder mit null das automatische wiederherstellen (#330). Ohne Verlaufseintrag
     * und ohne Standwechsel. Ob der Tag in der Zukunft liegt, prüft der Aufrufer (BeworbenAmEingabe).
     *
     * @throws \LogicException wenn der Treffer keine Bewerbung ist (istBewerbung)
     */
    public function beworbenAmAendern(?\DateTimeImmutable $tag): void
    {
        if (!$this->istBewerbung()) {
            throw new \LogicException('Nur eine Bewerbung hat ein Datum „Beworben am“.');
        }

        $this->beworbenAmEigen = $tag;
    }

    public function getAnsprechpartnerAusAnzeigeAm(): ?\DateTimeImmutable
    {
        return $this->ansprechpartnerAusAnzeigeAm;
    }

    public function ansprechpartnerAusAnzeigeBeruecksichtigt(\DateTimeImmutable $am): void
    {
        $this->ansprechpartnerAusAnzeigeAm ??= $am;
    }

    public function getBewerbenGewuenschtAm(): ?\DateTimeImmutable
    {
        return $this->bewerbenGewuenschtAm;
    }

    public function istBewerbenGewuenscht(): bool
    {
        return null !== $this->bewerbenGewuenschtAm;
    }

    public function getBewerbungGestopptAm(): ?\DateTimeImmutable
    {
        return $this->bewerbungGestopptAm;
    }

    public function istBewerbungGestoppt(): bool
    {
        return null !== $this->bewerbungGestopptAm;
    }

    public function getFirmaBestaetigtAm(): ?\DateTimeImmutable
    {
        return $this->firmaBestaetigtAm;
    }

    /**
     * „Bewerben“ (#344): Der Wunsch gilt ab jetzt, ein Stopp ist aufgehoben. Mit $firmaBestaetigt hat der Jobsuchende die
     * Rückfrage zu einer früheren Bewerbung an dieselbe Firma bestätigt; ohne bleibt eine frühere Bestätigung stehen.
     *
     * @throws \LogicException wenn der Treffer nicht auf „Neu“ oder „Gemerkt“ steht
     */
    public function bewerbenWuenschen(\DateTimeImmutable $am, bool $firmaBestaetigt = false): void
    {
        if (!\in_array($this->bewerbungsstand, [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true)) {
            throw new \LogicException('„Bewerben“ gibt es nur bei „Neu“ und „Gemerkt“.');
        }
        $this->bewerbenGewuenschtAm = $am;
        $this->bewerbungGestopptAm = null;
        if ($firmaBestaetigt) {
            $this->firmaBestaetigtAm = $am;
        }
    }

    /**
     * „Stoppen“ und „Verwerfen“ (#344): Die automatische Bewerbung geht nicht raus, die Automatik fasst den Treffer nicht
     * mehr an; Wunsch und Bestätigung entfallen.
     */
    public function bewerbungStoppen(\DateTimeImmutable $am): void
    {
        $this->bewerbungGestopptAm = $am;
        $this->bewerbenGewuenschtAm = null;
        $this->firmaBestaetigtAm = null;
    }

    /** Das eigene Datum „Beworben am“; null = automatisch */
    public function getBeworbenAmEigen(): ?\DateTimeImmutable
    {
        return $this->beworbenAmEigen;
    }

    /**
     * Ob der Treffer eine Bewerbung ist (Glossar: ein Treffer ab „Beworben“), so wie die Tabelle der Bewerbungen sie
     * führt (#329, SichtungRepository::bewerbungen): eine laufende Bewerbung oder „Absage“/„Verworfen“ nach einer
     * laufenden Bewerbung. Ein Treffer zurück auf „Neu“ oder „Gemerkt“ ist keine (#330).
     */
    public function istBewerbung(): bool
    {
        if (\in_array($this->bewerbungsstand, BeworbenAm::LAUFEND, true)) {
            return true;
        }

        return \in_array($this->bewerbungsstand, [Bewerbungsstand::Absage, Bewerbungsstand::Verworfen], true)
            && null !== $this->beworbenAmAutomatisch();
    }

    /**
     * „Beworben am“ aus dem Verlauf (BeworbenAm, F2); null, wenn der Treffer nie eine laufende Bewerbung war.
     */
    public function beworbenAmAutomatisch(): ?\DateTimeImmutable
    {
        return BeworbenAm::aus(array_map(
            static fn (StandVerlauf $v): array => [$v->getVon(), $v->getNach(), $v->getAm()],
            $this->getVerlauf(),
        ));
    }

    /**
     * Ob die Stelle beim letzten Sichten mindestens ein aktives Suchprofil bestanden hat. Bei einem Treffer
     * heißt false: „erfüllt Suchprofile nicht mehr“ (oder nie, wenn manuell aufgenommen).
     */
    public function erfuelltSuchprofile(): bool
    {
        return [] !== $this->bestandeneSuchprofile;
    }

    private function zumTrefferMachen(\DateTimeImmutable $am): void
    {
        $this->istTreffer = true;
        $this->trefferSeit = $am;
        $this->standSetzen(Bewerbungsstand::Neu, $am);
    }

    private function standSetzen(Bewerbungsstand $nach, \DateTimeImmutable $am): void
    {
        if ($nach === $this->bewerbungsstand) {
            return;
        }

        // Erneut zur Bewerbung aus „Neu“ oder „Gemerkt“: Das eigene „Beworben am“ gehörte zur vorigen (#330)
        if (\in_array($this->bewerbungsstand, BeworbenAm::VORHER, true) && \in_array($nach, BeworbenAm::LAUFEND, true)) {
            $this->beworbenAmEigen = null;
        }

        // Der Wunsch „Bewerben“ gilt nur bei „Neu“ und „Gemerkt“ (#344)
        if (!\in_array($nach, [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true)) {
            $this->bewerbenGewuenschtAm = null;
            $this->firmaBestaetigtAm = null;
        }

        $this->verlauf->add(new StandVerlauf($this, $this->bewerbungsstand, $nach, $am));
        $this->bewerbungsstand = $nach;
        $this->standGeaendertAm = $am;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getStelle(): Stelle
    {
        return $this->stelle;
    }

    /**
     * Die Stelle, wie der Jobsuchende dieser Sichtung sie sieht (ohne manuelle Anzeigen anderer, ADR 0007).
     */
    public function getStellenansicht(): Stellenansicht
    {
        return $this->stelle->fuer($this->jobsuchender);
    }

    public function istTreffer(): bool
    {
        return $this->istTreffer;
    }

    public function istManuellAufgenommen(): bool
    {
        return $this->manuellAufgenommen;
    }

    /**
     * @return list<int>
     */
    public function getBestandeneSuchprofile(): array
    {
        return $this->bestandeneSuchprofile;
    }

    /**
     * @return list<Filtergrund>
     */
    public function getFiltergruende(): array
    {
        return $this->filtergruende;
    }

    public function getEntfernungKm(): ?int
    {
        return $this->entfernungKm;
    }

    /**
     * Kein Ort der Stelle, den der Jobsuchende sieht, hat Koordinaten: Die Entfernung ist unbekannt, und die Stelle
     * gilt beim Sichten als im Umkreis (Konzept § 4.5).
     */
    public function istOrtOhneKoordinaten(): bool
    {
        return !array_any($this->getStellenansicht()->getOrte(), static fn (StellenOrt $ort): bool => $ort->hatKoordinaten());
    }

    /**
     * Ein Admin hat eine Anzeige abgetrennt, die zur Stelle gehörte, wie dieser Jobsuchende sie sieht.
     */
    public function stelleGetrennt(\DateTimeImmutable $am): void
    {
        $this->stelleGetrenntAm = $am;
    }

    public function getStelleGetrenntAm(): ?\DateTimeImmutable
    {
        return $this->stelleGetrenntAm;
    }

    /**
     * Eine Bewertung von diesem Zeitpunkt ist veraltet, weil danach eine Anzeige von der Stelle abgetrennt wurde.
     */
    public function istBewertungVeraltet(\DateTimeImmutable $bewertetAm): bool
    {
        return null !== $this->stelleGetrenntAm && $bewertetAm < $this->stelleGetrenntAm;
    }

    public function getGesichtetAm(): \DateTimeImmutable
    {
        return $this->gesichtetAm;
    }

    public function getTrefferSeit(): ?\DateTimeImmutable
    {
        return $this->trefferSeit;
    }

    public function getTagesmailGeprueftAm(): ?\DateTimeImmutable
    {
        return $this->tagesmailGeprueftAm;
    }

    public function getFunkstilleGemeldetAm(): ?\DateTimeImmutable
    {
        return $this->funkstilleGemeldetAm;
    }

    public function getBewerbungsstand(): ?Bewerbungsstand
    {
        return $this->bewerbungsstand;
    }

    public function getStandGeaendertAm(): ?\DateTimeImmutable
    {
        return $this->standGeaendertAm;
    }

    public function getVerwerfgrund(): ?string
    {
        return $this->verwerfgrund;
    }

    public function getNotizen(): ?string
    {
        return $this->notizen;
    }

    /**
     * @return list<StandVerlauf> ältester zuerst
     */
    public function getVerlauf(): array
    {
        return array_values($this->verlauf->toArray());
    }
}

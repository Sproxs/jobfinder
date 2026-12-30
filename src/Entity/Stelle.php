<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\StelleRepository;
use App\Service\Zuordnung\Normalisierung;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine tatsächlich offene Position bei einer Firma (Konzept § 5). Kann an mehreren Orten
 * ausgeschrieben sein und mehrere Anzeigen haben. Normalisierte Firma, normalisierter Titel und
 * Fingerprint werden bei jeder Änderung von Firma oder Titel neu gesetzt (§ 4.4 Punkt 2).
 * Global, nicht pro Jobsuchendem.
 *
 * Manuelle Anzeigen sind privat (ADR 0007, E6; § 4.4): Die Felder und Methoden dieser Klasse beschreiben die Stelle,
 * wie sie für alle gilt, also nur aus den Anzeigen anderer Quellen; das gilt auch für „nicht mehr ausgeschrieben“
 * (§ 4.4 Punkt 4, B2), getOrte() und getAnzeigen(). Wie ein bestimmter Jobsuchender die Stelle sieht, mit seinen
 * eigenen manuellen Anzeigen und deren Angaben, liefert fuer().
 *
 * Was die Kommentare hier für manuelle Anzeigen sagen, gilt für jede private Anzeige, also auch für Anzeigen aus
 * Mails mit ihrem Empfänger (Konzept § 4.4 „Private Anzeigen“, #251); „andere Quelle als ‚manuell‘“ heißt „nicht
 * privat“ (Anzeige::istPrivat()).
 */
#[ORM\Entity(repositoryClass: StelleRepository::class)]
#[ORM\Index(name: 'idx_stelle_fingerprint', columns: ['fingerprint'])]
class Stelle
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * SHA-256 aus normalisierter Firma und normalisiertem Titel, ohne Ort. Nicht eindeutig:
     * Eine getrennte Anzeige bekommt eine eigene Stelle mit demselben Fingerprint.
     */
    #[ORM\Column(length: 64)]
    private string $fingerprint;

    #[ORM\Column(type: Types::TEXT)]
    private string $firma;

    #[ORM\Column(type: Types::TEXT)]
    private string $titel;

    #[ORM\Column(type: Types::TEXT)]
    private string $firmaNormalisiert;

    #[ORM\Column(type: Types::TEXT)]
    private string $titelNormalisiert;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $beschreibung = null;

    /**
     * Seit wann die Stelle ihre Beschreibung hat. Damit bleibt für einen Jobsuchenden die Beschreibung seiner
     * manuellen Anzeige, wenn er sie schon kannte, bevor die Stelle eine bekam (§ 4.4, siehe fuer()). null = von
     * Anfang an oder keine Beschreibung.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $beschreibungSeit = null;

    /** Von der Quelle angegeben; null = unbekannt (z. B. immer bei der BA) */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $branche = null;

    /** Von der Quelle angegeben, nicht aus dem Anzeigentext gelesen */
    #[ORM\Column(length: 20, enumType: Arbeitsmodell::class)]
    private Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt;

    /** Jahresbrutto in Euro auf Vollzeit, nur bei eindeutiger Angabe der Quelle; null = unbekannt */
    #[ORM\Column(nullable: true)]
    private ?int $gehaltMin = null;

    #[ORM\Column(nullable: true)]
    private ?int $gehaltMax = null;

    /** Das Gehalt wurde aufs Jahr hochgerechnet (z. B. aus einem Stundenlohn) */
    #[ORM\Column]
    private bool $gehaltHochgerechnet = false;

    /** Laut Quelle eine Vermittlerstelle; null = unbekannt */
    #[ORM\Column(nullable: true)]
    private ?bool $istVermittlerstelle = null;

    #[ORM\Column]
    private \DateTimeImmutable $erstmalsGesehen;

    #[ORM\Column]
    private \DateTimeImmutable $zuletztGesehen;

    /**
     * Seit wann keine andere Quelle als „manuell“ mehr eine Anzeige zur Stelle liefert; null = noch ausgeschrieben.
     * Eine Stelle, die nur manuelle Anzeigen hat, trägt den Zeitpunkt von Anfang an. Für den Jobsuchenden mit
     * einer eigenen aktiven manuellen Anzeige ist die Stelle trotzdem ausgeschrieben, siehe fuer().
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nichtMehrAusgeschriebenSeit = null;

    /** @var Collection<int, StellenOrt> */
    #[ORM\OneToMany(targetEntity: StellenOrt::class, mappedBy: 'stelle', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $orte;

    /** @var Collection<int, Anzeige> */
    #[ORM\OneToMany(targetEntity: Anzeige::class, mappedBy: 'stelle')]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $anzeigen;

    public function __construct(string $firma, string $titel, \DateTimeImmutable $gesehenAm)
    {
        $this->firmaUndTitelSetzen($firma, $titel);
        $this->erstmalsGesehen = $gesehenAm;
        $this->zuletztGesehen = $gesehenAm;
        $this->orte = new ArrayCollection();
        $this->anzeigen = new ArrayCollection();
    }

    /**
     * Setzt Firma und Titel und berechnet normalisierte Werte und Fingerprint neu.
     */
    public function firmaUndTitelSetzen(string $firma, string $titel): void
    {
        $normalisierung = new Normalisierung();

        $this->firma = $firma;
        $this->titel = $titel;
        $this->firmaNormalisiert = $normalisierung->firma($firma);
        $this->titelNormalisiert = $normalisierung->titel($titel);
        $this->fingerprint = $normalisierung->fingerprintAusNormalisiert($this->firmaNormalisiert, $this->titelNormalisiert);
    }

    /**
     * @param ?Anzeige $aus die manuelle Anzeige, aus der der Ort stammt; er gilt dann nur für den, der sie
     *                      hinzugefügt hat. null = aus einer anderen Quelle, gilt für alle
     */
    public function ortHinzufuegen(string $label, ?string $plz, ?float $lat, ?float $lon, ?Anzeige $aus = null): StellenOrt
    {
        $ort = new StellenOrt($this, $label, $plz, $lat, $lon, $aus);
        $this->orte->add($ort);

        return $ort;
    }

    /**
     * Fügt den Ort hinzu, wenn die Stelle ihn noch nicht hat (siehe StellenOrt::istGleicherOrt()). Ein Ort aus einer
     * manuellen Anzeige wird mit den Orten verglichen, die ihr Jobsuchender sieht, jeder andere nur mit den Orten,
     * die für alle gelten (§ 4.4).
     *
     * @param ?Anzeige $aus siehe ortHinzufuegen()
     *
     * @return bool ob der Ort neu war
     */
    public function ortErgaenzen(string $label, ?string $plz, ?float $lat, ?float $lon, ?Anzeige $aus = null): bool
    {
        $eigentuemer = $aus?->getHinzugefuegtVon();
        foreach ($this->orte as $ort) {
            $sichtbar = null === $ort->getAnzeige() || (null !== $eigentuemer && $ort->darfSehen($eigentuemer));
            if ($sichtbar && $ort->istGleicherOrt($label, $plz)) {
                return false;
            }
        }

        $this->ortHinzufuegen($label, $plz, $lat, $lon, $aus);

        return true;
    }

    /**
     * Eine andere Quelle als „manuell“ hat eine Anzeige zur Stelle geliefert: zuletzt gesehen setzen, die Stelle
     * ist (wieder) ausgeschrieben (§ 4.4 Punkt 4). Eine manuelle Anzeige ruft das nicht auf: Sie ist privat und
     * ändert für alle anderen weder „zuletzt gesehen“ (das 90-Tage-Fenster der Zuordnung, § 4.4 Punkt 2) noch
     * „nicht mehr ausgeschrieben“ (B2).
     */
    public function gesehen(\DateTimeImmutable $am): void
    {
        if ($am > $this->zuletztGesehen) {
            $this->zuletztGesehen = $am;
        }
        $this->nichtMehrAusgeschriebenSeit = null;
    }

    /**
     * Keine andere Quelle als „manuell“ liefert mehr eine Anzeige zur Stelle. Ein schon gesetzter Zeitpunkt bleibt
     * stehen.
     */
    public function alsNichtMehrAusgeschriebenMarkieren(\DateTimeImmutable $am): void
    {
        $this->nichtMehrAusgeschriebenSeit ??= $am;
    }

    /**
     * Ob die Stelle eine aktive Anzeige einer anderen Quelle als „manuell“ hat. Manuelle Anzeigen zählen nicht: Sie
     * halten die Stelle nur für den ausgeschrieben, der sie hinzugefügt hat (§ 4.4 Punkt 4, B2).
     */
    public function hatAktiveAnzeige(): bool
    {
        foreach ($this->anzeigen as $anzeige) {
            if (!$anzeige->istPrivat() && $anzeige->istAktiv()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ob je eine andere Quelle als „manuell“ eine Anzeige zur Stelle geliefert hat, auch eine inzwischen
     * verschwundene. Erst dann stammen Firma und Titel der Stelle aus einer Anzeige, die alle sehen (§ 4.4).
     */
    public function hatAnzeigeAndererQuelle(): bool
    {
        foreach ($this->anzeigen as $anzeige) {
            if (!$anzeige->istPrivat()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Die Stelle, wie dieser Jobsuchende sie sieht (Glossar „Stelle“, § 4.4): die Anzeigen anderer Quellen und
     * seine eigenen manuellen Anzeigen, mit deren Angaben. Es gelten dieselben Regeln wie beim Zuordnen, nur über die
     * Anzeigen, die er sehen darf, in der Reihenfolge, in der sie zur Stelle kamen:
     * - Firma und Titel kommen von der ersten Anzeige.
     * - Die Beschreibung kommt von der ersten Anzeige, die eine hat; die bekannte bleibt. Hat die Stelle ihre erst
     *   bekommen, nachdem er eine eigene manuelle Anzeige mit Beschreibung hinzugefügt hatte, bleibt für ihn seine.
     *   Kurze Angaben aus einer Mail zählen erst, wenn es sonst keine gibt; die Beschreibung aus einem Einzelvorschlag
     *   von StepStone zählt wie die einer manuellen Anzeige (#320).
     * - Orte: die für alle geltenden und die seiner manuellen Anzeigen, jeder Ort einmal.
     * - Ausgeschrieben ist die Stelle für ihn auch, solange eine eigene private Anzeige aktiv ist (Punkt 4, B2).
     * - Eine eigene aktive Anzeige aus einer Mail bringt die Keyword-Ausnahme (§ 4.5).
     * - Arbeitsmodell (#293): Das einer eigenen privaten Anzeige ersetzt für ihn „unbekannt“ und „Homeoffice möglich“
     *   der Stelle; remote, hybrid und vor Ort der Stelle bleiben. Nennen mehrere eigene Anzeigen eins, gilt eine
     *   genaue Angabe vor „Homeoffice möglich“, sonst die zuletzt gesehene Anzeige (wie AngabenErgaenzen: die genauere
     *   Angabe zählt).
     * Private Anzeigen tragen weder Branche, Gehalt noch Vermittlerstelle; die gelten für alle gleich.
     */
    public function fuer(Jobsuchender $jobsuchender): Stellenansicht
    {
        $sichtbar = [];
        $eigeneVorher = [];
        $eigeneNachher = [];
        $hatAndereQuelle = false;
        $eigeneAktiv = false;
        $keywordAusnahme = false;
        foreach ($this->anzeigen as $anzeige) {
            if (!$anzeige->istPrivat()) {
                $hatAndereQuelle = true;
                $sichtbar[] = $anzeige;
                continue;
            }
            if (!$anzeige->gehoert($jobsuchender)) {
                continue;
            }

            $sichtbar[] = $anzeige;
            $eigeneAktiv = $eigeneAktiv || $anzeige->istAktiv();
            $keywordAusnahme = $keywordAusnahme || ($anzeige->istAusMail() && $anzeige->istAktiv());
            if ($hatAndereQuelle) {
                $eigeneNachher[] = $anzeige;
            } else {
                $eigeneVorher[] = $anzeige;
            }
        }

        $erste = $eigeneVorher[0] ?? null;
        $beschreibung = null;
        // Der Ausschnitt aus einer Mail (#252) ist nur ein Rest der Anzeige: Er zählt erst, wenn es sonst keine
        // Beschreibung gibt. Die Beschreibung aus einem Einzelvorschlag (#320) zählt wie die einer manuellen Anzeige.
        $ausschnitt = null;
        foreach ([...$eigeneVorher, ...$eigeneNachher] as $anzeige) {
            if ($anzeige->hatNurKurzeAngabenAusMail()) {
                $ausschnitt ??= $anzeige->getBeschreibung();
            }
        }
        foreach ($eigeneVorher as $anzeige) {
            if (!$anzeige->hatNurKurzeAngabenAusMail()) {
                $beschreibung ??= $anzeige->getBeschreibung();
            }
        }
        foreach ($eigeneNachher as $anzeige) {
            // Seine Anzeige kam, bevor die Stelle ihre Beschreibung hatte: Für ihn war seine zuerst bekannt.
            if (!$anzeige->hatNurKurzeAngabenAusMail() && (null === $this->beschreibung || (null !== $this->beschreibungSeit && $anzeige->getAbgerufenAm() < $this->beschreibungSeit))) {
                $beschreibung ??= $anzeige->getBeschreibung();
            }
        }
        $beschreibung ??= $this->beschreibung;
        $beschreibungAusMail = null === $beschreibung && null !== $ausschnitt;
        $beschreibung ??= $ausschnitt;

        $orte = [];
        foreach ($this->orte as $ort) {
            if (!$ort->darfSehen($jobsuchender)) {
                continue;
            }
            foreach ($orte as $vorhanden) {
                if ($vorhanden->istGleicherOrt($ort->getLabel(), $ort->getPlz())) {
                    continue 2;
                }
            }
            $orte[] = $ort;
        }

        return new Stellenansicht(
            $this,
            $erste?->getFirma() ?? $this->firma,
            $erste?->getTitel() ?? $this->titel,
            $beschreibung,
            $orte,
            $sichtbar,
            $eigeneAktiv ? null : $this->nichtMehrAusgeschriebenSeit,
            $keywordAusnahme,
            $beschreibungAusMail,
            $this->arbeitsmodellFuer([...$eigeneVorher, ...$eigeneNachher]),
        );
    }

    /**
     * Das Arbeitsmodell für den Jobsuchenden mit diesen eigenen privaten Anzeigen (siehe fuer()).
     *
     * @param list<Anzeige> $eigene
     */
    private function arbeitsmodellFuer(array $eigene): Arbeitsmodell
    {
        if ($this->arbeitsmodell->istGenau()) {
            return $this->arbeitsmodell;
        }

        $beste = null;
        foreach ($eigene as $anzeige) {
            $arbeitsmodell = $anzeige->getArbeitsmodell();
            if (null === $arbeitsmodell) {
                continue;
            }
            if (null === $beste
                || ($arbeitsmodell->istGenau() && !$beste->getArbeitsmodell()?->istGenau())
                || ($arbeitsmodell->istGenau() === $beste->getArbeitsmodell()?->istGenau() && $anzeige->getZuletztGesehen() > $beste->getZuletztGesehen())) {
                $beste = $anzeige;
            }
        }

        return $beste?->getArbeitsmodell() ?? $this->arbeitsmodell;
    }

    /**
     * Die Stelle, wie sie für alle gilt: ohne manuelle Anzeigen und deren Angaben.
     */
    public function fuerAlle(): Stellenansicht
    {
        return new Stellenansicht($this, $this->firma, $this->titel, $this->beschreibung, $this->getOrte(), $this->getAnzeigen(), $this->nichtMehrAusgeschriebenSeit);
    }

    /**
     * Wird von Anzeige aufgerufen, damit beide Seiten der Beziehung stimmen.
     *
     * @internal
     */
    public function anzeigeAufnehmen(Anzeige $anzeige): void
    {
        if (!$this->anzeigen->contains($anzeige)) {
            $this->anzeigen->add($anzeige);
        }
    }

    /**
     * Wird von Anzeige::abtrennen() aufgerufen, damit beide Seiten der Beziehung stimmen.
     *
     * @internal
     */
    public function anzeigeAbgeben(Anzeige $anzeige): void
    {
        $this->anzeigen->removeElement($anzeige);
    }

    /**
     * Beim Trennen (§ 4.4 Punkt 3): Ein Ort, den nur die abgetrennte Anzeige lieferte, geht der Stelle verloren
     * (siehe AngabenNachTrennen).
     */
    public function ortEntfernen(StellenOrt $ort): void
    {
        $this->orte->removeElement($ort);
    }

    /**
     * Beim Trennen: Die Orte einer manuellen Anzeige gehen mit ihr zu ihrer eigenen Stelle.
     */
    public function orteDerAnzeigeAbgeben(Anzeige $anzeige, self $an): void
    {
        foreach ($this->alleOrte() as $ort) {
            if ($ort->getAnzeige() === $anzeige) {
                $an->ortHinzufuegen($ort->getLabel(), $ort->getPlz(), $ort->getLat(), $ort->getLon(), $anzeige);
                $this->orte->removeElement($ort);
            }
        }
    }

    /**
     * Nach dem Trennen: „Zuletzt gesehen“ aus den verbliebenen Anzeigen anderer Quellen als „manuell“, frühestens
     * das Anlegen der Stelle (wie bei einer Stelle, die nur manuelle Anzeigen hat, § 4.4 Punkt 2). Liefert keine
     * davon mehr eine aktive Anzeige, ist die Stelle ab `$am` nicht mehr ausgeschrieben.
     */
    public function nachTrennenNeuBerechnen(\DateTimeImmutable $am): void
    {
        $this->zuletztGesehen = $this->erstmalsGesehen;
        foreach ($this->getAnzeigen() as $anzeige) {
            if ($anzeige->getZuletztGesehen() > $this->zuletztGesehen) {
                $this->zuletztGesehen = $anzeige->getZuletztGesehen();
            }
        }
        if (!$this->hatAktiveAnzeige()) {
            $this->alsNichtMehrAusgeschriebenMarkieren($am);
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getFirma(): string
    {
        return $this->firma;
    }

    public function getTitel(): string
    {
        return $this->titel;
    }

    public function getFirmaNormalisiert(): string
    {
        return $this->firmaNormalisiert;
    }

    public function getTitelNormalisiert(): string
    {
        return $this->titelNormalisiert;
    }

    public function getBeschreibung(): ?string
    {
        return $this->beschreibung;
    }

    /**
     * @param ?\DateTimeImmutable $seit wann die Stelle die Beschreibung bekommen hat; null = von Anfang an
     */
    public function setBeschreibung(?string $beschreibung, ?\DateTimeImmutable $seit = null): void
    {
        $this->beschreibung = $beschreibung;
        $this->beschreibungSeit = null === $beschreibung ? null : $seit;
    }

    public function getBeschreibungSeit(): ?\DateTimeImmutable
    {
        return $this->beschreibungSeit;
    }

    public function getBranche(): ?string
    {
        return $this->branche;
    }

    public function setBranche(?string $branche): void
    {
        $this->branche = $branche;
    }

    public function getArbeitsmodell(): Arbeitsmodell
    {
        return $this->arbeitsmodell;
    }

    public function setArbeitsmodell(Arbeitsmodell $arbeitsmodell): void
    {
        $this->arbeitsmodell = $arbeitsmodell;
    }

    public function getGehaltMin(): ?int
    {
        return $this->gehaltMin;
    }

    public function getGehaltMax(): ?int
    {
        return $this->gehaltMax;
    }

    public function istGehaltHochgerechnet(): bool
    {
        return $this->gehaltHochgerechnet;
    }

    /**
     * Gehalt laut Quelle als Spanne; ein Festgehalt hat min = max.
     */
    public function setGehalt(?int $min, ?int $max, bool $hochgerechnet = false): void
    {
        if (null !== $min && null !== $max && $min > $max) {
            throw new \InvalidArgumentException(\sprintf('Gehalt: Minimum %d liegt über dem Maximum %d.', $min, $max));
        }

        $this->gehaltMin = $min;
        $this->gehaltMax = $max;
        $this->gehaltHochgerechnet = (null !== $min || null !== $max) && $hochgerechnet;
    }

    public function istVermittlerstelle(): ?bool
    {
        return $this->istVermittlerstelle;
    }

    public function setIstVermittlerstelle(?bool $istVermittlerstelle): void
    {
        $this->istVermittlerstelle = $istVermittlerstelle;
    }

    public function getErstmalsGesehen(): \DateTimeImmutable
    {
        return $this->erstmalsGesehen;
    }

    public function getZuletztGesehen(): \DateTimeImmutable
    {
        return $this->zuletztGesehen;
    }

    public function getNichtMehrAusgeschriebenSeit(): ?\DateTimeImmutable
    {
        return $this->nichtMehrAusgeschriebenSeit;
    }

    /**
     * Die Orte, die für alle gelten, also ohne die aus manuellen Anzeigen (siehe fuer()).
     *
     * @return list<StellenOrt>
     */
    public function getOrte(): array
    {
        return array_values($this->orte->filter(static fn (StellenOrt $ort): bool => null === $ort->getAnzeige())->toArray());
    }

    /**
     * Die Anzeigen, die alle sehen, also ohne die manuellen (siehe fuer()).
     *
     * @return list<Anzeige>
     */
    public function getAnzeigen(): array
    {
        return array_values($this->anzeigen->filter(static fn (Anzeige $anzeige): bool => !$anzeige->istPrivat())->toArray());
    }

    /**
     * Alle Orte der Stelle, auch die aus manuellen Anzeigen aller Jobsuchenden. Nur für Wartung und Tests, nie für
     * eine Ansicht: Was ein Jobsuchender sehen darf, liefert fuer().
     *
     * @return list<StellenOrt>
     */
    public function alleOrte(): array
    {
        return array_values($this->orte->toArray());
    }

    /**
     * Alle Anzeigen der Stelle, auch die manuellen aller Jobsuchenden. Nur für Wartung und Tests, nie für eine
     * Ansicht: Was ein Jobsuchender sehen darf, liefert fuer().
     *
     * @return list<Anzeige>
     */
    public function alleAnzeigen(): array
    {
        return array_values($this->anzeigen->toArray());
    }
}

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

    /** Seit wann keine Quelle mehr eine Anzeige zur Stelle liefert; null = noch ausgeschrieben */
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

    public function ortHinzufuegen(string $label, ?string $plz, ?float $lat, ?float $lon): StellenOrt
    {
        $ort = new StellenOrt($this, $label, $plz, $lat, $lon);
        $this->orte->add($ort);

        return $ort;
    }

    /**
     * Fügt den Ort hinzu, wenn die Stelle ihn noch nicht hat (siehe StellenOrt::istGleicherOrt()).
     *
     * @return bool ob der Ort neu war
     */
    public function ortErgaenzen(string $label, ?string $plz, ?float $lat, ?float $lon): bool
    {
        foreach ($this->orte as $ort) {
            if ($ort->istGleicherOrt($label, $plz)) {
                return false;
            }
        }

        $this->ortHinzufuegen($label, $plz, $lat, $lon);

        return true;
    }

    /**
     * Eine Quelle hat eine Anzeige zur Stelle geliefert: zuletzt gesehen setzen, die Stelle
     * ist (wieder) ausgeschrieben (§ 4.4 Punkt 4).
     */
    public function gesehen(\DateTimeImmutable $am): void
    {
        if ($am > $this->zuletztGesehen) {
            $this->zuletztGesehen = $am;
        }
        $this->nichtMehrAusgeschriebenSeit = null;
    }

    /**
     * Keine Quelle liefert mehr eine Anzeige zur Stelle. Ein schon gesetzter Zeitpunkt bleibt stehen.
     */
    public function alsNichtMehrAusgeschriebenMarkieren(\DateTimeImmutable $am): void
    {
        $this->nichtMehrAusgeschriebenSeit ??= $am;
    }

    public function hatAktiveAnzeige(): bool
    {
        foreach ($this->anzeigen as $anzeige) {
            if ($anzeige->istAktiv()) {
                return true;
            }
        }

        return false;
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

    public function setBeschreibung(?string $beschreibung): void
    {
        $this->beschreibung = $beschreibung;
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
     * Ob mindestens ein Ort Koordinaten hat; nur dann lässt sich eine Entfernung messen.
     */
    public function hatOrtMitKoordinaten(): bool
    {
        return $this->orte->exists(static fn (int $schluessel, StellenOrt $ort): bool => $ort->hatKoordinaten());
    }

    /**
     * @return list<StellenOrt>
     */
    public function getOrte(): array
    {
        return array_values($this->orte->toArray());
    }

    /**
     * @return list<Anzeige>
     */
    public function getAnzeigen(): array
    {
        return array_values($this->anzeigen->toArray());
    }

    /**
     * Pro Quelle die zuletzt gesehene aktive Anzeige mit Link, in der Reihenfolge, in der die Quellen zur
     * Stelle kamen (Links in Trefferliste und Sichtungen).
     *
     * @return list<Anzeige>
     */
    public function anzeigenZumVerlinken(): array
    {
        $proQuelle = [];
        foreach ($this->anzeigen as $anzeige) {
            if (!$anzeige->istAktiv() || null === $anzeige->getUrl()) {
                continue;
            }

            $bisher = $proQuelle[$anzeige->getQuelle()] ?? null;
            if (null === $bisher || $anzeige->getZuletztGesehen() > $bisher->getZuletztGesehen()) {
                $proQuelle[$anzeige->getQuelle()] = $anzeige;
            }
        }

        return array_values($proQuelle);
    }
}

<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\QuellenLaufRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Protokoll eines Laufs gegen eine Quelle (Konzept § 4.3, § 5), z. B. eine BA-Abfrage
 * im regulären Lauf. Ohne `beendet` läuft er noch oder ist abgebrochen.
 */
#[ORM\Entity(repositoryClass: QuellenLaufRepository::class)]
#[ORM\Index(name: 'idx_quellen_lauf_gestartet', columns: ['gestartet'])]
#[ORM\Index(name: 'idx_quellen_lauf_abfrage_schluessel', columns: ['quelle', 'art', 'abfrage_schluessel'])]
class QuellenLauf
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $beendet = null;

    #[ORM\Column]
    private int $abgerufen = 0;

    #[ORM\Column]
    private int $neu = 0;

    #[ORM\Column]
    private int $aktualisiert = 0;

    /** Wie viele Anzeigen der Voll-Abgleich als verschwunden markiert hat; im regulären Lauf immer 0 */
    #[ORM\Column(options: ['default' => 0])]
    private int $verschwunden = 0;

    /**
     * Verworfene Anzeigen (ab M5): bei Arbeitnow die ohne Ort und nicht remote, die ohne `slug`, Firma oder Titel und
     * die wegen technisch gescheiterten Geocodings zurückgestellten (Konzept § 4.3); bei der BA immer 0.
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $uebersprungen = 0;

    /** In wie viele Teilabfragen der Voll-Abgleich die Abfrage zerlegt hat (über 10.000 Treffer); 0 = nicht aufgeteilt */
    #[ORM\Column(options: ['default' => 0])]
    private int $teilabfragen = 0;

    /** Kein Seitenlimit erreicht und kein Fehler; nur dann darf ein Voll-Abgleich Anzeigen als verschwunden markieren */
    #[ORM\Column]
    private bool $vollstaendig = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $fehler = null;

    public function __construct(
        /** Kennung der Quelle, z. B. `ba` */
        #[ORM\Column(length: 50)]
        private string $quelle,
        #[ORM\Column(length: 20, enumType: QuellenLaufArt::class)]
        private QuellenLaufArt $art,
        /** Lesbare Beschreibung der Abfrage; leer bei Quellen ohne Abfrage (Feed, Postfach) */
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $abfrage,
        #[ORM\Column]
        private \DateTimeImmutable $gestartet,
        /**
         * Technischer Schlüssel der Abfrage (z. B. BaAbfrage::schluessel()), unabhängig von der Schreibweise.
         * Damit findet der nächste reguläre Lauf den letzten erfolgreichen Lauf derselben Abfrage.
         */
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        private ?string $abfrageSchluessel = null,
    ) {
    }

    /**
     * Schließt den Lauf ab. Ein Lauf mit Fehler ist nie vollständig.
     */
    public function beenden(
        \DateTimeImmutable $beendet,
        int $abgerufen,
        int $neu,
        int $aktualisiert,
        bool $vollstaendig,
        ?string $fehler = null,
        int $verschwunden = 0,
        int $teilabfragen = 0,
        int $uebersprungen = 0,
    ): void {
        $this->beendet = $beendet;
        $this->abgerufen = $abgerufen;
        $this->neu = $neu;
        $this->aktualisiert = $aktualisiert;
        $this->verschwunden = $verschwunden;
        $this->teilabfragen = $teilabfragen;
        $this->uebersprungen = $uebersprungen;
        $this->vollstaendig = $vollstaendig && null === $fehler;
        $this->fehler = $fehler;
    }

    /**
     * Schreibt die Zähler eines noch offenen Laufs fort, damit sie bei einem Abbruch mitten im Lauf zu den schon
     * gespeicherten Anzeigen passen (siehe abbrechen()).
     */
    public function zwischenstand(int $abgerufen, int $neu, int $aktualisiert, int $uebersprungen): void
    {
        if ($this->istBeendet()) {
            throw new \LogicException('Ein beendeter Quellenlauf hat keinen Zwischenstand.');
        }
        $this->abgerufen = $abgerufen;
        $this->neu = $neu;
        $this->aktualisiert = $aktualisiert;
        $this->uebersprungen = $uebersprungen;
    }

    /**
     * Schließt den Lauf mit Fehler ab und behält alle bisherigen Zähler (den letzten Zwischenstand).
     */
    public function abbrechen(\DateTimeImmutable $beendet, string $fehler): void
    {
        $this->beenden($beendet, $this->abgerufen, $this->neu, $this->aktualisiert, false, $fehler, $this->verschwunden, $this->teilabfragen, $this->uebersprungen);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getQuelle(): string
    {
        return $this->quelle;
    }

    public function getArt(): QuellenLaufArt
    {
        return $this->art;
    }

    public function getAbfrage(): ?string
    {
        return $this->abfrage;
    }

    public function getAbfrageSchluessel(): ?string
    {
        return $this->abfrageSchluessel;
    }

    public function getGestartet(): \DateTimeImmutable
    {
        return $this->gestartet;
    }

    public function getBeendet(): ?\DateTimeImmutable
    {
        return $this->beendet;
    }

    public function istBeendet(): bool
    {
        return null !== $this->beendet;
    }

    public function getAbgerufen(): int
    {
        return $this->abgerufen;
    }

    public function getNeu(): int
    {
        return $this->neu;
    }

    public function getAktualisiert(): int
    {
        return $this->aktualisiert;
    }

    public function getVerschwunden(): int
    {
        return $this->verschwunden;
    }

    public function getUebersprungen(): int
    {
        return $this->uebersprungen;
    }

    /**
     * Bei Arbeitnow die abgerufenen Anzeigen, die zu keinem Keyword eines aktiven Suchprofils passen und deshalb nicht
     * übernommen wurden (Konzept § 4.3): alle, die weder neu noch aktualisiert noch übersprungen sind. Nicht
     * gespeichert, sondern daraus berechnet; null bei anderen Quellen.
     */
    public function getNichtPassend(): ?int
    {
        if (Anzeige::QUELLE_ARBEITNOW !== $this->quelle) {
            return null;
        }

        return max(0, $this->abgerufen - $this->neu - $this->aktualisiert - $this->uebersprungen);
    }

    public function getTeilabfragen(): int
    {
        return $this->teilabfragen;
    }

    public function istVollstaendig(): bool
    {
        return $this->vollstaendig;
    }

    public function getFehler(): ?string
    {
        return $this->fehler;
    }
}

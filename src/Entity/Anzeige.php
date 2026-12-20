<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AnzeigeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein konkreter Eintrag zu einer Stelle in genau einer Quelle (Konzept § 5). Quelle und
 * externe ID sind zusammen eindeutig; damit wird eine bekannte Anzeige wiedererkannt (§ 4.4 Punkt 1).
 *
 * Eine manuelle Anzeige (Quelle „manuell“) gehört dem Jobsuchenden, der sie hinzugefügt hat, und nur er sieht
 * sie (ADR 0007, E6). Ihre Angaben (Firma, Titel, Beschreibung, Orte über StellenOrt) stehen an der Anzeige statt
 * an der Stelle, weil sie nur für ihn gelten (§ 4.4); was er davon sieht, berechnet Stelle::fuer().
 */
#[ORM\Entity(repositoryClass: AnzeigeRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_anzeige_quelle_externe_id', columns: ['quelle', 'externe_id'])]
class Anzeige
{
    /** Kennung der Quelle für Anzeigen, die ein Jobsuchender selbst hinzufügt (Glossar „Manuelle Anzeige“) */
    public const string QUELLE_MANUELL = 'manuell';

    /** Quelle der Anzeigen aus dem Arbeitnow-Feed (Konzept § 4.3) */
    public const string QUELLE_ARBEITNOW = 'arbeitnow';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'anzeigen')]
    #[ORM\JoinColumn(nullable: false)]
    private Stelle $stelle;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $url = null;

    /**
     * Antwort der Quelle, wie abgerufen (bei der BA: Suchergebnis und Details).
     *
     * @var array<mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $rohdaten = [];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $veroeffentlichtAm = null;

    #[ORM\Column]
    private \DateTimeImmutable $zuletztGesehen;

    /**
     * Ein Admin hat die Anzeige von ihrer früheren Stelle abgetrennt (§ 4.4 Punkt 3). Nur ein Kennzeichen, keine
     * Trennregel: Die Zuordnung beachtet es nicht, die Anzeige bleibt über Quelle und externe ID an ihrer neuen Stelle.
     */
    #[ORM\Column]
    private bool $getrennt = false;

    /**
     * Seit wann die Quelle die Anzeige nicht mehr liefert (bei der BA festgestellt durch den
     * Voll-Abgleich); null = aktiv. Bleibt beim ersten Verschwinden stehen (§ 4.4 Punkt 4).
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verschwundenSeit = null;

    /**
     * Wann die Anzeige zuletzt nach dem Verschwinden wieder aufgetaucht ist; null = nie verschwunden und wieder
     * aufgetaucht. Davon hängt die Laufzeit von Arbeitnow-Anzeigen ab (Konzept § 4.3 „Verschwunden“, #232).
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $wiederAktivSeit = null;

    /**
     * „Hinzugefügt von“: der Jobsuchende, dem die manuelle Anzeige gehört; bei allen anderen Quellen null. Wird mit
     * seinem Konto gelöscht. Eine manuelle Anzeige ohne ihn (Altdaten ohne Admin-Konto) sieht niemand.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Jobsuchender $hinzugefuegtVon = null;

    /** Firma laut manueller Anzeige; gilt nur für den, der sie hinzugefügt hat. Sonst null (steht an der Stelle). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $firma = null;

    /** Titel laut manueller Anzeige, wie die Firma */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $titel = null;

    /** Beschreibung laut manueller Anzeige, wie die Firma; null = keine */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $beschreibung = null;

    public function __construct(
        Stelle $stelle,
        /** Kennung der Quelle, z. B. `ba` (wie in QuellenLauf) */
        #[ORM\Column(length: 50)]
        private string $quelle,
        /** ID der Anzeige bei der Quelle, z. B. die Referenznummer der BA */
        #[ORM\Column(length: 255)]
        private string $externeId,
        #[ORM\Column]
        private \DateTimeImmutable $abgerufenAm,
        ?Jobsuchender $hinzugefuegtVon = null,
    ) {
        if ((self::QUELLE_MANUELL === $quelle) !== (null !== $hinzugefuegtVon)) {
            throw new \InvalidArgumentException('Genau eine manuelle Anzeige hat einen Jobsuchenden, der sie hinzugefügt hat.');
        }

        $this->hinzugefuegtVon = $hinzugefuegtVon;
        $this->zuletztGesehen = $abgerufenAm;
        $this->stelle = $stelle;
        $stelle->anzeigeAufnehmen($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStelle(): Stelle
    {
        return $this->stelle;
    }

    public function getQuelle(): string
    {
        return $this->quelle;
    }

    public function istManuell(): bool
    {
        return self::QUELLE_MANUELL === $this->quelle;
    }

    public function getHinzugefuegtVon(): ?Jobsuchender
    {
        return $this->hinzugefuegtVon;
    }

    /**
     * Ob dieser Jobsuchende die (manuelle) Anzeige hinzugefügt hat.
     */
    public function gehoert(Jobsuchender $jobsuchender): bool
    {
        if (null === $this->hinzugefuegtVon) {
            return false;
        }

        return $this->hinzugefuegtVon === $jobsuchender
            || (null !== $jobsuchender->getId() && $this->hinzugefuegtVon->getId() === $jobsuchender->getId());
    }

    /**
     * Anzeigen der automatischen Quellen sehen alle, eine manuelle nur, wer sie hinzugefügt hat (Glossar „Anzeige“).
     */
    public function darfSehen(Jobsuchender $jobsuchender): bool
    {
        return !$this->istManuell() || $this->gehoert($jobsuchender);
    }

    /**
     * Die Angaben einer manuellen Anzeige; sie gelten nur für den, der sie hinzugefügt hat (Konzept § 4.4).
     */
    public function eigeneAngabenSetzen(string $firma, string $titel, ?string $beschreibung): void
    {
        if (!$this->istManuell()) {
            throw new \LogicException('Nur eine manuelle Anzeige trägt eigene Angaben.');
        }

        $this->firma = $firma;
        $this->titel = $titel;
        $this->beschreibung = $beschreibung;
    }

    public function getFirma(): ?string
    {
        return $this->firma;
    }

    public function getTitel(): ?string
    {
        return $this->titel;
    }

    public function getBeschreibung(): ?string
    {
        return $this->beschreibung;
    }

    public function getExterneId(): string
    {
        return $this->externeId;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): void
    {
        $this->url = $url;
    }

    /**
     * @return array<mixed>
     */
    public function getRohdaten(): array
    {
        return $this->rohdaten;
    }

    /**
     * @param array<mixed> $rohdaten
     */
    public function setRohdaten(array $rohdaten): void
    {
        $this->rohdaten = $rohdaten;
    }

    public function getVeroeffentlichtAm(): ?\DateTimeImmutable
    {
        return $this->veroeffentlichtAm;
    }

    public function setVeroeffentlichtAm(?\DateTimeImmutable $veroeffentlichtAm): void
    {
        $this->veroeffentlichtAm = $veroeffentlichtAm;
    }

    public function getAbgerufenAm(): \DateTimeImmutable
    {
        return $this->abgerufenAm;
    }

    public function getZuletztGesehen(): \DateTimeImmutable
    {
        return $this->zuletztGesehen;
    }

    public function istGetrennt(): bool
    {
        return $this->getrennt;
    }

    /**
     * Trennen (§ 4.4 Punkt 3): Die Anzeige hängt ab jetzt an ihrer eigenen Stelle. Was die alte Stelle danach noch
     * weiß, berechnet der Service Trennen.
     */
    public function abtrennen(Stelle $eigeneStelle): void
    {
        $this->stelle->anzeigeAbgeben($this);
        $this->stelle = $eigeneStelle;
        $eigeneStelle->anzeigeAufnehmen($this);
        $this->getrennt = true;
    }

    public function getVerschwundenSeit(): ?\DateTimeImmutable
    {
        return $this->verschwundenSeit;
    }

    public function istAktiv(): bool
    {
        return null === $this->verschwundenSeit;
    }

    /**
     * Seit wann die Anzeige ohne Unterbrechung aktiv ist: seit dem ersten Abrufen oder, wenn sie verschwunden war und
     * wieder aufgetaucht ist, seit dem letzten Wiederauftauchen. Bei Arbeitnow beginnt hier die Laufzeit (§ 4.3).
     */
    public function getAktivSeit(): \DateTimeImmutable
    {
        return $this->wiederAktivSeit ?? $this->abgerufenAm;
    }

    /**
     * Die Quelle hat die Anzeige wieder geliefert: zuletzt gesehen setzen, sie ist wieder aktiv. War sie verschwunden,
     * ist sie ab jetzt wieder aktiv (`wiederAktivSeit`).
     */
    public function gesehen(\DateTimeImmutable $am): void
    {
        if (null !== $this->verschwundenSeit) {
            $this->wiederAktivSeit = $am;
        }
        $this->zuletztGesehen = $am;
        $this->verschwundenSeit = null;
    }

    /**
     * Die Quelle liefert die Anzeige nicht mehr. Ein schon gesetzter Zeitpunkt bleibt stehen.
     */
    public function alsVerschwundenMarkieren(\DateTimeImmutable $am): void
    {
        $this->verschwundenSeit ??= $am;
    }
}

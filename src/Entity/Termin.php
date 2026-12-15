<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TerminRepository;
use App\Service\Termin\TerminAngaben;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein Datum an einem Treffer (Glossar „Termin“, Konzept § 4.11, #212): Gespräch, Frist, Nachfassen oder Sonstiges,
 * mit oder ohne Uhrzeit (ohne ganztägig), optional mit Dauer, Ort oder Link und Notiz. Zeiten gelten in
 * Europe/Berlin. Mit der Sichtung verschwinden ihre Termine (ON DELETE CASCADE), mit dem Konto also auch.
 */
#[ORM\Entity(repositoryClass: TerminRepository::class)]
#[ORM\Index(name: 'idx_termin_sichtung', columns: ['sichtung_id'])]
class Termin
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Sichtung $sichtung;

    #[ORM\Column(length: 20, enumType: TerminArt::class)]
    private TerminArt $art;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $datum;

    /** Null = ganztägig */
    #[ORM\Column(type: Types::TIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $uhrzeit = null;

    /** In Minuten, nur mit Uhrzeit */
    #[ORM\Column(nullable: true)]
    private ?int $dauerMinuten = null;

    /** Ort oder Link */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $ort = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notiz = null;

    #[ORM\Column]
    private \DateTimeImmutable $erstelltAm;

    /** Letzte Änderung; daraus entsteht die SEQUENCE der Kalenderdatei, damit ein erneuter Import aktualisiert */
    #[ORM\Column]
    private \DateTimeImmutable $geaendertAm;

    public function __construct(Sichtung $sichtung, TerminAngaben $angaben, \DateTimeImmutable $jetzt)
    {
        $this->sichtung = $sichtung;
        $this->erstelltAm = $jetzt;
        $this->aendern($angaben, $jetzt);
    }

    /**
     * Übernimmt geprüfte Angaben (TerminAngaben ist gültig: Art und Datum gesetzt, Dauer nur mit Uhrzeit).
     */
    public function aendern(TerminAngaben $angaben, \DateTimeImmutable $jetzt): void
    {
        if (null === $angaben->art || null === $angaben->datum) {
            throw new \InvalidArgumentException('Ein Termin braucht Art und Datum.');
        }
        if (null !== $angaben->dauerMinuten && null === $angaben->uhrzeit) {
            throw new \InvalidArgumentException('Eine Dauer gibt es nur mit Uhrzeit.');
        }

        $this->art = $angaben->art;
        $this->datum = $angaben->datum->setTime(0, 0);
        // Nur Stunde und Minute zählen; Datum und Sekunden der Eingabe fallen weg
        $this->uhrzeit = null === $angaben->uhrzeit ? null : new \DateTimeImmutable('1970-01-01 '.$angaben->uhrzeit->format('H:i'));
        $this->dauerMinuten = $angaben->dauerMinuten;
        $this->ort = self::leerAlsNull($angaben->ort);
        $this->notiz = self::leerAlsNull($angaben->notiz);
        $this->geaendertAm = $jetzt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSichtung(): Sichtung
    {
        return $this->sichtung;
    }

    public function getArt(): TerminArt
    {
        return $this->art;
    }

    public function getDatum(): \DateTimeImmutable
    {
        return $this->datum;
    }

    public function getUhrzeit(): ?\DateTimeImmutable
    {
        return $this->uhrzeit;
    }

    public function istGanztaegig(): bool
    {
        return null === $this->uhrzeit;
    }

    public function getDauerMinuten(): ?int
    {
        return $this->dauerMinuten;
    }

    public function getOrt(): ?string
    {
        return $this->ort;
    }

    /**
     * Der Ort, wenn er ein Link ist (http oder https), sonst null.
     */
    public function getLink(): ?string
    {
        if (null === $this->ort || 1 !== preg_match('~^https?://\S+$~i', $this->ort)) {
            return null;
        }

        return $this->ort;
    }

    public function getNotiz(): ?string
    {
        return $this->notiz;
    }

    public function getErstelltAm(): \DateTimeImmutable
    {
        return $this->erstelltAm;
    }

    public function getGeaendertAm(): \DateTimeImmutable
    {
        return $this->geaendertAm;
    }

    /**
     * Beginn in Europe/Berlin: Datum mit Uhrzeit, ganztägig 00:00.
     */
    public function getBeginn(): \DateTimeImmutable
    {
        $beginn = new \DateTimeImmutable($this->datum->format('Y-m-d'), new \DateTimeZone('Europe/Berlin'));

        return null === $this->uhrzeit
            ? $beginn
            : $beginn->setTime((int) $this->uhrzeit->format('G'), (int) $this->uhrzeit->format('i'));
    }

    private static function leerAlsNull(?string $text): ?string
    {
        $text = null === $text ? '' : trim($text);

        return '' === $text ? null : $text;
    }
}

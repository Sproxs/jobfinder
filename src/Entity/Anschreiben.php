<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AnschreibenRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Das Anschreiben zu einem Treffer (Glossar „Anschreiben“, Konzept § 4.11, #215): höchstens eines je Treffer, ein
 * KI-Entwurf oder von Hand geschriebener Text, den der Jobsuchende frei bearbeitet.
 *
 * Der Text steht nur verschlüsselt in der Tabelle (Verfahren und Server-Schlüssel wie Lebenslauf und Ansprechpartner);
 * ver- und entschlüsselt wird in der Anschreibenverwaltung. Modell, Prompt-Version und „entworfen am“ nennen den
 * letzten KI-Schritt, bei einem nur von Hand geschriebenen Text sind sie null. Frühere Fassungen werden nicht
 * aufgehoben.
 *
 * Dazu der Stand eines angeforderten Entwurfs, solange der Worker daran arbeitet, und der Grund, wenn der letzte
 * scheiterte; damit zeigt die Detailansicht „wird entworfen“ bzw. warum es nicht ging. Mit der Sichtung verschwindet
 * das Anschreiben (ON DELETE CASCADE), mit dem Konto also auch.
 */
#[ORM\Entity(repositoryClass: AnschreibenRepository::class)]
class Anschreiben
{
    /** Nach so vielen Minuten gilt ein angeforderter Entwurf als liegengeblieben; dann lässt er sich neu anfordern */
    public const int ENTWURF_HOECHSTENS_MINUTEN = 15;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Sichtung $sichtung;

    /** Verschlüsselt; null = noch kein Text (z. B. solange der erste Entwurf läuft) */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $text = null;

    /** Modell des letzten KI-Schritts; null = nur von Hand geschrieben */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $modell = null;

    /** Prompt-Version des letzten KI-Schritts */
    #[ORM\Column(nullable: true)]
    private ?int $promptVersion = null;

    /** Zeitpunkt des letzten KI-Schritts */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $entworfenAm = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $geaendertAm;

    /** Seit wann ein Entwurf im Worker läuft; null = keiner */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $entwurfAngefordertAm = null;

    /** Warum der letzte Entwurf scheiterte (ohne Angaben aus Profil oder Text); null = nicht gescheitert */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $entwurfFehler = null;

    public function __construct(Sichtung $sichtung, \DateTimeImmutable $am)
    {
        $this->sichtung = $sichtung;
        $this->geaendertAm = $am;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSichtung(): Sichtung
    {
        return $this->sichtung;
    }

    /**
     * Der Text, verschlüsselt; null = noch keiner.
     */
    public function getText(): ?string
    {
        return $this->text;
    }

    public function getModell(): ?string
    {
        return $this->modell;
    }

    public function getPromptVersion(): ?int
    {
        return $this->promptVersion;
    }

    public function getEntworfenAm(): ?\DateTimeImmutable
    {
        return $this->entworfenAm;
    }

    public function getGeaendertAm(): \DateTimeImmutable
    {
        return $this->geaendertAm;
    }

    public function getEntwurfAngefordertAm(): ?\DateTimeImmutable
    {
        return $this->entwurfAngefordertAm;
    }

    public function getEntwurfFehler(): ?string
    {
        return $this->entwurfFehler;
    }

    /**
     * Ob gerade ein Entwurf im Worker läuft; einer, der länger als ENTWURF_HOECHSTENS_MINUTEN liegt, zählt nicht mehr.
     */
    public function entwurfLaeuft(\DateTimeImmutable $jetzt): bool
    {
        return null !== $this->entwurfAngefordertAm
            && $this->entwurfAngefordertAm > $jetzt->modify(\sprintf('-%d minutes', self::ENTWURF_HOECHSTENS_MINUTEN));
    }

    /**
     * Ersetzt den Text von Hand; der letzte KI-Schritt bleibt vermerkt. Eine offene Anforderung (etwa ein
     * liegengebliebener Entwurf) ist damit verworfen: Kommt ihre Message später noch an, ersetzt sie den von Hand
     * gespeicherten Text nicht mehr.
     *
     * @param string $textVerschluesselt verschlüsselt
     */
    public function textAendern(string $textVerschluesselt, \DateTimeImmutable $am): void
    {
        $this->text = $textVerschluesselt;
        $this->geaendertAm = $am;
        $this->entwurfAngefordertAm = null;
    }

    public function entwurfAnfordern(\DateTimeImmutable $am): void
    {
        $this->entwurfAngefordertAm = $am;
        $this->entwurfFehler = null;
    }

    /**
     * Ein Entwurf ersetzt den Text.
     *
     * @param string $textVerschluesselt verschlüsselt
     */
    public function entwurfUebernehmen(string $textVerschluesselt, string $modell, int $promptVersion, \DateTimeImmutable $am): void
    {
        $this->text = $textVerschluesselt;
        $this->modell = $modell;
        $this->promptVersion = $promptVersion;
        $this->entworfenAm = $am;
        $this->geaendertAm = $am;
        $this->entwurfAngefordertAm = null;
        $this->entwurfFehler = null;
    }

    /**
     * Der Entwurf scheiterte; der bisherige Text bleibt unverändert.
     */
    public function entwurfGescheitert(string $grund): void
    {
        $this->entwurfAngefordertAm = null;
        $this->entwurfFehler = mb_substr($grund, 0, 500);
    }
}

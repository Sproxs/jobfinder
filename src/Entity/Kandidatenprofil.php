<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\KandidatenprofilRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Lebenslauf und Prioritäten eines Jobsuchenden, Maßstab für jede Bewertung, dazu optional das Musteranschreiben als
 * Stilvorlage für Anschreiben (Konzept § 4.2, § 4.11); es zählt nicht zum Maßstab der Bewertung.
 * Genau eines pro Jobsuchendem; der Wohnort steht am Jobsuchenden.
 *
 * In der Datenbank stehen Lebenslauf, Prioritäten und Musteranschreiben nur verschlüsselt (#152, Verfahren und Schlüssel wie beim
 * API-Key, ADR 0006). Die Entität arbeitet mit dem Klartext; KandidatenprofilVerschluesselungListener entschlüsselt
 * nach dem Laden und verschlüsselt vor dem Schreiben. Lässt sich ein gespeicherter Wert nicht entschlüsseln, sind
 * Lebenslauf und Prioritäten leer, istEntschluesselbar() ist false, und die gespeicherten Werte bleiben unberührt.
 */
#[ORM\Entity(repositoryClass: KandidatenprofilRepository::class)]
class Kandidatenprofil
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    /** So, wie der Lebenslauf in der Datenbank steht: verschlüsselt, im Altbestand von vor #152 noch als Klartext */
    #[ORM\Column(name: 'lebenslauf', type: Types::TEXT)]
    private string $lebenslaufGespeichert = '';

    /** So, wie die Prioritäten in der Datenbank stehen, siehe $lebenslaufGespeichert */
    #[ORM\Column(name: 'prioritaeten', type: Types::TEXT)]
    private string $prioritaetenGespeichert = '';

    /** So, wie das Musteranschreiben in der Datenbank steht, siehe $lebenslaufGespeichert; leer = keins */
    #[ORM\Column(name: 'musteranschreiben', type: Types::TEXT, options: ['default' => ''])]
    private string $musteranschreibenGespeichert = '';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $geaendertAm;

    /** Klartext, nicht gemappt */
    private string $lebenslauf = '';

    /** Klartext, nicht gemappt */
    private string $prioritaeten = '';

    /** Klartext, nicht gemappt */
    private string $musteranschreiben = '';

    /** Ob der Klartext noch nicht (oder nicht mehr aktuell) verschlüsselt in den gespeicherten Werten steht */
    private bool $zuVerschluesseln = false;

    private bool $entschluesselbar = true;

    public function __construct(Jobsuchender $jobsuchender, string $lebenslauf, string $prioritaeten, \DateTimeImmutable $am)
    {
        $this->jobsuchender = $jobsuchender;
        $this->lebenslauf = $lebenslauf;
        $this->prioritaeten = $prioritaeten;
        $this->geaendertAm = $am;
        $this->zuVerschluesseln = true;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getLebenslauf(): string
    {
        return $this->lebenslauf;
    }

    public function getPrioritaeten(): string
    {
        return $this->prioritaeten;
    }

    /**
     * Stilvorlage für den Entwurf eines Anschreibens; leer = keine.
     */
    public function getMusteranschreiben(): string
    {
        return $this->musteranschreiben;
    }

    /**
     * Ändert das Musteranschreiben. „Geändert am“ bleibt: Bewertungen veralten dadurch nicht (Konzept § 5).
     */
    public function musteranschreibenAendern(string $musteranschreiben): void
    {
        if (!$this->entschluesselbar) {
            throw new \LogicException('Ein Kandidatenprofil, das sich nicht entschlüsseln lässt, wird nicht überschrieben.');
        }
        if ($musteranschreiben === $this->musteranschreiben) {
            return;
        }

        $this->musteranschreiben = $musteranschreiben;
        $this->zuVerschluesseln = true;
    }

    public function getGeaendertAm(): \DateTimeImmutable
    {
        return $this->geaendertAm;
    }

    /**
     * „Geändert am“ zählt nur weiter, wenn sich Lebenslauf oder Prioritäten wirklich ändern: Nur dann veralten die
     * Bewertungen (Konzept § 4.6), und nur dann zeigt die Trefferliste den Hinweis darauf.
     */
    public function aendern(string $lebenslauf, string $prioritaeten, \DateTimeImmutable $am): void
    {
        if (!$this->entschluesselbar) {
            throw new \LogicException('Ein Kandidatenprofil, das sich nicht entschlüsseln lässt, wird nicht überschrieben.');
        }

        if ($lebenslauf === $this->lebenslauf && $prioritaeten === $this->prioritaeten) {
            return;
        }

        $this->lebenslauf = $lebenslauf;
        $this->prioritaeten = $prioritaeten;
        $this->geaendertAm = $am;
        $this->zuVerschluesseln = true;
    }

    /**
     * False, wenn sich Lebenslauf oder Prioritäten nach dem Laden nicht entschlüsseln ließen (fehlender oder falscher
     * Server-Schlüssel, verfälschter Wert). Beide sind dann leer und lassen sich nicht ändern.
     */
    public function istEntschluesselbar(): bool
    {
        return $this->entschluesselbar;
    }

    /**
     * Ob der Klartext vor dem nächsten Schreiben verschlüsselt werden muss (neu oder geändert).
     */
    public function istZuVerschluesseln(): bool
    {
        return $this->zuVerschluesseln;
    }

    /**
     * Merkt das Kandidatenprofil zum Verschlüsseln vor, ohne dass sich der Inhalt ändert: für Altbestand, der noch
     * im Klartext gespeichert ist. „Geändert am“ bleibt.
     */
    public function verschluesselnVormerken(): void
    {
        if (!$this->entschluesselbar) {
            throw new \LogicException('Ein Kandidatenprofil, das sich nicht entschlüsseln lässt, wird nicht überschrieben.');
        }

        $this->zuVerschluesseln = true;
    }

    /**
     * Lebenslauf, Prioritäten und Musteranschreiben, wie sie in der Datenbank stehen. Nur für die Verschlüsselung.
     *
     * @return array{lebenslauf: string, prioritaeten: string, musteranschreiben: string}
     */
    public function gespeicherteWerte(): array
    {
        return ['lebenslauf' => $this->lebenslaufGespeichert, 'prioritaeten' => $this->prioritaetenGespeichert, 'musteranschreiben' => $this->musteranschreibenGespeichert];
    }

    /**
     * Setzt den Klartext nach dem Laden. Nur für die Verschlüsselung.
     */
    public function entschluesseltSetzen(string $lebenslauf, string $prioritaeten, string $musteranschreiben = ''): void
    {
        $this->lebenslauf = $lebenslauf;
        $this->prioritaeten = $prioritaeten;
        $this->musteranschreiben = $musteranschreiben;
        $this->entschluesselbar = true;
        $this->zuVerschluesseln = false;
    }

    /**
     * Nach dem Laden ließ sich ein Wert nicht entschlüsseln. Nur für die Verschlüsselung.
     */
    public function alsNichtEntschluesselbarMarkieren(): void
    {
        $this->lebenslauf = '';
        $this->prioritaeten = '';
        $this->musteranschreiben = '';
        $this->entschluesselbar = false;
        $this->zuVerschluesseln = false;
    }

    /**
     * Übernimmt die verschlüsselten Werte des aktuellen Klartexts. Nur für die Verschlüsselung.
     */
    public function verschluesseltSetzen(string $lebenslaufVerschluesselt, string $prioritaetenVerschluesselt, string $musteranschreibenVerschluesselt): void
    {
        if (!$this->entschluesselbar) {
            throw new \LogicException('Ein Kandidatenprofil, das sich nicht entschlüsseln lässt, wird nicht überschrieben.');
        }

        $this->lebenslaufGespeichert = $lebenslaufVerschluesselt;
        $this->prioritaetenGespeichert = $prioritaetenVerschluesselt;
        $this->musteranschreibenGespeichert = $musteranschreibenVerschluesselt;
        $this->zuVerschluesseln = false;
    }
}

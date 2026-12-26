<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UnverarbeiteteMailRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine nicht erkannte Mail (Glossar „Nicht erkannte Mail“, Konzept § 4.3, § 5, #250): eine Mail an eine Alert-Adresse,
 * aus der der Jobfinder keine Stelle erkannt hat, etwa Gmails Bestätigungsmail für die Weiterleitung, oder seit #292
 * eine, aus der er nur einen Teil der Stellen lesen konnte (`teilweiseGelesen`; die gelesenen sind übernommen).
 *
 * Sie gehört dem Jobsuchenden der Alert-Adresse, nur er sieht sie. Absender, Betreff und Inhalt stehen nur verschlüsselt
 * in der Tabelle (Verfahren und Server-Schlüssel wie die Dokumente); ver- und entschlüsselt wird in NichtErkannteMails,
 * nicht hier. Der Inhalt ist der Text der Mail ohne HTML, nicht die rohe Mail. Mit dem Konto verschwindet sie
 * (ON DELETE CASCADE), sonst 30 Tage nach `empfangenAm`.
 */
#[ORM\Entity(repositoryClass: UnverarbeiteteMailRepository::class)]
#[ORM\Index(name: 'idx_unverarbeitete_mail_jobsuchender', columns: ['jobsuchender_id'])]
#[ORM\Index(name: 'idx_unverarbeitete_mail_empfangen_am', columns: ['empfangen_am'])]
class UnverarbeiteteMail
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    /** Verschlüsselt; Adresse aus „From“, leer, wenn sie fehlt */
    #[ORM\Column(type: Types::TEXT)]
    private string $absender;

    /** Verschlüsselt; leer, wenn der Betreff fehlt */
    #[ORM\Column(type: Types::TEXT)]
    private string $betreff;

    #[ORM\Column]
    private \DateTimeImmutable $empfangenAm;

    /** Verschlüsselt: Text der Mail ohne HTML; null, wenn er nicht gelesen wurde (etwa zu groß) */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $text;

    /** Warum keine Stelle erkannt wurde, als Text für den Jobsuchenden (vom Jobfinder, nicht aus der Mail) */
    #[ORM\Column(type: Types::TEXT)]
    private string $fehler;

    /** Ob der Jobfinder einen Teil der Stellen gelesen und übernommen hat (#292); nur solche zeigt die Trefferliste */
    #[ORM\Column(options: ['default' => false])]
    private bool $teilweiseGelesen;

    /**
     * Absender, Betreff und Inhalt verschlüsselt.
     */
    public function __construct(Jobsuchender $jobsuchender, string $absender, string $betreff, \DateTimeImmutable $empfangenAm, ?string $text, string $fehler, bool $teilweiseGelesen = false)
    {
        $this->teilweiseGelesen = $teilweiseGelesen;
        $this->jobsuchender = $jobsuchender;
        $this->absender = $absender;
        $this->betreff = $betreff;
        $this->empfangenAm = $empfangenAm;
        $this->text = $text;
        $this->fehler = $fehler;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getAbsender(): string
    {
        return $this->absender;
    }

    public function getBetreff(): string
    {
        return $this->betreff;
    }

    public function getEmpfangenAm(): \DateTimeImmutable
    {
        return $this->empfangenAm;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function getFehler(): string
    {
        return $this->fehler;
    }

    public function istTeilweiseGelesen(): bool
    {
        return $this->teilweiseGelesen;
    }
}

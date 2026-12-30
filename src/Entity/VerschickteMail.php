<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Mail, die für eine automatische Bewerbung verschickt wurde (#303, Festlegung 7): festgehalten wie die
 * Bewerbungsmappe, je Mail ein Eintrag. Jede verschickte Mail bleibt, auch die aus dem Probelauf, wenn die Bewerbung
 * danach neu vorbereitet und echt verschickt wird (vom PO am 30.12.2026 entschieden).
 *
 * Im Probelauf ging die Mail an die eigene Adresse; `empfaenger` ist dann die Bewerbungsadresse, an die sie gegangen
 * wäre. Empfänger, Text und Dokumentnamen stehen nur verschlüsselt in der Tabelle (wie Ansprechpartner), die Dateien
 * selbst gar nicht. Mit der automatischen Bewerbung verschwindet sie (ON DELETE CASCADE), mit dem Treffer und dem
 * Konto also auch.
 *
 * @phpstan-import-type MappenEintrag from Mappe
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_verschickte_mail_bewerbung', columns: ['automatische_bewerbung_id'])]
class VerschickteMail
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'verschickteMails')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private AutomatischeBewerbung $automatischeBewerbung;

    /** Ob die Mail im Probelauf an die eigene Adresse ging */
    #[ORM\Column]
    private bool $probelauf;

    /** Bewerbungsadresse, an die die Mail ging (im Probelauf: gegangen wäre), verschlüsselt */
    #[ORM\Column(type: Types::TEXT)]
    private string $empfaenger;

    /** Ob der Empfänger eine Freemail-Adresse ist (Festlegung 2) */
    #[ORM\Column]
    private bool $istFreemail;

    /** Der verschickte Mailtext ohne den Hinweis des Probelaufs, verschlüsselt */
    #[ORM\Column(type: Types::TEXT)]
    private string $text;

    /**
     * Die angehängten Dokumente wie bei der Mappe: je Dokument ID, Art, Name (verschlüsselt) und SHA-256 des Inhalts.
     *
     * @var list<MappenEintrag>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $dokumente;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $verschicktAm;

    /**
     * @param string              $empfaenger verschlüsselt
     * @param string              $text       verschlüsselt
     * @param list<MappenEintrag> $dokumente
     */
    public function __construct(AutomatischeBewerbung $automatischeBewerbung, bool $probelauf, string $empfaenger, bool $istFreemail, string $text, array $dokumente, \DateTimeImmutable $verschicktAm)
    {
        $this->automatischeBewerbung = $automatischeBewerbung;
        $this->probelauf = $probelauf;
        $this->empfaenger = $empfaenger;
        $this->istFreemail = $istFreemail;
        $this->text = $text;
        $this->dokumente = $dokumente;
        $this->verschicktAm = $verschicktAm;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAutomatischeBewerbung(): AutomatischeBewerbung
    {
        return $this->automatischeBewerbung;
    }

    public function istProbelauf(): bool
    {
        return $this->probelauf;
    }

    /** Verschlüsselt */
    public function getEmpfaenger(): string
    {
        return $this->empfaenger;
    }

    public function istFreemail(): bool
    {
        return $this->istFreemail;
    }

    /** Verschlüsselt */
    public function getText(): string
    {
        return $this->text;
    }

    /**
     * @return list<MappenEintrag>
     */
    public function getDokumente(): array
    {
        return $this->dokumente;
    }

    public function getVerschicktAm(): \DateTimeImmutable
    {
        return $this->verschicktAm;
    }
}

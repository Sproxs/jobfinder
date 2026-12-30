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
 * letzten KI-Schritt, bei einem nur von Hand geschriebenen Text sind sie null. Aufgehoben wird nur die vorige Fassung:
 * der Text vor der letzten Überarbeitung per Anweisung (#216); „Rückgängig“ tauscht sie mit dem Text. Ältere Fassungen
 * gibt es nicht, und ein neuer Entwurf verwirft die vorige Fassung.
 *
 * Die Anweisung einer angeforderten Überarbeitung liegt verschlüsselt hier, bis der Worker sie verarbeitet hat; die
 * Message trägt nur IDs (Entscheidung des PO vom 17.12.2026). Jeder Abschluss des KI-Schritts (Erfolg, Fehler) und
 * jede Änderung, die ihn verwirft (Speichern von Hand, „Rückgängig“, neue Anforderung), löscht sie.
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

    /** Verschlüsselt; der Text vor der letzten Überarbeitung (#216), null = keine vorige Fassung */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $vorigeFassung = null;

    /** Verschlüsselt; die Anweisung der laufenden Überarbeitung (#216), null = keine */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $anweisung = null;

    /** Modell des letzten KI-Schritts; null = nur von Hand geschrieben */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $modell = null;

    /**
     * `prompt_version` des letzten KI-Schritts, ohne den Namen des Prompts: `prompts/anschreiben.md` (Entwurf),
     * `prompts/anschreiben-ueberarbeiten.md` (Überarbeitung) oder `prompts/bewerbung-mail.md` (automatische Bewerbung,
     * #302; dann steht die Prüfsumme dieses Texts als `mailtext_pruefsumme` an der AutomatischeBewerbung).
     */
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

    /**
     * Seit wann der angeforderte KI-Schritt (Entwurf oder, mit Anweisung, Überarbeitung) auf die geplante Aufgabe im
     * Claude-Abo wartet (#306); null = er wartet nicht darauf. Solange gilt er als laufend, ohne die 15 Minuten.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $aboAuftragSeit = null;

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

    /**
     * Die vorige Fassung, verschlüsselt; null = keine.
     */
    public function getVorigeFassung(): ?string
    {
        return $this->vorigeFassung;
    }

    /**
     * Die Anweisung der laufenden Überarbeitung, verschlüsselt; null = keine.
     */
    public function getAnweisung(): ?string
    {
        return $this->anweisung;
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

    public function getAboAuftragSeit(): ?\DateTimeImmutable
    {
        return $this->aboAuftragSeit;
    }

    /**
     * Ob gerade ein Entwurf im Worker läuft; einer, der länger als ENTWURF_HOECHSTENS_MINUTEN liegt, zählt nicht mehr.
     * Einer, der auf das Claude-Abo wartet (#306), läuft, bis das Ergebnis kommt, der Ersatz über den API-Key ihn
     * übernimmt oder der Jobsuchende ihn mit dem Wechsel auf „API-Key“ an den Worker gibt.
     */
    public function entwurfLaeuft(\DateTimeImmutable $jetzt): bool
    {
        return null !== $this->entwurfAngefordertAm
            && (null !== $this->aboAuftragSeit || $this->entwurfAngefordertAm > $jetzt->modify(\sprintf('-%d minutes', self::ENTWURF_HOECHSTENS_MINUTEN)));
    }

    /**
     * Ob der angeforderte KI-Schritt auf die geplante Aufgabe im Claude-Abo wartet (#306).
     */
    public function wartetAufAbo(): bool
    {
        return null !== $this->entwurfAngefordertAm && null !== $this->aboAuftragSeit;
    }

    /**
     * Der angeforderte KI-Schritt wartet auf die geplante Aufgabe im Claude-Abo (#306); die Anweisung einer
     * Überarbeitung bleibt bis dahin hier.
     */
    public function aufAboWarten(\DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = $am;
    }

    /**
     * Der KI-Schritt geht nicht mehr über das Abo, sondern über den API-Key (Ersatz nach 4 Stunden oder Wechsel der
     * Einstellung, #306): neu angefordert zum angegebenen Zeitpunkt, mit derselben Anweisung. Ein später
     * zurückgegebenes Ergebnis aus dem Abo passt danach nicht mehr.
     */
    public function aboErsatz(\DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->entwurfAngefordertAm = $am;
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
        $this->aboAuftragSeit = null;
        $this->text = $textVerschluesselt;
        $this->geaendertAm = $am;
        $this->entwurfAngefordertAm = null;
        $this->anweisung = null;
    }

    /**
     * Leeren und Speichern löscht auch die vorige Fassung, „Rückgängig“ entfällt (#216, Entscheidung des PO vom
     * 17.12.2026). Den Text selbst setzt textAendern(); ob er leer ist, weiß nur, wer ihn unverschlüsselt kennt.
     */
    public function vorigeFassungVerwerfen(): void
    {
        $this->vorigeFassung = null;
    }

    /**
     * Fordert einen KI-Schritt beim Worker an: einen Entwurf oder eine Überarbeitung (#216); beide sperren den Text, bis
     * sie fertig sind.
     */
    public function entwurfAnfordern(\DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->entwurfAngefordertAm = $am;
        $this->entwurfFehler = null;
        // Eine neue Anforderung verwirft eine liegengebliebene Überarbeitung samt Anweisung
        $this->anweisung = null;
    }

    /**
     * Fordert eine Überarbeitung an (#216); die Anweisung bleibt verschlüsselt hier, bis der Worker sie verarbeitet hat.
     *
     * @param string $anweisungVerschluesselt verschlüsselt
     */
    public function ueberarbeitungAnfordern(string $anweisungVerschluesselt, \DateTimeImmutable $am): void
    {
        $this->entwurfAnfordern($am);
        $this->anweisung = $anweisungVerschluesselt;
    }

    /**
     * Ein Entwurf ersetzt den Text; eine vorige Fassung gehört zum alten Text und verfällt.
     *
     * @param string $textVerschluesselt verschlüsselt
     */
    public function entwurfUebernehmen(string $textVerschluesselt, string $modell, int $promptVersion, \DateTimeImmutable $am): void
    {
        $this->vorigeFassung = null;
        $this->kiSchrittUebernehmen($textVerschluesselt, $modell, $promptVersion, $am);
    }

    /**
     * Eine Überarbeitung per Anweisung ersetzt den Text; der bisherige wird zur vorigen Fassung (#216).
     *
     * @param string $textVerschluesselt verschlüsselt
     */
    public function ueberarbeitungUebernehmen(string $textVerschluesselt, string $modell, int $promptVersion, \DateTimeImmutable $am): void
    {
        $this->vorigeFassung = $this->text;
        $this->kiSchrittUebernehmen($textVerschluesselt, $modell, $promptVersion, $am);
    }

    /**
     * „Rückgängig“ (#216): Die vorige Fassung wird wieder der Text, der bisherige Text die vorige Fassung; ein zweites
     * „Rückgängig“ holt ihn also zurück. Ohne vorige Fassung ändert sich nichts. Der letzte KI-Schritt bleibt vermerkt.
     *
     * @return bool ob es eine vorige Fassung gab
     */
    public function rueckgaengig(\DateTimeImmutable $am): bool
    {
        $this->aboAuftragSeit = null;
        if (null === $this->vorigeFassung) {
            return false;
        }
        [$this->text, $this->vorigeFassung] = [$this->vorigeFassung, $this->text];
        $this->geaendertAm = $am;
        // Wie beim Speichern von Hand: Eine liegengebliebene Anforderung ist verworfen, eine späte Message ersetzt den
        // wiederhergestellten Text nicht mehr (Konzept § 4.11)
        $this->entwurfAngefordertAm = null;
        $this->anweisung = null;

        return true;
    }

    private function kiSchrittUebernehmen(string $textVerschluesselt, string $modell, int $promptVersion, \DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->text = $textVerschluesselt;
        $this->modell = $modell;
        $this->promptVersion = $promptVersion;
        $this->entworfenAm = $am;
        $this->geaendertAm = $am;
        $this->entwurfAngefordertAm = null;
        $this->entwurfFehler = null;
        $this->anweisung = null;
    }

    /**
     * Der Entwurf oder die Überarbeitung scheiterte; der bisherige Text und die vorige Fassung bleiben unverändert.
     */
    public function entwurfGescheitert(string $grund): void
    {
        $this->aboAuftragSeit = null;
        $this->entwurfAngefordertAm = null;
        $this->entwurfFehler = mb_substr($grund, 0, 500);
        $this->anweisung = null;
    }
}

<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AutomatischeBewerbungRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Der Weg eines Treffers durch das automatische Bewerben (Glossar „Automatische Bewerbung“, Konzept § 4.12, ADR 0011).
 * Kein eigenes Objekt „Bewerbung“ (ADR 0010 B2): höchstens eine je Treffer, sie hängt an der Sichtung wie das
 * Anschreiben, dessen Text der Mailtext ist.
 *
 * Mit #302 entsteht sie auf Knopfdruck: Die KI schreibt den Mailtext, eine zweite KI prüft ihn, bei Mängeln wird genau
 * einmal neu geschrieben und erneut geprüft. Danach ist die Bewerbung bereit (versandfertig) oder wartet mit Gründen
 * und den Mängeln im Klartext. Der Fortschritt (nächster Schritt, Zahl der Schreibversuche) steht hier, damit es nach
 * einem erreichten Tageslimit am nächsten Tag dort weitergeht, wo es aufgehört hat.
 *
 * `mailtextPruefsumme` ist die SHA-256 des Texts, den die KI zuletzt für diese Bewerbung ins Anschreiben geschrieben
 * hat. Weicht das Anschreiben davon ab (von Hand geschrieben, entworfen oder überarbeitet), ist es ein eigenes
 * Anschreiben: Es wird nicht überschrieben, sondern nur geprüft (Konzept § 4.12, „Vorhandenes Anschreiben“).
 *
 * Mit #303 wird sie verschickt: Vor dem Versand steht ein Vermerk (`versandVermerktAm`, Zustand „wird verschickt“), damit
 * nie eine Mail doppelt rausgeht (Festlegung 4). Danach ist festgehalten, was rausging: Empfänger, Zeitpunkt, Text und
 * Dokumente, wie bei der Bewerbungsmappe. Im Probelauf ging die Mail an die eigene Adresse; `empfaenger` nennt dann, an
 * wen sie gegangen wäre. Nach dem Umschalten auf „Echt“ wird eine Bewerbung aus dem Probelauf nachgeholt und
 * überschreibt das Festgehaltene.
 *
 * Mängel, Empfänger und Text stehen nur verschlüsselt in der Tabelle (wie Ansprechpartner); der Betreff nennt nur
 * Stellentitel und Referenznummer der Anzeige. Mit der Sichtung verschwindet die Bewerbung (ON DELETE CASCADE), mit
 * dem Konto also auch.
 *
 * @phpstan-import-type MappenEintrag from Mappe
 */
#[ORM\Entity(repositoryClass: AutomatischeBewerbungRepository::class)]
class AutomatischeBewerbung
{
    /** Nach so vielen Minuten ohne Fortschritt gilt eine laufende Vorbereitung als hängengeblieben und lässt sich neu anstoßen */
    public const int HOECHSTENS_MINUTEN_OHNE_FORTSCHRITT = 15;

    /** Wie oft die KI den Mailtext höchstens schreibt: einmal und nach Mängeln genau einmal neu (Konzept § 4.12) */
    public const int HOECHSTENS_SCHREIBVERSUCHE = 2;

    public const string SCHRITT_SCHREIBEN = 'schreiben';
    public const string SCHRITT_PRUEFEN = 'pruefen';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Sichtung $sichtung;

    #[ORM\Column(length: 20, enumType: AutomatischeBewerbungZustand::class)]
    private AutomatischeBewerbungZustand $zustand = AutomatischeBewerbungZustand::WirdVorbereitet;

    /**
     * Werte von Wartegrund; leer, solange sie nicht wartet.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $gruende = [];

    /** Mängel aus der letzten Prüfung als JSON-Liste von Texten, verschlüsselt; null = keine */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $maengel = null;

    /** Betreff der Mail aus Stellentitel und, falls die Anzeige eine nennt, ihrer Referenznummer; null, solange kein Text geschrieben ist */
    #[ORM\Column(length: 300, nullable: true)]
    private ?string $betreff = null;

    /** Was als Nächstes läuft, solange sie vorbereitet wird: schreiben oder prüfen */
    #[ORM\Column(length: 10)]
    private string $naechsterSchritt = self::SCHRITT_SCHREIBEN;

    /** Wie oft die KI den Mailtext für diesen Anstoß schon geschrieben hat */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $schreibversuche = 0;

    /** SHA-256 des Texts, den die KI zuletzt ins Anschreiben geschrieben hat; null = noch keiner */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $mailtextPruefsumme = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $angestossenAm;

    /** Letzter Fortschritt (Schritt erledigt, Tageslimit erreicht); erkennt eine hängengebliebene Vorbereitung */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $geaendertAm;

    /** Wann das Tageslimit die Vorbereitung angehalten hat; am nächsten Tag geht es weiter. null = nicht angehalten */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tageslimitErreichtAm = null;

    /** Wann die Vorbereitung fertig wurde (bereit oder wartet) */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $vorbereitetAm = null;

    /** Für den Jobsuchenden: warum der letzte Schritt nicht ging (Tageslimit, KI nicht erreichbar …), ohne Angaben aus Profil oder Text */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $hinweis = null;

    /** Wann der Versand vermerkt wurde, unmittelbar bevor die Mail rausgeht (Festlegung 4); null = nie */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $versandVermerktAm = null;

    /** Ob der letzte Vermerk im Probelauf war, also an die eigene Adresse ging; bleibt nach „Erneut vorbereiten“ stehen */
    #[ORM\Column(options: ['default' => false])]
    private bool $probelauf = false;

    /** Wann die Mail zuletzt verschickt wurde (im Probelauf an die eigene Adresse); null = nie */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $verschicktAm = null;

    /** Bewerbungsadresse, an die die Mail ging (im Probelauf: gegangen wäre), verschlüsselt; null = noch nicht verschickt */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $empfaenger = null;

    /** Ob der Empfänger eine Freemail-Adresse ist (Festlegung 2) */
    #[ORM\Column(options: ['default' => false])]
    private bool $istFreemail = false;

    /** Der verschickte Mailtext, verschlüsselt; null = noch nicht verschickt */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $verschickterText = null;

    /**
     * Die angehängten Dokumente wie bei der Mappe: je Dokument ID, Art, Name (verschlüsselt) und SHA-256 des Inhalts;
     * die Dateien selbst werden nicht gespeichert. null = noch nicht verschickt.
     *
     * @var list<MappenEintrag>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $verschickteDokumente = null;

    public function __construct(Sichtung $sichtung, \DateTimeImmutable $am)
    {
        $this->sichtung = $sichtung;
        $this->angestossenAm = $am;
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

    public function getZustand(): AutomatischeBewerbungZustand
    {
        return $this->zustand;
    }

    /**
     * @return list<Wartegrund>
     */
    public function getGruende(): array
    {
        $gruende = [];
        foreach ($this->gruende as $wert) {
            $grund = Wartegrund::tryFrom($wert);
            if (null !== $grund) {
                $gruende[] = $grund;
            }
        }

        return $gruende;
    }

    /** Verschlüsselt; null = keine Mängel */
    public function getMaengel(): ?string
    {
        return $this->maengel;
    }

    public function getBetreff(): ?string
    {
        return $this->betreff;
    }

    public function getNaechsterSchritt(): string
    {
        return $this->naechsterSchritt;
    }

    public function getSchreibversuche(): int
    {
        return $this->schreibversuche;
    }

    public function getMailtextPruefsumme(): ?string
    {
        return $this->mailtextPruefsumme;
    }

    public function getAngestossenAm(): \DateTimeImmutable
    {
        return $this->angestossenAm;
    }

    public function getGeaendertAm(): \DateTimeImmutable
    {
        return $this->geaendertAm;
    }

    public function getTageslimitErreichtAm(): ?\DateTimeImmutable
    {
        return $this->tageslimitErreichtAm;
    }

    public function getVorbereitetAm(): ?\DateTimeImmutable
    {
        return $this->vorbereitetAm;
    }

    public function getHinweis(): ?string
    {
        return $this->hinweis;
    }

    /**
     * Ob die Vorbereitung gerade im Worker läuft: angestoßen, nicht vom Tageslimit angehalten und nicht hängengeblieben.
     */
    public function laeuft(\DateTimeImmutable $jetzt): bool
    {
        return AutomatischeBewerbungZustand::WirdVorbereitet === $this->zustand
            && null === $this->tageslimitErreichtAm
            && $this->geaendertAm > $jetzt->modify(\sprintf('-%d minutes', self::HOECHSTENS_MINUTEN_OHNE_FORTSCHRITT));
    }

    /**
     * Stößt die Vorbereitung neu an: von vorn, mit leeren Gründen und Mängeln. Die Prüfsumme des zuletzt geschriebenen
     * Texts bleibt, damit ein unveränderter Text aus einer früheren Vorbereitung nicht als eigenes Anschreiben gilt.
     * Was im Probelauf an die eigene Adresse ging, gilt danach nicht mehr (sie wird neu verschickt), sein Vermerk zählt
     * aber weiter als Probelauf für die Tagesgrenze; eine echt verschickte Bewerbung stößt niemand neu an
     * (Bewerbungsvorbereitung::sperrgrund()).
     */
    public function neuAnstossen(\DateTimeImmutable $am): void
    {
        if (null !== $this->verschicktAm && $this->probelauf) {
            $this->verschicktAm = null;
            $this->empfaenger = null;
            $this->istFreemail = false;
            $this->verschickterText = null;
            $this->verschickteDokumente = null;
            // Vermerk und `probelauf` bleiben: Die Mail ging im Probelauf raus und zählt dort für die Tagesgrenze, nicht als echter Versand
        }
        $this->zustand = AutomatischeBewerbungZustand::WirdVorbereitet;
        $this->gruende = [];
        $this->maengel = null;
        $this->naechsterSchritt = self::SCHRITT_SCHREIBEN;
        $this->schreibversuche = 0;
        $this->angestossenAm = $am;
        $this->geaendertAm = $am;
        $this->tageslimitErreichtAm = null;
        $this->vorbereitetAm = null;
        $this->hinweis = null;
    }

    /**
     * Setzt eine gescheiterte oder vom Tageslimit angehaltene Vorbereitung dort fort, wo sie aufgehört hat.
     */
    public function fortsetzen(\DateTimeImmutable $am): void
    {
        $this->zustand = AutomatischeBewerbungZustand::WirdVorbereitet;
        $this->angestossenAm = $am;
        $this->geaendertAm = $am;
        $this->tageslimitErreichtAm = null;
        $this->hinweis = null;
    }

    /**
     * Die KI hat den Mailtext geschrieben; als Nächstes wird geprüft.
     */
    public function geschrieben(string $pruefsumme, string $betreff, \DateTimeImmutable $am): void
    {
        $this->mailtextPruefsumme = $pruefsumme;
        $this->betreff = mb_substr($betreff, 0, 300);
        ++$this->schreibversuche;
        $this->naechsterSchritt = self::SCHRITT_PRUEFEN;
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Ein eigenes Anschreiben wird nicht geschrieben, nur geprüft; der Betreff entsteht trotzdem.
     */
    public function ohneSchreibenPruefen(string $betreff, \DateTimeImmutable $am): void
    {
        $this->betreff = mb_substr($betreff, 0, 300);
        $this->naechsterSchritt = self::SCHRITT_PRUEFEN;
        $this->geaendertAm = $am;
    }

    /**
     * Die Prüfung fand Mängel, und es bleibt ein Schreibversuch: Die KI schreibt mit den Mängeln neu.
     *
     * @param string $maengel verschlüsselt
     */
    public function neuSchreiben(string $maengel, \DateTimeImmutable $am): void
    {
        $this->maengel = $maengel;
        $this->naechsterSchritt = self::SCHRITT_SCHREIBEN;
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Die Vorbereitung ist fertig: ohne Gründe bereit, sonst wartet sie.
     *
     * @param list<Wartegrund> $gruende
     * @param string|null      $maengel verschlüsselt; null = keine
     */
    public function abschliessen(array $gruende, ?string $maengel, \DateTimeImmutable $am): void
    {
        $this->gruende = array_values(array_unique(array_map(static fn (Wartegrund $grund): string => $grund->value, $gruende)));
        $this->maengel = $maengel;
        $this->zustand = [] === $this->gruende ? AutomatischeBewerbungZustand::Bereit : AutomatischeBewerbungZustand::Wartet;
        $this->vorbereitetAm = $am;
        $this->geaendertAm = $am;
        $this->tageslimitErreichtAm = null;
        $this->hinweis = null;
    }

    /**
     * Das Tageslimit für Anschreiben ist erreicht; am nächsten Tag geht es weiter (AutomatischeBewerbungenFortsetzen).
     */
    public function tageslimitErreicht(string $hinweis, \DateTimeImmutable $am): void
    {
        $this->tageslimitErreichtAm = $am;
        $this->geaendertAm = $am;
        $this->hinweis = mb_substr($hinweis, 0, 500);
    }

    /**
     * Ein Schritt scheiterte; der Fortschritt bleibt, der Jobsuchende stößt erneut an.
     */
    public function scheitern(string $hinweis, \DateTimeImmutable $am): void
    {
        $this->zustand = AutomatischeBewerbungZustand::Gescheitert;
        $this->geaendertAm = $am;
        $this->tageslimitErreichtAm = null;
        $this->hinweis = mb_substr($hinweis, 0, 500);
    }

    public function getVersandVermerktAm(): ?\DateTimeImmutable
    {
        return $this->versandVermerktAm;
    }

    public function istProbelauf(): bool
    {
        return $this->probelauf;
    }

    public function getVerschicktAm(): ?\DateTimeImmutable
    {
        return $this->verschicktAm;
    }

    /** Verschlüsselt; null = noch nicht verschickt */
    public function getEmpfaenger(): ?string
    {
        return $this->empfaenger;
    }

    public function istFreemail(): bool
    {
        return $this->istFreemail;
    }

    /** Verschlüsselt; null = noch nicht verschickt */
    public function getVerschickterText(): ?string
    {
        return $this->verschickterText;
    }

    /**
     * @return list<MappenEintrag>
     */
    public function getVerschickteDokumente(): array
    {
        return $this->verschickteDokumente ?? [];
    }

    /**
     * Ob für diese Bewerbung schon eine Mail im Probelauf vermerkt ist (an die eigene Adresse). Bleibt nach „Erneut
     * vorbereiten“ wahr, bis sie echt vermerkt wird.
     */
    public function hatteProbelaufMail(): bool
    {
        return $this->probelauf && null !== $this->versandVermerktAm;
    }

    /**
     * Ein im Probelauf bearbeitetes Anschreiben hat die Prüfung bestanden (Konzept § 4.12, #303): Es gilt ab jetzt als
     * der geprüfte Mailtext dieser Bewerbung.
     */
    public function geprueftenTextUebernehmen(string $pruefsumme): void
    {
        $this->mailtextPruefsumme = $pruefsumme;
    }

    /**
     * Ob die Vorbereitung sich (erneut) anstoßen lässt, ohne die Regel „nie doppelt“ zu verletzen: nicht, solange der
     * Versand läuft, nach einem echten Versand und wenn nach einem echten Vermerk unklar ist, ob die Mail ankam.
     */
    public function istVersandAbgeschlossenOderUnklar(): bool
    {
        return match ($this->zustand) {
            AutomatischeBewerbungZustand::WirdVerschickt, AutomatischeBewerbungZustand::Verschickt => true,
            AutomatischeBewerbungZustand::Wartet => !$this->probelauf && \in_array(Wartegrund::VersandUnklar->value, $this->gruende, true),
            default => false,
        };
    }

    /**
     * Die Mail ist raus (#303): festhalten, was verschickt wurde. Im Probelauf ging sie an die eigene Adresse, `empfaenger`
     * ist die Adresse, an die sie gegangen wäre.
     *
     * @param string              $empfaenger verschlüsselt
     * @param string              $text       verschlüsselt
     * @param list<MappenEintrag> $dokumente
     */
    public function verschickt(bool $probelauf, string $empfaenger, bool $istFreemail, string $text, array $dokumente, \DateTimeImmutable $am): void
    {
        $this->zustand = $probelauf ? AutomatischeBewerbungZustand::ProbelaufVerschickt : AutomatischeBewerbungZustand::Verschickt;
        $this->probelauf = $probelauf;
        $this->empfaenger = $empfaenger;
        $this->istFreemail = $istFreemail;
        $this->verschickterText = $text;
        $this->verschickteDokumente = $dokumente;
        $this->verschicktAm = $am;
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Der Versand brach ab, bevor der Mailserver etwas annehmen konnte (keine Verbindung, Anmeldung abgelehnt): Die
     * Bewerbung geht zurück in den Zustand vor dem Vermerk, versandfertig oder im Probelauf verschickt. Der Vermerk
     * zählt nicht für die Tagesgrenze, denn es ging sicher nichts raus: Er wird gelöscht, nach einem Probelauf steht
     * wieder der Zeitpunkt der Mail im Probelauf da.
     */
    public function versandNichtBegonnen(string $hinweis, \DateTimeImmutable $am): void
    {
        if (null !== $this->verschicktAm) {
            $this->zustand = AutomatischeBewerbungZustand::ProbelaufVerschickt;
            $this->probelauf = true;
            $this->versandVermerktAm = $this->verschicktAm;
        } else {
            $this->zustand = AutomatischeBewerbungZustand::Bereit;
            $this->probelauf = false;
            $this->versandVermerktAm = null;
        }
        $this->geaendertAm = $am;
        $this->hinweis = mb_substr($hinweis, 0, 500);
    }

    /**
     * Der Mailserver hat die Empfängeradresse nicht angenommen, bevor etwas rausging: Wie bei einem nicht begonnenen
     * Versand zählt der Vermerk nicht, aber ein neuer Versuch an dieselbe Adresse scheiterte wieder; sie wartet.
     */
    public function adresseAbgelehnt(\DateTimeImmutable $am): void
    {
        $this->versandNichtBegonnen('', $am);
        $this->vorDemVersandWarten(Wartegrund::BewerbungsadresseUngueltig, $am);
    }

    /**
     * Nach dem Vermerk ist unklar, ob die Mail ankam: Sie wartet und wird nie wiederholt (Festlegung 4).
     */
    public function versandUnklar(\DateTimeImmutable $am): void
    {
        $this->zustand = AutomatischeBewerbungZustand::Wartet;
        $this->gruende = [Wartegrund::VersandUnklar->value];
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Die letzte Prüfung vor dem Versand fand einen Grund, nicht automatisch zu verschicken (keine Bewerbungsadresse,
     * Firma in 90 Tagen, Anhang): Die Bewerbung wartet mit diesem Grund; Mängel und Betreff bleiben.
     */
    public function vorDemVersandWarten(Wartegrund $grund, \DateTimeImmutable $am): void
    {
        $this->zustand = AutomatischeBewerbungZustand::Wartet;
        $this->gruende = [$grund->value];
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Ein Hinweis, warum gerade nichts rausgeht (etwa pausierter Versand), ohne den Zustand zu ändern.
     */
    public function versandHinweis(?string $hinweis): void
    {
        $this->hinweis = null === $hinweis ? null : mb_substr($hinweis, 0, 500);
    }
}

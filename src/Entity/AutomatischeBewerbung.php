<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AutomatischeBewerbungRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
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
 * `mailtextPruefsumme` ist die SHA-256 des geprüften Mailtexts: des Texts, den die KI zuletzt für diese Bewerbung ins
 * Anschreiben geschrieben hat, oder eines im Probelauf bearbeiteten Texts, der die Prüfung bestanden hat (#303). Weicht
 * das Anschreiben davon ab (von Hand geschrieben, entworfen oder überarbeitet), ist es ein eigenes Anschreiben: Es wird
 * nicht überschrieben, sondern nur geprüft (Konzept § 4.12, „Vorhandenes Anschreiben“). Ein übernommener Text aus dem
 * Probelauf (`mailtextUebernommen`) trägt die Prüfsumme und bleibt trotzdem eigenes: Auch er wird nur geprüft.
 *
 * Mit #303 wird sie verschickt: Vor dem Versand steht ein Vermerk (`versandVermerktAm`, Zustand „wird verschickt“), damit
 * keine Mail ungewollt doppelt rausgeht (Festlegung 4). Jede verschickte Mail ist danach festgehalten (VerschickteMail),
 * wie bei der Bewerbungsmappe: auch die aus dem Probelauf, wenn die Bewerbung danach neu vorbereitet oder nach dem
 * Umschalten auf „Echt“ nachgeholt wird.
 *
 * Die Mängel stehen nur verschlüsselt in der Tabelle (wie Ansprechpartner); der Betreff nennt nur Stellentitel und
 * Referenznummer der Anzeige. Mit der Sichtung verschwindet die Bewerbung (ON DELETE CASCADE), mit dem Konto also auch.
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

    /**
     * Ob die Anzeige nach dem Gehaltswunsch fragt, wie die schreibende KI es zuletzt gemeldet hat (Korrektur zu #302)
     * oder, bei einem Text, den die KI nicht geschrieben hat, die Prüfung (Entscheidung des PO vom 30.12.2026);
     * null = für diesen Anstoß noch nichts gemeldet.
     */
    #[ORM\Column(nullable: true)]
    private ?bool $anzeigeFragtGehaltswunsch = null;

    /** Ob die Anzeige nach dem Startdatum fragt, wie die schreibende KI oder die Prüfung es zuletzt gemeldet hat; null wie beim Gehaltswunsch */
    #[ORM\Column(nullable: true)]
    private ?bool $anzeigeFragtStartdatum = null;

    /** SHA-256 des geprüften Mailtexts (zuletzt von der KI geschrieben oder im Probelauf bearbeitet und geprüft); null = noch keiner */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $mailtextPruefsumme = null;

    /**
     * prompt_version von `prompts/bewerbung-mail.md`, mit der die Vorbereitung den geprüften Mailtext geschrieben hat
     * (#341, Entscheidung des PO vom 01.01.2027). Anders als die prompt_version am Anschreiben bleibt sie bei
     * „Überarbeiten“ und „Rückgängig“ stehen. null = kein von der KI geschriebener Text oder eine Bewerbung von vor #341
     * (die Migration belegt den Merker nicht vor, weil die Version nicht sicher bekannt ist); ein solcher Text gilt für
     * die einmalige Neufassung als alt (EinmaligeNeufassung::alterGepruefterText()).
     */
    #[ORM\Column(nullable: true)]
    private ?int $mailtextPromptVersion = null;

    /**
     * Ob der geprüfte Mailtext ein im Probelauf bearbeiteter Text des Jobsuchenden ist, der die Prüfung bestanden hat
     * (#303). Dann trägt er zwar die Prüfsumme, die KI schreibt ihn aber nie neu. false = von der KI geschrieben.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $mailtextUebernommen = false;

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

    /**
     * Seit wann der nächste Schritt (schreiben oder prüfen) auf die geplante Aufgabe im Claude-Abo wartet (#306); null =
     * er wartet nicht darauf. Solange läuft die Vorbereitung, ohne die 15 Minuten.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $aboAuftragSeit = null;

    /** Wann der Versand vermerkt wurde, unmittelbar bevor die Mail rausgeht (Festlegung 4); null = nie */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $versandVermerktAm = null;

    /** Ob der letzte Vermerk im Probelauf war, also an die eigene Adresse ging; bleibt nach „Erneut vorbereiten“ stehen */
    #[ORM\Column(options: ['default' => false])]
    private bool $probelauf = false;

    /**
     * Wann sie zuletzt versandfertig wurde (#333): nach der Vorbereitung, nach „Abschicken“ oder weil der Treffer eine
     * Bewerbungsadresse bekam; null = nicht versandfertig oder vor #333. Ein nicht begonnener Versand ändert es nicht.
     * Wurde sie am selben Tag in den Versandzeiten versandfertig, wartet sie mit Wunsch „Bewerben“ und nach „Abschicken“
     * keinen Abstand ab (Versandabstand::sofort()).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $versandfertigAm = null;

    /** Ob der Jobsuchende sie mit „Abschicken“ freigegeben hat (#333); „Erneut vorbereiten“ setzt es zurück */
    #[ORM\Column(options: ['default' => false])]
    private bool $vonHandFreigegeben = false;

    /**
     * Technisch (#333): Vor diesem Zeitpunkt versucht der Versand sie nicht erneut, etwa nachdem der Mailserver nicht
     * erreichbar war oder der Anhang sich gerade nicht bilden ließ; null = sofort.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $naechsterVersuchAb = null;

    /**
     * Jede verschickte Mail, älteste zuerst; keine wird überschrieben oder gelöscht, solange die Bewerbung besteht.
     *
     * @var Collection<int, VerschickteMail>
     */
    #[ORM\OneToMany(targetEntity: VerschickteMail::class, mappedBy: 'automatischeBewerbung', cascade: ['persist'])]
    #[ORM\OrderBy(['verschicktAm' => 'ASC', 'id' => 'ASC'])]
    private Collection $verschickteMails;

    public function __construct(Sichtung $sichtung, \DateTimeImmutable $am)
    {
        $this->sichtung = $sichtung;
        $this->angestossenAm = $am;
        $this->geaendertAm = $am;
        $this->verschickteMails = new ArrayCollection();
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

    public function getAnzeigeFragtGehaltswunsch(): ?bool
    {
        return $this->anzeigeFragtGehaltswunsch;
    }

    public function getAnzeigeFragtStartdatum(): ?bool
    {
        return $this->anzeigeFragtStartdatum;
    }

    public function getMailtextPruefsumme(): ?string
    {
        return $this->mailtextPruefsumme;
    }

    public function getMailtextPromptVersion(): ?int
    {
        return $this->mailtextPromptVersion;
    }

    public function istMailtextUebernommen(): bool
    {
        return $this->mailtextUebernommen;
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

    public function getAboAuftragSeit(): ?\DateTimeImmutable
    {
        return $this->aboAuftragSeit;
    }

    /**
     * Ob die Vorbereitung gerade im Worker läuft: angestoßen, nicht vom Tageslimit angehalten und nicht hängengeblieben.
     * Wartet der nächste Schritt auf das Claude-Abo (#306), läuft sie, bis das Ergebnis oder der Ersatz kommt.
     */
    public function laeuft(\DateTimeImmutable $jetzt): bool
    {
        return AutomatischeBewerbungZustand::WirdVorbereitet === $this->zustand
            && null === $this->tageslimitErreichtAm
            && (null !== $this->aboAuftragSeit || $this->geaendertAm > $jetzt->modify(\sprintf('-%d minutes', self::HOECHSTENS_MINUTEN_OHNE_FORTSCHRITT)));
    }

    /**
     * Ob der nächste Schritt auf die geplante Aufgabe im Claude-Abo wartet (#306).
     */
    public function wartetAufAbo(): bool
    {
        return AutomatischeBewerbungZustand::WirdVorbereitet === $this->zustand && null !== $this->aboAuftragSeit;
    }

    /**
     * Der nächste Schritt wartet auf die geplante Aufgabe im Claude-Abo (#306).
     */
    public function aufAboWarten(\DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = $am;
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Der Schritt geht nicht mehr über das Abo, sondern über den API-Key (Ersatz nach 4 Stunden oder Wechsel der
     * Einstellung, #306). Ein später zurückgegebenes Ergebnis aus dem Abo passt danach nicht mehr.
     */
    public function aboErsatz(\DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->geaendertAm = $am;
    }

    /**
     * Stößt die Vorbereitung neu an: von vorn, mit leeren Gründen und Mängeln und ohne Meldung, wonach die Anzeige
     * fragt. Die Prüfsumme des zuletzt geschriebenen
     * Texts bleibt, damit ein unveränderter Text aus einer früheren Vorbereitung nicht als eigenes Anschreiben gilt.
     * Eine Mail aus dem Probelauf bleibt festgehalten (VerschickteMail), die Bewerbung wird danach aber neu verschickt;
     * Vermerk und `probelauf` bleiben, damit sie für die Tagesgrenze als Probelauf zählt, nicht als echter Versand. Eine
     * echt verschickte Bewerbung stößt niemand neu an (Bewerbungsvorbereitung::sperrgrund()).
     */
    public function neuAnstossen(\DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->zustand = AutomatischeBewerbungZustand::WirdVorbereitet;
        $this->gruende = [];
        $this->maengel = null;
        $this->naechsterSchritt = self::SCHRITT_SCHREIBEN;
        $this->schreibversuche = 0;
        $this->anzeigeFragtGehaltswunsch = null;
        $this->anzeigeFragtStartdatum = null;
        $this->angestossenAm = $am;
        $this->geaendertAm = $am;
        $this->tageslimitErreichtAm = null;
        $this->vorbereitetAm = null;
        $this->hinweis = null;
        $this->versandfertigAm = null;
        $this->vonHandFreigegeben = false;
        $this->naechsterVersuchAb = null;
    }

    /**
     * Setzt eine gescheiterte oder vom Tageslimit angehaltene Vorbereitung dort fort, wo sie aufgehört hat.
     */
    public function fortsetzen(\DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->zustand = AutomatischeBewerbungZustand::WirdVorbereitet;
        $this->angestossenAm = $am;
        $this->geaendertAm = $am;
        $this->tageslimitErreichtAm = null;
        $this->hinweis = null;
    }

    /**
     * Die KI hat den Mailtext geschrieben und gemeldet, ob die Anzeige nach Gehaltswunsch und Startdatum fragt; als
     * Nächstes wird geprüft. `$promptVersion` ist die von `prompts/bewerbung-mail.md`.
     */
    public function geschrieben(string $pruefsumme, int $promptVersion, string $betreff, bool $anzeigeFragtGehaltswunsch, bool $anzeigeFragtStartdatum, \DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->mailtextPruefsumme = $pruefsumme;
        $this->mailtextPromptVersion = $promptVersion;
        $this->mailtextUebernommen = false;
        $this->anzeigeFragtGehaltswunsch = $anzeigeFragtGehaltswunsch;
        $this->anzeigeFragtStartdatum = $anzeigeFragtStartdatum;
        $this->betreff = mb_substr($betreff, 0, 300);
        ++$this->schreibversuche;
        $this->naechsterSchritt = self::SCHRITT_PRUEFEN;
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Die Prüfung eines Texts, den die KI nicht geschrieben hat, hat gemeldet, ob die Anzeige nach Gehaltswunsch und
     * Startdatum fragt (Entscheidung des PO vom 30.12.2026); die Meldung gilt für den Abschluss.
     */
    public function nachfrageGeprueft(bool $anzeigeFragtGehaltswunsch, bool $anzeigeFragtStartdatum): void
    {
        $this->anzeigeFragtGehaltswunsch = $anzeigeFragtGehaltswunsch;
        $this->anzeigeFragtStartdatum = $anzeigeFragtStartdatum;
    }

    /**
     * Ein eigenes Anschreiben wird nicht geschrieben, nur geprüft; der Betreff entsteht trotzdem.
     */
    public function ohneSchreibenPruefen(string $betreff, \DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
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
        $this->aboAuftragSeit = null;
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
        $this->aboAuftragSeit = null;
        $this->gruende = array_values(array_unique(array_map(static fn (Wartegrund $grund): string => $grund->value, $gruende)));
        $this->maengel = $maengel;
        $this->zustand = [] === $this->gruende ? AutomatischeBewerbungZustand::Bereit : AutomatischeBewerbungZustand::Wartet;
        $this->versandfertigAm = AutomatischeBewerbungZustand::Bereit === $this->zustand ? self::inPhpZeitzone($am) : null;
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
        $this->aboAuftragSeit = null;
        $this->tageslimitErreichtAm = $am;
        $this->geaendertAm = $am;
        $this->hinweis = mb_substr($hinweis, 0, 500);
    }

    /**
     * Ein Schritt scheiterte; der Fortschritt bleibt, der Jobsuchende stößt erneut an.
     */
    public function scheitern(string $hinweis, \DateTimeImmutable $am): void
    {
        $this->aboAuftragSeit = null;
        $this->zustand = AutomatischeBewerbungZustand::Gescheitert;
        $this->geaendertAm = $am;
        $this->tageslimitErreichtAm = null;
        $this->hinweis = mb_substr($hinweis, 0, 500);
    }

    public function getVersandVermerktAm(): ?\DateTimeImmutable
    {
        return $this->versandVermerktAm;
    }

    public function getVersandfertigAm(): ?\DateTimeImmutable
    {
        return $this->versandfertigAm;
    }

    public function istVonHandFreigegeben(): bool
    {
        return $this->vonHandFreigegeben;
    }

    public function getNaechsterVersuchAb(): ?\DateTimeImmutable
    {
        return $this->naechsterVersuchAb;
    }

    /**
     * Der Versand versucht sie frühestens ab dann erneut (#333), etwa nach einem nicht erreichbaren Mailserver.
     */
    public function spaeterVersuchen(\DateTimeImmutable $ab): void
    {
        $this->naechsterVersuchAb = self::inPhpZeitzone($ab);
    }

    /**
     * Gespeichert wird die Uhrzeit ohne Zeitzone und in der Zeitzone von PHP gelesen; ein Zeitpunkt aus einer anderen
     * Zeitzone (etwa einer Uhr in Europe/Berlin, während PHP in UTC läuft) wird deshalb vorher umgerechnet (#333).
     */
    private static function inPhpZeitzone(\DateTimeImmutable $zeitpunkt): \DateTimeImmutable
    {
        return $zeitpunkt->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function istProbelauf(): bool
    {
        return $this->probelauf;
    }

    /**
     * Jede verschickte Mail, älteste zuerst.
     *
     * @return list<VerschickteMail>
     */
    public function getVerschickteMails(): array
    {
        return array_values($this->verschickteMails->toArray());
    }

    /**
     * Ob für diese Bewerbung schon eine Mail im Probelauf an die eigene Adresse ging; bleibt nach „Erneut vorbereiten“
     * und nach dem echten Versand wahr.
     */
    public function hatteProbelaufMail(): bool
    {
        return $this->verschickteMails->exists(static fn (int $schluessel, VerschickteMail $mail): bool => $mail->istProbelauf());
    }

    /**
     * Ein im Probelauf bearbeitetes Anschreiben hat die Prüfung bestanden (Konzept § 4.12, #303): Es gilt ab jetzt als
     * der geprüfte Mailtext dieser Bewerbung. Er bleibt der Text des Jobsuchenden: Ein weiteres „Erneut vorbereiten“ prüft
     * ihn nur wieder (istMailtextUebernommen()).
     */
    public function geprueftenTextUebernehmen(string $pruefsumme): void
    {
        $this->mailtextPruefsumme = $pruefsumme;
        $this->mailtextUebernommen = true;
    }

    /**
     * „Abschicken“ an einer wartenden Bewerbung (Konzept § 4.12, „Abschicken von Hand“, #304): eine Freigabe im
     * Einzelfall. Sie ersetzt nur die Gründe, die den Text betreffen (Bewerbungsfreigabe prüft das vorher); danach ist
     * die Bewerbung versandfertig und geht den Weg einer automatischen, mit dem Text, der jetzt im Anschreiben steht.
     * Ist das ein eigener Text des Jobsuchenden, bleibt er seiner und wird nie überschrieben (wie ein übernommener Text
     * aus dem Probelauf); die Mängel bleiben zur Ansicht stehen.
     */
    public function freigeben(string $pruefsumme, \DateTimeImmutable $am): void
    {
        if ($pruefsumme !== $this->mailtextPruefsumme) {
            $this->mailtextPruefsumme = $pruefsumme;
            $this->mailtextUebernommen = true;
        }
        $this->zustand = AutomatischeBewerbungZustand::Bereit;
        $this->gruende = [];
        $this->geaendertAm = $am;
        $this->hinweis = null;
        $this->versandfertigAm = self::inPhpZeitzone($am);
        $this->vonHandFreigegeben = true;
        $this->naechsterVersuchAb = null;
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
     * Die Mail ist raus (#303): festhalten, was verschickt wurde, als weitere VerschickteMail; frühere bleiben. Im
     * Probelauf ging sie an die eigene Adresse, `empfaenger` ist die Adresse, an die sie gegangen wäre.
     *
     * @param string              $empfaenger verschlüsselt
     * @param string              $text       verschlüsselt
     * @param list<MappenEintrag> $dokumente
     */
    public function verschickt(bool $probelauf, string $empfaenger, bool $istFreemail, string $text, array $dokumente, \DateTimeImmutable $am): void
    {
        $this->zustand = $probelauf ? AutomatischeBewerbungZustand::ProbelaufVerschickt : AutomatischeBewerbungZustand::Verschickt;
        $this->probelauf = $probelauf;
        $this->verschickteMails->add(new VerschickteMail($this, $probelauf, $empfaenger, $istFreemail, $text, $dokumente, $am));
        $this->geaendertAm = $am;
        $this->hinweis = null;
    }

    /**
     * Der Versand brach ab, bevor der Mailserver etwas annehmen konnte (keine Verbindung, Anmeldung abgelehnt): Die
     * Bewerbung geht zurück in den Zustand vor dem Vermerk, versandfertig oder im Probelauf verschickt. Der Vermerk
     * zählt nicht für die Tagesgrenze, denn es ging sicher nichts raus: Er wird gelöscht; ging sie vorher im Probelauf
     * raus und wurde seither nicht neu vorbereitet, steht wieder der Zeitpunkt der letzten Mail im Probelauf da.
     *
     * @param AutomatischeBewerbungZustand $vorher der Zustand vor dem Vermerk
     */
    public function versandNichtBegonnen(AutomatischeBewerbungZustand $vorher, string $hinweis, \DateTimeImmutable $am): void
    {
        $letzteProbelaufMail = AutomatischeBewerbungZustand::ProbelaufVerschickt === $vorher ? $this->letzteProbelaufMail() : null;
        if (null !== $letzteProbelaufMail) {
            $this->zustand = AutomatischeBewerbungZustand::ProbelaufVerschickt;
            $this->probelauf = true;
            $this->versandVermerktAm = $letzteProbelaufMail->getVerschicktAm();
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
    public function adresseAbgelehnt(AutomatischeBewerbungZustand $vorher, \DateTimeImmutable $am): void
    {
        $this->versandNichtBegonnen($vorher, '', $am);
        $this->vorDemVersandWarten(Wartegrund::BewerbungsadresseUngueltig, $am);
    }

    private function letzteProbelaufMail(): ?VerschickteMail
    {
        $letzte = null;
        foreach ($this->verschickteMails as $mail) {
            if ($mail->istProbelauf()) {
                $letzte = $mail;
            }
        }

        return $letzte;
    }

    /**
     * Nach dem Vermerk ist unklar, ob die Mail ankam (auch nach der einen Wiederholung einer abgebrochenen Übergabe):
     * Sie wartet und wird nicht mehr wiederholt (Festlegung 4).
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
     * Sie wartete nur auf eine Bewerbungsadresse, und der Treffer hat jetzt eine (#325): wieder versandfertig, mit
     * demselben geprüften Text. Ging sie vorher im Probelauf raus, holt der Versand sie wie eine versandfertige nach.
     *
     * @return bool ob sie jetzt wieder versandfertig ist (false: sie wartete nicht nur auf die Adresse)
     */
    public function adresseNachgetragen(\DateTimeImmutable $am): bool
    {
        if (AutomatischeBewerbungZustand::Wartet !== $this->zustand || [Wartegrund::KeineBewerbungsadresse->value] !== $this->gruende) {
            return false;
        }
        $this->zustand = AutomatischeBewerbungZustand::Bereit;
        $this->gruende = [];
        $this->geaendertAm = $am;
        $this->hinweis = null;
        $this->versandfertigAm = self::inPhpZeitzone($am);

        return true;
    }

    /**
     * Sie wartete nur, weil an dieselbe Firma in 90 Tagen schon eine Bewerbung ging, und der Jobsuchende hat nach
     * „Bewerben“ bestätigt, dass sie trotzdem rausgehen soll (#344): wieder versandfertig, mit demselben geprüften Text.
     *
     * @return bool ob sie jetzt wieder versandfertig ist (false: sie wartete nicht nur darauf)
     */
    public function firmaBestaetigt(\DateTimeImmutable $am): bool
    {
        if (AutomatischeBewerbungZustand::Wartet !== $this->zustand || [Wartegrund::FirmaInNeunzigTagen->value] !== $this->gruende) {
            return false;
        }
        $this->zustand = AutomatischeBewerbungZustand::Bereit;
        $this->gruende = [];
        $this->geaendertAm = $am;
        $this->hinweis = null;
        $this->versandfertigAm = self::inPhpZeitzone($am);

        return true;
    }

    /**
     * Ein Hinweis, warum gerade nichts rausgeht (etwa pausierter Versand), ohne den Zustand zu ändern.
     */
    public function versandHinweis(?string $hinweis): void
    {
        $this->hinweis = null === $hinweis ? null : mb_substr($hinweis, 0, 500);
    }
}

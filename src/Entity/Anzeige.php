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
 * Privat sind manuelle Anzeigen (Quelle „manuell“) und Anzeigen aus Mails (Quelle je Portal, z. B. „linkedin“;
 * Konzept § 4.4 „Private Anzeigen“, ADR 0007, E6). Eine private Anzeige gehört ihrem Jobsuchenden („hinzugefügt von“:
 * bei einer manuellen Anzeige der Ersteller, bei einer Anzeige aus einer Mail der Empfänger), und nur er sieht sie.
 * Ihre Angaben (Firma, Titel, Beschreibung, Arbeitsmodell, Orte über StellenOrt) stehen an der Anzeige statt an der Stelle, weil sie
 * nur für ihn gelten (§ 4.4); was er davon sieht, berechnet Stelle::fuer().
 *
 * Die externe ID einer Anzeige aus einer Mail ist `<ID des Empfängers>:<ID der Stelle beim Portal>`, damit zwei
 * Jobsuchende mit derselben Stelle je eine eigene Anzeige haben (vom PO am 25.12.2026 entschieden, #251).
 */
#[ORM\Entity(repositoryClass: AnzeigeRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_anzeige_quelle_externe_id', columns: ['quelle', 'externe_id'])]
class Anzeige
{
    /** Kennung der Quelle für Anzeigen, die ein Jobsuchender selbst hinzufügt (Glossar „Manuelle Anzeige“) */
    public const string QUELLE_MANUELL = 'manuell';

    /** Quelle der Anzeigen aus dem Arbeitnow-Feed (Konzept § 4.3) */
    public const string QUELLE_ARBEITNOW = 'arbeitnow';

    /** Quelle der Anzeigen aus LinkedIn-Mails (Job-Alerts und Empfehlungen, Konzept § 4.3, #251) */
    public const string QUELLE_LINKEDIN = 'linkedin';

    /** Quelle der Anzeigen aus StepStone-Mails (Job-Alerts, Konzept § 4.3, #252) */
    public const string QUELLE_STEPSTONE = 'stepstone';

    /** Quelle der Anzeigen aus Indeed-Mails (Job-Alerts und Vorschläge, Konzept § 4.3, #253) */
    public const string QUELLE_INDEED = 'indeed';

    /** Quellen der Anzeigen aus Mails, je Portal eine (Konzept § 4.3); alle privat */
    public const array QUELLEN_AUS_MAILS = [self::QUELLE_LINKEDIN, self::QUELLE_STEPSTONE, self::QUELLE_INDEED];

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
     * „Hinzugefügt von“: der Jobsuchende, dem die private Anzeige gehört, bei einer manuellen Anzeige ihr Ersteller,
     * bei einer Anzeige aus einer Mail ihr Empfänger (vom PO am 25.12.2026 entschieden, #251); bei allen anderen
     * Quellen null. Wird mit seinem Konto gelöscht. Eine manuelle Anzeige ohne ihn (Altdaten ohne Admin-Konto) sieht
     * niemand.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Jobsuchender $hinzugefuegtVon = null;

    /** Firma laut privater Anzeige; gilt nur für ihren Jobsuchenden. Sonst null (steht an der Stelle). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $firma = null;

    /** Titel laut privater Anzeige, wie die Firma */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $titel = null;

    /**
     * Beschreibung laut privater Anzeige, wie die Firma; null = keine. Bei einer Anzeige aus einer Mail nur Ausschnitt
     * und Gehalt aus einer StepStone- oder Indeed-Mail (#252, #253); sie zählen nur, wenn die Stelle sonst keine Beschreibung hat.
     * Ausnahme Einzelvorschlag von StepStone (#320): Dahinter steht die Beschreibung der Stelle aus der Mail, und sie
     * zählt wie die einer manuellen Anzeige (hatVolleBeschreibungAusMail()); ebenso der volle Text, mit dem der
     * Jobsuchende die Anzeige vervollständigt hat (#376, ganzeAnzeigeSetzen()).
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $beschreibung = null;

    /**
     * Der Link aus der Mail samt persönlicher Kennungen, verschlüsselt mit LLM_KEY_SCHLUESSEL wie Ansprechpartner;
     * nur bei einer Anzeige aus einer Mail, deren Link sich nicht kürzen lässt (StepStone und Indeed, vom PO am
     * 24.12.2026 entschieden, #252, #253). Sonst null. Entschlüsselt sieht ihn nur ihr Jobsuchender (AnzeigenLink); er steht nicht im
     * Log und geht nicht an das LLM.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $originalLink = null;

    /**
     * Arbeitsmodell laut privater Anzeige; gilt nur für ihren Jobsuchenden (#293). Bisher nur bei Anzeigen aus Mails:
     * LinkedIn („(Remote)“, „(Hybrid)“, „(Vor Ort)“ im HTML-Teil), StepStone („Homeoffice möglich“) und Indeed (Ort
     * „Home Office“, Arbeitsort Homeoffice). null = die Anzeige nennt keins; nie „unbekannt“. Was der Jobsuchende sieht,
     * berechnet Stelle::fuer(): Die Angabe ersetzt für ihn nur „unbekannt“ und „Homeoffice möglich“ der Stelle.
     */
    #[ORM\Column(length: 20, nullable: true, enumType: Arbeitsmodell::class)]
    private ?Arbeitsmodell $arbeitsmodell = null;

    /**
     * Die im Text dieser Anzeige erkannten Bewerbungsadressen mit Einordnung und Fundstelle (#299, Konzept § 4.12, § 5),
     * als JSON verschlüsselt mit LLM_KEY_SCHLUESSEL wie Ansprechpartner (Bewerbungsadressenablage). null = noch nicht
     * erkannt, kein Text oder kein Server-Schlüssel. Neu bestimmt, wenn sich der Text ändert; gelöscht mit der Anzeige.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bewerbungsadressen = null;

    /**
     * Ergebnis des Abrufs der verlinkten Originalanzeige der Firma (#300, Konzept § 4.12, § 5): Link, Ergebnis, die
     * darin erkannten Adressen mit Einordnung und der Bewerbungslink, als JSON verschlüsselt wie die Bewerbungsadressen
     * (Originalanzeigenablage). null = nicht abgerufen. Gelöscht mit der Anzeige.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $originalanzeige = null;

    /** Wann die Originalanzeige abgerufen wurde (#300); gesetzt = abgerufen, nie ein zweites Mal. null = nicht abgerufen */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $originalanzeigeAbgerufenAm = null;

    /**
     * Was die KI beim Lesen des Anzeigentexts zur Bewerbungsadresse gesagt hat (#326, Konzept § 4.12, § 5): Prüfsumme des
     * gelesenen Texts, Stand (gewählt, offen, gescheitert), gewählte Adresse samt Fundstelle und Begründung, ob die
     * Anzeige eine Bewerbung per Mail ausschließt, und solange sie aussteht, für welchen Treffer und seit wann; als JSON
     * verschlüsselt wie die Bewerbungsadressen (Textlesungsablage). null = nicht gelesen. Gelöscht mit der Anzeige.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $textlesung = null;

    /**
     * Die Suche nach der Bewerbungsadresse auf der Webseite der Firma (#327, Konzept § 4.12, § 5): Stand (Suche oder Abruf
     * steht aus, abgerufen, keine Seite), die Links, die abgerufenen Seiten, ob sie den Firmennamen nennen, die Adressen
     * darauf samt Seite und Fundstelle, die Auswahl der KI und solange etwas aussteht, für welchen Treffer und seit wann;
     * als JSON verschlüsselt wie die Bewerbungsadressen (Webseitenablage). null = nicht gesucht. Gelöscht mit der Anzeige.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $webseitensuche = null;

    /**
     * Woher die ganze Anzeige stammt, mit der der Jobsuchende diese Anzeige aus einer Mail vervollständigt hat (#376,
     * Konzept § 4.3, Festlegung 3); null = nicht vervollständigt. Gesetzt, stehen der volle Titel und der volle Text in
     * `titel` und `beschreibung`; eine spätere Mail überschreibt sie nicht (AnzeigenAusMail).
     */
    #[ORM\Column(length: 20, nullable: true, enumType: GanzeAnzeigeHerkunft::class)]
    private ?GanzeAnzeigeHerkunft $ganzeAnzeigeHerkunft = null;

    /** Link zur ganzen Anzeige, wenn es einen gibt (per Link abgerufen oder beim Text angegeben); null = keiner */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $ganzeAnzeigeLink = null;

    /** Wann die ganze Anzeige übernommen wurde; null = nicht vervollständigt */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $ganzeAnzeigeAm = null;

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
        if (self::istPrivateQuelle($quelle) !== (null !== $hinzugefuegtVon)) {
            throw new \InvalidArgumentException('Genau eine private Anzeige (manuell oder aus einer Mail) hat einen Jobsuchenden.');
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

    /**
     * Ob die Anzeige aus einer Mail an die Alert-Adresse ihres Jobsuchenden stammt (Konzept § 4.3).
     */
    public function istAusMail(): bool
    {
        return \in_array($this->quelle, self::QUELLEN_AUS_MAILS, true);
    }

    /**
     * Ob die Anzeige aus einer Mail die Beschreibung der Stelle trägt statt nur kurzer Angaben: wie sie ein
     * Einzelvorschlag von StepStone nennt (#320; erkannt an `rohdaten.beschreibung`, die nur dann gesetzt ist) oder weil
     * sie mit der ganzen Anzeige vervollständigt ist (#376).
     */
    public function hatVolleBeschreibungAusMail(): bool
    {
        return $this->istAusMail() && (\is_string($this->rohdaten['beschreibung'] ?? null) || $this->hatGanzeAnzeige());
    }

    /**
     * Ob die Anzeige aus einer Mail mit der ganzen Anzeige vervollständigt ist (#376).
     */
    public function hatGanzeAnzeige(): bool
    {
        return null !== $this->ganzeAnzeigeAm;
    }

    /**
     * Vervollständigt die Anzeige aus einer Mail mit der ganzen Anzeige (#376, Konzept § 4.3, Festlegung 3): Der volle
     * Titel ersetzt den gekürzten, der volle Text die kurzen Angaben. Firma, Kennung, Link aus der Mail, „zuletzt
     * gesehen“ und damit die Laufzeit bleiben; die Anzeige bleibt an ihrer Stelle.
     */
    public function ganzeAnzeigeSetzen(string $titel, string $beschreibung, GanzeAnzeigeHerkunft $herkunft, ?string $link, \DateTimeImmutable $am): void
    {
        if (!$this->istAusMail()) {
            throw new \LogicException('Nur eine Anzeige aus einer Mail wird mit der ganzen Anzeige vervollständigt.');
        }

        $this->titel = $titel;
        $this->beschreibung = $beschreibung;
        $this->ganzeAnzeigeHerkunft = $herkunft;
        $this->ganzeAnzeigeLink = $link;
        $this->ganzeAnzeigeAm = $am;
    }

    public function getGanzeAnzeigeHerkunft(): ?GanzeAnzeigeHerkunft
    {
        return $this->ganzeAnzeigeHerkunft;
    }

    public function getGanzeAnzeigeLink(): ?string
    {
        return $this->ganzeAnzeigeLink;
    }

    public function getGanzeAnzeigeAm(): ?\DateTimeImmutable
    {
        return $this->ganzeAnzeigeAm;
    }

    /**
     * Ob über die Anzeige nur bekannt ist, was eine Mail kurz nennt (Titel, Firma, Ort, bei StepStone und Indeed
     * Ausschnitt und Gehalt): eine Anzeige aus einer Mail ohne die Beschreibung der Stelle.
     */
    public function hatNurKurzeAngabenAusMail(): bool
    {
        return $this->istAusMail() && !$this->hatVolleBeschreibungAusMail();
    }

    /**
     * Privat sind manuelle Anzeigen und Anzeigen aus Mails (Konzept § 4.4 „Private Anzeigen“).
     */
    public function istPrivat(): bool
    {
        return self::istPrivateQuelle($this->quelle);
    }

    public static function istPrivateQuelle(string $quelle): bool
    {
        return self::QUELLE_MANUELL === $quelle || \in_array($quelle, self::QUELLEN_AUS_MAILS, true);
    }

    public function getHinzugefuegtVon(): ?Jobsuchender
    {
        return $this->hinzugefuegtVon;
    }

    /**
     * Ob die (private) Anzeige diesem Jobsuchenden gehört.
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
     * Anzeigen, die nicht privat sind, sehen alle, eine private nur ihr Jobsuchender (Glossar „Anzeige“).
     */
    public function darfSehen(Jobsuchender $jobsuchender): bool
    {
        return !$this->istPrivat() || $this->gehoert($jobsuchender);
    }

    /**
     * Die Angaben einer privaten Anzeige; sie gelten nur für ihren Jobsuchenden (Konzept § 4.4).
     */
    public function eigeneAngabenSetzen(string $firma, string $titel, ?string $beschreibung): void
    {
        if (!$this->istPrivat()) {
            throw new \LogicException('Nur eine private Anzeige trägt eigene Angaben.');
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

    public function getArbeitsmodell(): ?Arbeitsmodell
    {
        return $this->arbeitsmodell;
    }

    /** Verschlüsselt, siehe Bewerbungsadressenablage */
    public function getBewerbungsadressen(): ?string
    {
        return $this->bewerbungsadressen;
    }

    /**
     * @param ?string $verschluesselt aus Bewerbungsadressenablage; null = keine gespeichert
     */
    public function bewerbungsadressenSetzen(?string $verschluesselt): void
    {
        $this->bewerbungsadressen = $verschluesselt;
    }

    /** Verschlüsselt, siehe Textlesungsablage */
    public function getTextlesung(): ?string
    {
        return $this->textlesung;
    }

    /**
     * @param ?string $verschluesselt aus Textlesungsablage; null = nicht gelesen
     */
    public function textlesungSetzen(?string $verschluesselt): void
    {
        $this->textlesung = $verschluesselt;
    }

    /** Verschlüsselt, siehe Webseitenablage */
    public function getWebseitensuche(): ?string
    {
        return $this->webseitensuche;
    }

    /**
     * @param ?string $verschluesselt aus Webseitenablage; null = nicht gesucht
     */
    public function webseitensucheSetzen(?string $verschluesselt): void
    {
        $this->webseitensuche = $verschluesselt;
    }

    public function getOriginalanzeige(): ?string
    {
        return $this->originalanzeige;
    }

    public function getOriginalanzeigeAbgerufenAm(): ?\DateTimeImmutable
    {
        return $this->originalanzeigeAbgerufenAm;
    }

    /**
     * @param string $verschluesselt aus Originalanzeigenablage
     */
    public function originalanzeigeSetzen(string $verschluesselt, \DateTimeImmutable $abgerufenAm): void
    {
        if (null !== $this->originalanzeigeAbgerufenAm) {
            throw new \LogicException('Die Originalanzeige einer Anzeige wird höchstens einmal abgerufen.');
        }
        $this->originalanzeige = $verschluesselt;
        $this->originalanzeigeAbgerufenAm = $abgerufenAm;
    }

    /**
     * Ein weiterer Abruf der Originalanzeige (#366: einmal nach dem Deployment, nach einem vorübergehenden Ausfall oder
     * nach „Erneut suchen“) ersetzt das Ergebnis samt Zeitpunkt.
     *
     * @param string $verschluesselt aus Originalanzeigenablage
     */
    public function originalanzeigeErneuern(string $verschluesselt, \DateTimeImmutable $abgerufenAm): void
    {
        if (null === $this->originalanzeigeAbgerufenAm) {
            throw new \LogicException('Die Originalanzeige dieser Anzeige wurde noch nicht abgerufen.');
        }
        $this->originalanzeige = $verschluesselt;
        $this->originalanzeigeAbgerufenAm = $abgerufenAm;
    }

    /**
     * Ersetzt das gespeicherte Ergebnis nach dem Abruf, etwa um die Auswahl der Bewerbungsadresse durch die KI
     * nachzutragen (Korrektur zu #300); der Zeitpunkt des Abrufs bleibt.
     *
     * @param string $verschluesselt aus Originalanzeigenablage
     */
    public function originalanzeigeAktualisieren(string $verschluesselt): void
    {
        if (null === $this->originalanzeigeAbgerufenAm) {
            throw new \LogicException('Die Originalanzeige dieser Anzeige wurde noch nicht abgerufen.');
        }
        $this->originalanzeige = $verschluesselt;
    }

    /**
     * Das Arbeitsmodell laut privater Anzeige (#293); „unbekannt“ setzt es auf null zurück.
     */
    public function arbeitsmodellSetzen(Arbeitsmodell $arbeitsmodell): void
    {
        if (!$this->istPrivat()) {
            throw new \LogicException('Nur eine private Anzeige trägt ein eigenes Arbeitsmodell.');
        }

        $this->arbeitsmodell = Arbeitsmodell::Unbekannt === $arbeitsmodell ? null : $arbeitsmodell;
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
     * Der verschlüsselte Originallink; null, wenn es keinen gibt.
     */
    public function getOriginalLink(): ?string
    {
        return $this->originalLink;
    }

    /**
     * @param string $verschluesselt der Link aus der Mail, schon verschlüsselt
     */
    public function originalLinkSetzen(string $verschluesselt): void
    {
        if (!$this->istAusMail()) {
            throw new \LogicException('Nur eine Anzeige aus einer Mail trägt einen Originallink.');
        }

        $this->originalLink = $verschluesselt;
    }

    /**
     * Ob die Anzeige einen Link hat, gekürzt oder als Originallink.
     */
    public function hatLink(): bool
    {
        return null !== $this->url || null !== $this->originalLink;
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

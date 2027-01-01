<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\JobsuchenderRepository;
use App\Service\Bewerbung\Funkstille;
use App\Service\Llm\Kalendertag;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Tagesmail\Tagesmailtermin;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Ein angemeldeter Nutzer des Jobfinders, mit eigenem API-Key und Tageslimit für die Bewertung (ADR 0006).
 */
#[ORM\Entity(repositoryClass: JobsuchenderRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_jobsuchender_email', columns: ['email'])]
#[ORM\UniqueConstraint(name: 'uniq_jobsuchender_alert_adresse', columns: ['alert_adresse'])]
class Jobsuchender implements UserInterface, PasswordAuthenticatedUserInterface
{
    /** Alle sieben Wochentage als Bitmaske für tagesmailWochentage */
    private const int ALLE_WOCHENTAGE_BITS = 0b1111111;

    /** Löschfrist: so viele Tage liegen zwischen dem Löschantrag und der endgültigen Löschung (ADR 0007, E5). */
    public const int LOESCHFRIST_TAGE = 7;

    /** So viele Tage nach der Bestätigung der E-Mail wird ein wartendes Konto endgültig gelöscht (#198). */
    public const int ZULASSUNGSFRIST_TAGE = 30;

    /** So viele Tage vor dem Ende der Zulassungsfrist bekommen die Admins eine Erinnerung (#198). */
    public const int ZULASSUNG_ERINNERUNG_TAGE_VORHER = 7;

    /** Automatisch bewerben (Konzept § 4.12, #304): Schwelle für Treffer bei „Neu“, Standard und Grenzen der Einstellung */
    public const int BEWERBUNG_SCHWELLE_STANDARD = 75;
    public const int BEWERBUNG_SCHWELLE_MIN = 0;
    public const int BEWERBUNG_SCHWELLE_MAX = 100;

    /** Automatisch bewerben (Konzept § 4.12, #304): Tagesgrenze, Standard und Grenzen der Einstellung */
    public const int BEWERBUNG_TAGESGRENZE_STANDARD = 5;
    public const int BEWERBUNG_TAGESGRENZE_MIN = 1;
    public const int BEWERBUNG_TAGESGRENZE_MAX = 50;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    /**
     * Passwort-Hash, nie der Klartext. Leer, solange das Konto unbestätigt ist: Das Passwort der Registrierung
     * steht bis zum Klick am Bestätigungslink (KontoLink) und gilt erst danach (Konzept § 4.1, B3).
     */
    #[ORM\Column]
    private string $passwort = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $istAdmin = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $registriertAm;

    /**
     * Seit wann das Konto bestätigt ist (Glossar „Bestätigtes Konto“); null = unbestätigt, keine Anmeldung.
     * Konten von vor der offenen Beta sind per Migration bestätigt, das erste Konto einer Instanz ab der
     * Registrierung (ADR 0007).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $bestaetigtAm = null;

    /**
     * Seit wann die Löschung des Kontos beantragt ist (Glossar „Löschfrist“); null = kein Antrag. Solange der Wert
     * gesetzt ist, ruht das Konto: keine Anmeldung, keine Abfragen, kein Sichten, keine LLM-Calls. 7 Tage danach
     * löscht ein täglicher Task das Konto endgültig (ADR 0007, E5).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $loeschungBeantragtAm = null;

    /**
     * Seit wann ein Admin das Konto zugelassen hat (Glossar „Zugelassenes Konto“, #198); null = noch nicht. Ein
     * bestätigtes Konto ohne Zulassung ist wartend und ruht wie in der Löschfrist: keine Abfragen, kein Sichten,
     * keine LLM-Calls außer der Prüfung des eigenen API-Keys. Bestätigte Konten von vor #198, jeder Admin und das erste
     * Konto einer Instanz sind zugelassen; ist der Admin-Schalter „Neue Konten müssen zugelassen werden“ aus, wird ein
     * Konto mit der Bestätigung zugelassen.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zugelassenAm = null;

    /**
     * Wann die Admins an das baldige Ende der Zulassungsfrist dieses wartenden Kontos erinnert wurden (#198); null =
     * noch nicht. Jedes Konto kommt nur einmal in eine Erinnerung.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zulassungErinnertAm = null;

    /** Wohnort, wie der Jobsuchende ihn eingegeben hat (Ort oder PLZ). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $wohnortLabel = null;

    /** Koordinaten des Wohnorts; ohne sie ist die Entfernung unbekannt. */
    #[ORM\Column(nullable: true)]
    private ?float $wohnortLat = null;

    #[ORM\Column(nullable: true)]
    private ?float $wohnortLon = null;

    /**
     * Eigener Anthropic-API-Key, nur verschlüsselt (ADR 0006, K1): base64(Nonce ‖ Geheimtext) aus
     * ApiKeyVerschluesselung. Steht nicht im Session-Speicher (siehe __serialize()).
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $apiKeyVerschluesselt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $apiKeyHinterlegtAm = null;

    /** Seit wann Anthropic den Key mit 401/403 abweist (K5); null = nicht als ungültig gemeldet */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $apiKeyUngueltigSeit = null;

    /** Eigenes Tageslimit für LLM-Calls (K3); null = Standard LLM_TAGESLIMIT, 0 = keine Calls */
    #[ORM\Column(nullable: true)]
    private ?int $tageslimit = null;

    /**
     * Eigenes Tageslimit für Anschreiben (Konzept § 4.11, #215); null = Standard LLM_TAGESLIMIT_ANSCHREIBEN, 0 = keine
     * Calls. Zählt getrennt vom Tageslimit für Bewerten und Vorausfüllen.
     */
    #[ORM\Column(nullable: true)]
    private ?int $tageslimitAnschreiben = null;

    /** Tage bis zum Hinweis auf Funkstille (Konzept § 4.11, #214), ganze Zahl ab 1 */
    #[ORM\Column(options: ['default' => Funkstille::STANDARD_TAGE])]
    private int $funkstilleTage = Funkstille::STANDARD_TAGE;

    /**
     * Ansicht der Seite „Bewerbungen“ (#329, Konzept § 4.11): Karten (Standard) oder Tabelle. Steht am Konto, nicht in
     * einem Cookie, damit sie auf jedem Gerät und nach neuer Anmeldung gilt (F4).
     */
    #[ORM\Column(length: 10, enumType: Bewerbungsansicht::class, options: ['default' => 'karten'])]
    private Bewerbungsansicht $bewerbungsansicht = Bewerbungsansicht::Karten;

    /**
     * Kalendertag (Europe/Berlin) der letzten angemeldeten Anfrage, für die Kontenliste des Admins (#195);
     * null = unbekannt (Konten von vor #195, bis sie aktiv werden).
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zuletztAktiv = null;

    /**
     * Alert-Adresse (Glossar, Konzept § 4.3, #250): ganze Adresse klein geschrieben, mit zufälligem Teil vor dem @;
     * null = noch keine erzeugt. Eine neue ersetzt die alte, Mails an die alte gelten dann als Mails an eine unbekannte
     * Adresse.
     */
    #[ORM\Column(length: 254, nullable: true)]
    private ?string $alertAdresse = null;

    /** Wann zuletzt eine Mail an die aktuelle Alert-Adresse ankam (#250); null = noch keine */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $alertMailZuletztAm = null;

    /**
     * Seit wann die Tagesmail eingeschaltet ist (Konzept § 4.8, #260); null = aus, auch für Konten von vor #260. Die
     * Tagesmail prüft nur Treffer ab diesem Zeitpunkt, nach einer Pause also ab dem letzten Einschalten.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tagesmailEingeschaltetAm = null;

    /**
     * Wann der Scheduler zuletzt einen Durchlauf der Tagesmail für dieses Konto eingeplant hat (#260); null = nie.
     * Höchstens ein Durchlauf pro Tag, auch wenn der Versand scheitert.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tagesmailEingeplantAm = null;

    /** Wann die Tagesmail zuletzt geprüft hat, ob es etwas zu melden gibt, mit oder ohne Mail (#260); null = nie */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tagesmailZuletztGeprueftAm = null;

    /** Wann der Mailserver die letzte Tagesmail angenommen hat (#260); null = noch keine */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $letzteTagesmailAm = null;

    /**
     * Wann ein Durchlauf der Tagesmail zuletzt auch nach allen Wiederholungen gescheitert ist (#269); null = nie. Die
     * Statusseite zählt damit die heute gescheiterten Tagesmails, solange danach keine rausging (letzteTagesmailAm).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tagesmailZuletztGescheitertAm = null;

    /** Stunde der Tagesmail in Europe/Berlin (#261), 0 bis 23 */
    #[ORM\Column(options: ['default' => Tagesmailtermin::STANDARD_STUNDE])]
    private int $tagesmailStunde = Tagesmailtermin::STANDARD_STUNDE;

    /**
     * Wochentage der Tagesmail (#261) als Bitmaske: Bit 0 = Montag bis Bit 6 = Sonntag, 127 = alle (Standard);
     * mindestens ein Tag.
     */
    #[ORM\Column(options: ['default' => self::ALLE_WOCHENTAGE_BITS])]
    private int $tagesmailWochentage = self::ALLE_WOCHENTAGE_BITS;

    /**
     * Mindest-Score der Tagesmail (#261), 0 bis 100. Gilt für Treffer, die noch nicht geprüft sind; ohne KI nicht für
     * Treffer ohne Score.
     */
    #[ORM\Column(options: ['default' => Tagesmailauswahl::STANDARD_MINDEST_SCORE])]
    private int $tagesmailMindestScore = Tagesmailauswahl::STANDARD_MINDEST_SCORE;

    /** Wann der Jobsuchende den Hinweis zur Tagesmail in der Trefferliste ausgeblendet hat (#261); null = nie */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $tagesmailHinweisAusgeblendetAm = null;

    /**
     * Wann die Tagesmail den laufenden Ausfall der KI-Bewertung gemeldet hat (Konzept § 4.8, #265); null = keiner
     * gemeldet oder der gemeldete ist vorbei. Je Ausfall kommt der Hinweis einmal; vorbei ist er, sobald ein Durchlauf
     * keinen Treffer mehr findet, der länger als 24 Stunden auf seine Bewertung wartet.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $bewertungsausfallGemeldetAm = null;

    /**
     * Seit wann ein Admin das automatische Bewerben für dieses Konto freigegeben hat (Konzept § 4.12, #301); null =
     * nicht freigegeben, dann ergeben die Seiten dazu 404.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $automatischBewerbenFreigegebenAm = null;

    /**
     * Gehaltswunsch für automatische Bewerbungen als freier Text, verschlüsselt (Konzept § 4.12, #302); geht nur in den
     * Mailtext, wenn die Anzeige danach fragt. null = keiner hinterlegt.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $gehaltswunsch = null;

    /**
     * Startdatum (frühester Eintritt, Kündigungsfrist) für automatische Bewerbungen als freier Text, verschlüsselt
     * (Konzept § 4.12, #302); geht nur in den Mailtext, wenn die Anzeige danach fragt. null = keins hinterlegt.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $startdatum = null;

    /**
     * Einstellung „Anschreiben schreiben über“ (Konzept § 4.12, #306); gilt nur, solange das automatische Bewerben
     * freigegeben ist (wirksamAnschreibenUeber()).
     */
    #[ORM\Column(length: 20, enumType: AnschreibenUeber::class, options: ['default' => 'api_key'])]
    private AnschreibenUeber $anschreibenUeber = AnschreibenUeber::ApiKey;

    /**
     * Versand automatischer Bewerbungen (Konzept § 4.12, #303): aus (Standard), Probelauf oder echt. Der Standard steht
     * auch in der Datenbank, damit die Version davor beim Anlegen ebenfalls „aus“ bekommt.
     */
    #[ORM\Column(length: 10, enumType: Versandmodus::class, options: ['default' => 'aus'])]
    private Versandmodus $versand = Versandmodus::Aus;

    /**
     * Seit wann der Versand eingeschaltet ist (Probelauf oder echt; ein Wechsel zwischen beiden ändert es nicht); null =
     * aus. Ältere Treffer von davor kommen erst mit Bewerbungsadresse in Frage (#325).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $versandEingeschaltetAm = null;

    /**
     * Schwelle für das automatische Bewerben (Konzept § 4.12, #304): Treffer bei „Neu“ mit einem Score ab diesem Wert kommen
     * in Frage, ebenso bei „Gemerkt“; mit Wunsch „Bewerben“ ohne Mindest-Score (#344). Standard 75, einstellbar von 0 bis 100.
     */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => self::BEWERBUNG_SCHWELLE_STANDARD])]
    private int $bewerbungSchwelle = self::BEWERBUNG_SCHWELLE_STANDARD;

    /**
     * Tagesgrenze für das automatische Bewerben (Konzept § 4.12, #304): höchstens so viele automatisch verschickte
     * Bewerbungen je Kalendertag (Europe/Berlin), Probelauf und echt getrennt gezählt. Standard 5, einstellbar von 1 bis 50.
     */
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => self::BEWERBUNG_TAGESGRENZE_STANDARD])]
    private int $bewerbungTagesgrenze = self::BEWERBUNG_TAGESGRENZE_STANDARD;

    /**
     * Ab wann heute die erste automatische Bewerbung rausgehen darf (Konzept § 4.12, #333): je Kalendertag einmal zufällig
     * zwischen 7:01 und 7:15 Uhr (Europe/Berlin) festgelegt, beim ersten Versuch des Tages (Versandabstand); null = noch
     * nie festgelegt. Liegt er vor dem heutigen Beginn der Versandzeiten, ist er von einem früheren Tag.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $versandbeginn = null;

    /**
     * Ab wann die nächste automatische Bewerbung rausgehen darf (Konzept § 4.12, #333): nach jeder verschickten Mail
     * zufällig 3 bis 12 Minuten später, gesetzt unter der Sperre des Vermerks; null = noch keine verschickt. Treffer mit
     * Wunsch „Bewerben“ und mit „Abschicken“ freigegebene Bewerbungen warten ihn nicht ab (Versandabstand::sofort()).
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $naechsterVersandAb = null;

    public function __construct(string $email, \DateTimeImmutable $registriertAm)
    {
        $this->email = self::normalisiereEmail($email);
        $this->registriertAm = $registriertAm;
    }

    /**
     * E-Mail-Adressen werden ohne Leerraum und klein gespeichert und verglichen.
     */
    public static function normalisiereEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPassword(): string
    {
        return $this->passwort;
    }

    public function setPasswort(string $hash): void
    {
        $this->passwort = $hash;
    }

    public function istAdmin(): bool
    {
        return $this->istAdmin;
    }

    public function setIstAdmin(bool $istAdmin): void
    {
        $this->istAdmin = $istAdmin;
    }

    public function getRegistriertAm(): \DateTimeImmutable
    {
        return $this->registriertAm;
    }

    public function getBestaetigtAm(): ?\DateTimeImmutable
    {
        return $this->bestaetigtAm;
    }

    public function istBestaetigt(): bool
    {
        return null !== $this->bestaetigtAm;
    }

    /**
     * Macht das Konto zum bestätigten Konto. Ein früherer Zeitpunkt bleibt stehen.
     */
    public function bestaetigen(\DateTimeImmutable $am): void
    {
        $this->bestaetigtAm ??= $am;
    }

    public function getLoeschungBeantragtAm(): ?\DateTimeImmutable
    {
        return $this->loeschungBeantragtAm;
    }

    /**
     * In der Löschfrist ruht das Konto (Glossar „Löschfrist“), bis der Link aus der Mail die Löschung abbricht oder
     * das Konto endgültig gelöscht ist.
     */
    public function istInLoeschfrist(): bool
    {
        return null !== $this->loeschungBeantragtAm;
    }

    /**
     * Ab wann das Konto endgültig gelöscht wird: 7 Tage nach dem Antrag; null ohne Antrag.
     */
    public function getLoeschtermin(): ?\DateTimeImmutable
    {
        return $this->loeschungBeantragtAm?->modify(\sprintf('+%d days', self::LOESCHFRIST_TAGE));
    }

    /**
     * Beginnt die Löschfrist. Ein früherer Antrag bleibt stehen.
     */
    public function loeschungBeantragen(\DateTimeImmutable $am): void
    {
        $this->loeschungBeantragtAm ??= $am;
    }

    public function loeschungAbbrechen(): void
    {
        $this->loeschungBeantragtAm = null;
    }

    public function getZugelassenAm(): ?\DateTimeImmutable
    {
        return $this->zugelassenAm;
    }

    /**
     * Zugelassen ist ein Konto mit „zugelassen am“ und jeder Admin (#198), auch einer, der nach der Migration über die
     * Datenbank ernannt wurde und noch kein „zugelassen am“ hat.
     */
    public function istZugelassen(): bool
    {
        return null !== $this->zugelassenAm || $this->istAdmin;
    }

    /**
     * Ein wartendes Konto ist bestätigt, aber noch nicht zugelassen (#198).
     */
    public function istWartend(): bool
    {
        return $this->istBestaetigt() && !$this->istZugelassen();
    }

    /**
     * Macht das Konto zum zugelassenen Konto. Ein früherer Zeitpunkt bleibt stehen.
     */
    public function zulassen(\DateTimeImmutable $am): void
    {
        $this->zugelassenAm ??= $am;
    }

    public function getAutomatischBewerbenFreigegebenAm(): ?\DateTimeImmutable
    {
        return $this->automatischBewerbenFreigegebenAm;
    }

    public function istAutomatischBewerbenFreigegeben(): bool
    {
        return null !== $this->automatischBewerbenFreigegebenAm;
    }

    /**
     * Gibt das automatische Bewerben frei (Konzept § 4.12, #301). Ein früherer Zeitpunkt bleibt stehen.
     */
    public function automatischBewerbenFreigeben(\DateTimeImmutable $am): void
    {
        $this->automatischBewerbenFreigegebenAm ??= $am;
    }

    /** Verschlüsselt; null = keiner hinterlegt */
    public function getGehaltswunsch(): ?string
    {
        return $this->gehaltswunsch;
    }

    /** Verschlüsselt; null = keins hinterlegt */
    public function getStartdatum(): ?string
    {
        return $this->startdatum;
    }

    /**
     * Gehaltswunsch und Startdatum für automatische Bewerbungen (#302).
     *
     * @param string|null $gehaltswunsch verschlüsselt; null = keiner
     * @param string|null $startdatum    verschlüsselt; null = keins
     */
    public function bewerbungsangabenAendern(?string $gehaltswunsch, ?string $startdatum): void
    {
        $this->gehaltswunsch = $gehaltswunsch;
        $this->startdatum = $startdatum;
    }

    public function getAnschreibenUeber(): AnschreibenUeber
    {
        return $this->anschreibenUeber;
    }

    public function anschreibenUeberAendern(AnschreibenUeber $wert): void
    {
        $this->anschreibenUeber = $wert;
    }

    public function getBewerbungsansicht(): Bewerbungsansicht
    {
        return $this->bewerbungsansicht;
    }

    public function bewerbungsansichtWaehlen(Bewerbungsansicht $ansicht): void
    {
        $this->bewerbungsansicht = $ansicht;
    }

    /**
     * Was gerade gilt: die Einstellung nur für Konten, für die das automatische Bewerben freigegeben ist, sonst
     * „API-Key“ wie vor #306.
     */
    public function wirksamAnschreibenUeber(): AnschreibenUeber
    {
        return $this->istAutomatischBewerbenFreigegeben() ? $this->anschreibenUeber : AnschreibenUeber::ApiKey;
    }

    public function getVersand(): Versandmodus
    {
        return $this->versand;
    }

    public function getVersandEingeschaltetAm(): ?\DateTimeImmutable
    {
        return $this->versandEingeschaltetAm;
    }

    /**
     * Schaltet den Versand um (#303). Beim Einschalten aus „Aus“ beginnt versandEingeschaltetAm neu, beim Wechsel
     * zwischen Probelauf und echt bleibt es, beim Ausschalten wird es null.
     */
    public function versandSchalten(Versandmodus $versand, \DateTimeImmutable $am): void
    {
        if (!$versand->istEingeschaltet()) {
            $this->versandEingeschaltetAm = null;
        } elseif (!$this->versand->istEingeschaltet()) {
            $this->versandEingeschaltetAm = $am;
        }
        $this->versand = $versand;
    }

    public function getVersandbeginn(): ?\DateTimeImmutable
    {
        return $this->versandbeginn;
    }

    public function versandbeginnFestlegen(\DateTimeImmutable $beginn): void
    {
        // Gespeichert ohne Zeitzone, gelesen in der von PHP (#333)
        $this->versandbeginn = $beginn->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getNaechsterVersandAb(): ?\DateTimeImmutable
    {
        return $this->naechsterVersandAb;
    }

    public function naechstenVersandFestlegen(?\DateTimeImmutable $ab): void
    {
        $this->naechsterVersandAb = $ab?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getBewerbungSchwelle(): int
    {
        return $this->bewerbungSchwelle;
    }

    public function getBewerbungTagesgrenze(): int
    {
        return $this->bewerbungTagesgrenze;
    }

    /**
     * Schwelle und Tagesgrenze des automatischen Bewerbens (#304); Werte außerhalb der Grenzen werden abgelehnt.
     *
     * @throws \InvalidArgumentException
     */
    public function bewerbungsgrenzenAendern(int $schwelle, int $tagesgrenze): void
    {
        if ($schwelle < self::BEWERBUNG_SCHWELLE_MIN || $schwelle > self::BEWERBUNG_SCHWELLE_MAX) {
            throw new \InvalidArgumentException(\sprintf('Die Schwelle muss zwischen %d und %d liegen.', self::BEWERBUNG_SCHWELLE_MIN, self::BEWERBUNG_SCHWELLE_MAX));
        }
        if ($tagesgrenze < self::BEWERBUNG_TAGESGRENZE_MIN || $tagesgrenze > self::BEWERBUNG_TAGESGRENZE_MAX) {
            throw new \InvalidArgumentException(\sprintf('Die Tagesgrenze muss zwischen %d und %d liegen.', self::BEWERBUNG_TAGESGRENZE_MIN, self::BEWERBUNG_TAGESGRENZE_MAX));
        }
        $this->bewerbungSchwelle = $schwelle;
        $this->bewerbungTagesgrenze = $tagesgrenze;
    }

    /**
     * Ein ruhendes Konto (wartend oder in der Löschfrist) bekommt keine Abfragen, kein Sichten und keine LLM-Calls.
     */
    public function ruht(): bool
    {
        return $this->istInLoeschfrist() || $this->istWartend();
    }

    /**
     * Ab wann ein wartendes Konto endgültig gelöscht wird: 30 Tage nach der Bestätigung der E-Mail; null, wenn es
     * nicht wartet.
     */
    public function getZulassungsfrist(): ?\DateTimeImmutable
    {
        if (!$this->istWartend()) {
            return null;
        }

        return $this->bestaetigtAm?->modify(\sprintf('+%d days', self::ZULASSUNGSFRIST_TAGE));
    }

    public function getZulassungErinnertAm(): ?\DateTimeImmutable
    {
        return $this->zulassungErinnertAm;
    }

    /**
     * Vermerkt die Erinnerung an die Admins. Ein früherer Zeitpunkt bleibt stehen.
     */
    public function zulassungErinnert(\DateTimeImmutable $am): void
    {
        $this->zulassungErinnertAm ??= $am;
    }

    public function getWohnortLabel(): ?string
    {
        return $this->wohnortLabel;
    }

    public function getWohnortLat(): ?float
    {
        return $this->wohnortLat;
    }

    public function getWohnortLon(): ?float
    {
        return $this->wohnortLon;
    }

    public function istWohnortBekannt(): bool
    {
        return null !== $this->wohnortLat && null !== $this->wohnortLon;
    }

    /**
     * Ohne Label gibt es keinen Wohnort; Koordinaten ohne Label werden verworfen.
     */
    public function setWohnort(?string $label, ?float $lat, ?float $lon): void
    {
        $this->wohnortLabel = $label;
        $this->wohnortLat = null === $label ? null : $lat;
        $this->wohnortLon = null === $label ? null : $lon;
    }

    public function getApiKeyVerschluesselt(): ?string
    {
        return $this->apiKeyVerschluesselt;
    }

    public function getApiKeyHinterlegtAm(): ?\DateTimeImmutable
    {
        return $this->apiKeyHinterlegtAm;
    }

    public function getApiKeyUngueltigSeit(): ?\DateTimeImmutable
    {
        return $this->apiKeyUngueltigSeit;
    }

    /**
     * Hinterlegt einen (neuen) Key; ein neuer Key ist nicht mehr „ungültig“.
     */
    public function apiKeyHinterlegen(string $verschluesselt, \DateTimeImmutable $am): void
    {
        $this->apiKeyVerschluesselt = $verschluesselt;
        $this->apiKeyHinterlegtAm = $am;
        $this->apiKeyUngueltigSeit = null;
    }

    public function apiKeyLoeschen(): void
    {
        $this->apiKeyVerschluesselt = null;
        $this->apiKeyHinterlegtAm = null;
        $this->apiKeyUngueltigSeit = null;
    }

    /**
     * Anthropic hat den Key mit 401/403 abgewiesen (K5). Ohne Key gibt es nichts zu markieren; ein früherer
     * Zeitpunkt bleibt stehen.
     */
    public function apiKeyUngueltigMarkieren(\DateTimeImmutable $seit): void
    {
        if (null === $this->apiKeyVerschluesselt || null !== $this->apiKeyUngueltigSeit) {
            return;
        }
        $this->apiKeyUngueltigSeit = $seit;
    }

    public function getTageslimitAnschreiben(): ?int
    {
        return $this->tageslimitAnschreiben;
    }

    /**
     * @param int|null $tageslimit ganze Zahl ab 0, null = Standard LLM_TAGESLIMIT_ANSCHREIBEN
     */
    public function setTageslimitAnschreiben(?int $tageslimit): void
    {
        if (null !== $tageslimit && $tageslimit < 0) {
            throw new \InvalidArgumentException('Das Tageslimit für Anschreiben ist eine ganze Zahl ab 0.');
        }
        $this->tageslimitAnschreiben = $tageslimit;
    }

    public function getTageslimit(): ?int
    {
        return $this->tageslimit;
    }

    /**
     * @param int|null $tageslimit ganze Zahl ab 0, null = Standard LLM_TAGESLIMIT
     */
    public function setTageslimit(?int $tageslimit): void
    {
        if (null !== $tageslimit && $tageslimit < 0) {
            throw new \InvalidArgumentException('Das Tageslimit ist eine ganze Zahl ab 0.');
        }
        $this->tageslimit = $tageslimit;
    }

    public function getFunkstilleTage(): int
    {
        return $this->funkstilleTage;
    }

    /**
     * @param int $tage ganze Zahl ab 1
     */
    public function setFunkstilleTage(int $tage): void
    {
        if ($tage < 1) {
            throw new \InvalidArgumentException('Die Tage bis zur Funkstille sind eine ganze Zahl ab 1.');
        }
        $this->funkstilleTage = $tage;
    }

    public function getAlertAdresse(): ?string
    {
        return $this->alertAdresse;
    }

    /**
     * Setzt eine neue Alert-Adresse; die alte gilt danach nicht mehr. Ob schon eine Mail ankam, zählt ab dann für die
     * neue Adresse.
     */
    public function alertAdresseSetzen(string $adresse): void
    {
        $this->alertAdresse = self::normalisiereEmail($adresse);
        $this->alertMailZuletztAm = null;
    }

    public function getAlertMailZuletztAm(): ?\DateTimeImmutable
    {
        return $this->alertMailZuletztAm;
    }

    public function alertMailEmpfangen(\DateTimeImmutable $am): void
    {
        $this->alertMailZuletztAm = $am;
    }

    public function getTagesmailEingeschaltetAm(): ?\DateTimeImmutable
    {
        return $this->tagesmailEingeschaltetAm;
    }

    public function istTagesmailEingeschaltet(): bool
    {
        return null !== $this->tagesmailEingeschaltetAm;
    }

    /**
     * Schaltet die Tagesmail ein. Ist sie schon an, bleibt der frühere Zeitpunkt stehen.
     */
    public function tagesmailEinschalten(\DateTimeImmutable $am): void
    {
        $this->tagesmailEingeschaltetAm ??= $am;
    }

    public function tagesmailAusschalten(): void
    {
        $this->tagesmailEingeschaltetAm = null;
    }

    /**
     * Beendet die Tagesmail eines ungenutzten Kontos nach der letzten Mail (Konzept § 4.8, #266): Sie ist aus, und die
     * Trefferliste zeigt den Hinweis zum Einschalten wieder, auch wenn er ausgeblendet war. Sonst ändert sich am Konto
     * nichts.
     */
    public function tagesmailWegenNichtnutzungBeenden(): void
    {
        $this->tagesmailEingeschaltetAm = null;
        $this->tagesmailHinweisAusgeblendetAm = null;
    }

    public function getTagesmailEingeplantAm(): ?\DateTimeImmutable
    {
        return $this->tagesmailEingeplantAm;
    }

    public function tagesmailEinplanen(\DateTimeImmutable $am): void
    {
        $this->tagesmailEingeplantAm = $am;
    }

    public function getTagesmailZuletztGeprueftAm(): ?\DateTimeImmutable
    {
        return $this->tagesmailZuletztGeprueftAm;
    }

    public function getLetzteTagesmailAm(): ?\DateTimeImmutable
    {
        return $this->letzteTagesmailAm;
    }

    /**
     * Vermerkt einen abgeschlossenen Durchlauf der Tagesmail.
     *
     * @param bool                    $mitMail     ob eine Mail verschickt (vom Mailserver angenommen) wurde
     * @param \DateTimeImmutable|null $geprueftBis bis wann der Durchlauf geprüft hat (seine Stichzeit, #305), sonst $am
     */
    public function tagesmailGeprueft(\DateTimeImmutable $am, bool $mitMail, ?\DateTimeImmutable $geprueftBis = null): void
    {
        $this->tagesmailZuletztGeprueftAm = $geprueftBis ?? $am;
        if ($mitMail) {
            $this->letzteTagesmailAm = $am;
        }
    }

    public function getTagesmailZuletztGescheitertAm(): ?\DateTimeImmutable
    {
        return $this->tagesmailZuletztGescheitertAm;
    }

    /**
     * Vermerkt einen Durchlauf, der auch nach allen Wiederholungen gescheitert ist (#269).
     */
    public function tagesmailGescheitert(\DateTimeImmutable $am): void
    {
        $this->tagesmailZuletztGescheitertAm = $am;
    }

    public function getTagesmailStunde(): int
    {
        return $this->tagesmailStunde;
    }

    /**
     * @return list<int> ISO-Wochentage (1 = Montag bis 7 = Sonntag), aufsteigend
     */
    public function getTagesmailWochentage(): array
    {
        return array_values(array_filter(Tagesmailtermin::ALLE_WOCHENTAGE, fn (int $tag): bool => 0 !== ($this->tagesmailWochentage & (1 << ($tag - 1)))));
    }

    public function getTagesmailMindestScore(): int
    {
        return $this->tagesmailMindestScore;
    }

    /**
     * Stunde, Wochentage und Mindest-Score der Tagesmail (#261). Ändert nichts daran, ob sie eingeschaltet ist.
     *
     * @param int       $stunde       0 bis 23
     * @param list<int> $wochentage   ISO-Wochentage, mindestens einer
     * @param int       $mindestScore 0 bis 100
     */
    public function tagesmailEinstellen(int $stunde, array $wochentage, int $mindestScore): void
    {
        if ($stunde < 0 || $stunde > 23) {
            throw new \InvalidArgumentException('Die Stunde der Tagesmail liegt zwischen 0 und 23.');
        }
        if ($mindestScore < 0 || $mindestScore > 100) {
            throw new \InvalidArgumentException('Der Mindest-Score der Tagesmail liegt zwischen 0 und 100.');
        }
        $bits = 0;
        foreach ($wochentage as $tag) {
            if (!\in_array($tag, Tagesmailtermin::ALLE_WOCHENTAGE, true)) {
                throw new \InvalidArgumentException('Ein Wochentag der Tagesmail liegt zwischen 1 und 7.');
            }
            $bits |= 1 << ($tag - 1);
        }
        if (0 === $bits) {
            throw new \InvalidArgumentException('Die Tagesmail braucht mindestens einen Wochentag.');
        }

        $this->tagesmailStunde = $stunde;
        $this->tagesmailWochentage = $bits;
        $this->tagesmailMindestScore = $mindestScore;
    }

    public function getTagesmailHinweisAusgeblendetAm(): ?\DateTimeImmutable
    {
        return $this->tagesmailHinweisAusgeblendetAm;
    }

    public function tagesmailHinweisAusblenden(\DateTimeImmutable $am): void
    {
        $this->tagesmailHinweisAusgeblendetAm ??= $am;
    }

    public function getBewertungsausfallGemeldetAm(): ?\DateTimeImmutable
    {
        return $this->bewertungsausfallGemeldetAm;
    }

    /**
     * Vermerkt, dass die Tagesmail den Ausfall der KI-Bewertung gemeldet hat (#265).
     */
    public function bewertungsausfallGemeldet(\DateTimeImmutable $am): void
    {
        $this->bewertungsausfallGemeldetAm = $am;
    }

    /**
     * Der gemeldete Ausfall ist vorbei: Ein neuer kann wieder einen Hinweis auslösen (#265).
     */
    public function bewertungsausfallVorbei(): void
    {
        $this->bewertungsausfallGemeldetAm = null;
    }

    /**
     * Ob die Trefferliste auf die Tagesmail hinweist (#261): solange sie aus ist und der Hinweis nicht ausgeblendet.
     */
    public function zeigtTagesmailHinweis(): bool
    {
        return !$this->istTagesmailEingeschaltet() && null === $this->tagesmailHinweisAusgeblendetAm;
    }

    public function getZuletztAktiv(): ?\DateTimeImmutable
    {
        return $this->zuletztAktiv;
    }

    /**
     * Vermerkt den Kalendertag von $jetzt in Europe/Berlin als „zuletzt aktiv“.
     *
     * @return bool false, wenn derselbe Tag schon vermerkt war; dann ändert sich nichts
     */
    public function alsAktivVermerken(\DateTimeImmutable $jetzt): bool
    {
        $heute = self::kalendertag($jetzt);
        if ($this->zuletztAktiv?->format('Y-m-d') === $heute->format('Y-m-d')) {
            return false;
        }
        $this->zuletztAktiv = $heute;

        return true;
    }

    /**
     * Der Kalendertag von $jetzt in Europe/Berlin, als Datum um 00:00 in der Zeitzone von PHP (wie Doctrine ein
     * DATE liest).
     */
    public static function kalendertag(\DateTimeImmutable $jetzt): \DateTimeImmutable
    {
        return new \DateTimeImmutable($jetzt->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('Y-m-d'));
    }

    /**
     * @return non-empty-string
     */
    public function getUserIdentifier(): string
    {
        if ('' === $this->email) {
            throw new \LogicException('Ein Jobsuchender braucht eine E-Mail-Adresse.');
        }

        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->istAdmin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }

    /**
     * Im Session-Speicher steht nur ein Hash des Passwort-Hashes (Empfehlung von Symfony 7.3+) und weder API-Key noch
     * Gehaltswunsch und Startdatum (#302), auch nicht verschlüsselt; bei jeder Anfrage lädt Symfony den Jobsuchenden
     * ohnehin neu aus der Datenbank.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        /** @var array<string, mixed> $daten */
        $daten = (array) $this;
        $daten["\0".self::class."\0passwort"] = hash('crc32c', $this->passwort);
        $daten["\0".self::class."\0apiKeyVerschluesselt"] = null;
        $daten["\0".self::class."\0gehaltswunsch"] = null;
        $daten["\0".self::class."\0startdatum"] = null;

        return $daten;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}

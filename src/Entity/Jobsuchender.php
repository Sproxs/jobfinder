<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\JobsuchenderRepository;
use App\Service\Llm\Kalendertag;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Ein angemeldeter Nutzer des Jobfinders, mit eigenem API-Key und Tageslimit für die Bewertung (ADR 0006).
 * Weitere Felder aus dem Datenmodell (Tagesmail, Funkstille) kommen mit den Tickets, die sie brauchen.
 */
#[ORM\Entity(repositoryClass: JobsuchenderRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_jobsuchender_email', columns: ['email'])]
class Jobsuchender implements UserInterface, PasswordAuthenticatedUserInterface
{
    /** Löschfrist: so viele Tage liegen zwischen dem Löschantrag und der endgültigen Löschung (ADR 0007, E5). */
    public const int LOESCHFRIST_TAGE = 7;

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
     * Kalendertag (Europe/Berlin) der letzten angemeldeten Anfrage, für die Kontenliste des Admins (#195);
     * null = unbekannt (Konten von vor #195, bis sie aktiv werden).
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zuletztAktiv = null;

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
     * Im Session-Speicher steht nur ein Hash des Passwort-Hashes (Empfehlung von Symfony 7.3+) und kein API-Key,
     * auch nicht verschlüsselt; bei jeder Anfrage lädt Symfony den Jobsuchenden ohnehin neu aus der Datenbank.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        /** @var array<string, mixed> $daten */
        $daten = (array) $this;
        $daten["\0".self::class."\0passwort"] = hash('crc32c', $this->passwort);
        $daten["\0".self::class."\0apiKeyVerschluesselt"] = null;

        return $daten;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}

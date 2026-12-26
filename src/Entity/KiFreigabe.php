<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\KiFreigabeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * KI-Freigabe (Glossar, ADR 0008): Ein Admin gibt einem Jobsuchenden seinen eigenen API-Key frei, je Funktion einzeln
 * (KiFunktion, #287). Solange der Jobsuchende keinen gültigen eigenen Key hat, laufen die LLM-Calls einer Funktion nach
 * seiner Zustimmung zu genau dieser Funktion über den Key dieses Admins: Bewerten und Vorausfüllen im einen
 * Tageslimit der Freigabe, Anschreiben (#288) in einem eigenen Tageslimit für Anschreiben.
 *
 * Je Funktion stehen „erteilt am“ (null = nicht freigegeben) und „zugestimmt am“ in eigenen Spalten. Eine nicht
 * beendete Freigabe hat immer mindestens eine Funktion: Fällt die letzte weg, endet die Freigabe. Die Spalte
 * `zugestimmt_am` stammt aus der Version vor #287, die sie als Zustimmung zur ganzen Freigabe liest und dann Bewerten
 * und Vorausfüllen über den Key des Admins schickt. Damit diese Version während des Deployments und nach einem
 * Rollback nicht über die Einwilligung hinausgeht (Konzept § 4.10), steht dort nur etwas, wenn der Jobsuchende beiden
 * Funktionen zugestimmt hat (die spätere der beiden Zustimmungen), sonst null. Eine Zeile, die die Version davor anlegt
 * (ohne Spalten je Funktion) oder neu erteilt (dann stehen dort noch alte Werte), gilt für Bewerten und Vorausfüllen mit
 * „erteilt am“ und „zugestimmt am“ der Freigabe (istZeileDerVersionDavor()).
 *
 * Die Spalten für Anschreiben (#288) kennt die Version davor nicht: Sie leert sie beim Beenden nicht und lässt sie
 * beim neuen Erteilen stehen. Sie gelten deshalb nur, wenn Anschreiben nicht vor der Freigabe erteilt sind
 * (anschreibenVeraltet()); eine Zeile, die nur Anschreiben hat, ist keine Zeile der Version davor. Das Tageslimit für
 * Anschreiben hat in der Datenbank den Standardwert 5, damit die Version davor Zeilen ohne diese Spalte anlegen kann.
 *
 * Je Jobsuchendem gibt es höchstens eine Zeile. Schaltet der Admin die Freigabe aus (oder wird er endgültig gelöscht),
 * bleibt sie mit „beendet am“ stehen, damit der Jobsuchende den Hinweis darauf in der App sieht, bis er ihn ausblendet;
 * eine beendete Freigabe wirkt wie keine. Beendet der Jobsuchende sie selbst, verschwindet die Zeile.
 */
#[ORM\Entity(repositoryClass: KiFreigabeRepository::class)]
class KiFreigabe
{
    /** Vorbelegung des Tageslimits für Anschreiben beim Freigeben (Entscheidung des PO vom 15.12.2026, #288) */
    public const int STANDARD_TAGESLIMIT_ANSCHREIBEN = 5;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Wem die Freigabe gilt; mit seiner endgültigen Löschung verschwindet sie */
    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    /**
     * Der freigebende Admin, dessen Key zahlt. null nur bei einer beendeten Freigabe, deren Admin endgültig gelöscht
     * ist.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Jobsuchender $admin;

    /** Tageslimit, das der Admin festgelegt hat (ganze Zahl ab 0) */
    #[ORM\Column]
    private int $tageslimit;

    /** Kleinerer Wert, den der Jobsuchende gesetzt hat; null = das Tageslimit des Admins */
    #[ORM\Column(nullable: true)]
    private ?int $tageslimitJobsuchender = null;

    /** Tageslimit für Anschreiben, das der Admin festgelegt hat (ganze Zahl ab 0, #288) */
    #[ORM\Column(options: ['default' => self::STANDARD_TAGESLIMIT_ANSCHREIBEN])]
    private int $tageslimitAnschreiben = self::STANDARD_TAGESLIMIT_ANSCHREIBEN;

    /** Kleinerer Wert für Anschreiben, den der Jobsuchende gesetzt hat; null = der des Admins */
    #[ORM\Column(nullable: true)]
    private ?int $tageslimitAnschreibenJobsuchender = null;

    /** Wann der Admin die Freigabe (neu) erteilt hat, unabhängig von den Funktionen */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $erteiltAm;

    /**
     * Aus der Version vor #287 (dort: Zustimmung zur ganzen Freigabe); steht jetzt nur bei Zustimmung zu Bewerten und
     * Vorausfüllen (die spätere), sonst null, nur für diese Version (Konzept § 4.10). Wird in einem späteren Deployment
     * entfernt.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zugestimmtAm = null;

    /** Seit wann Bewerten freigegeben ist; null = nicht freigegeben */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $bewertenErteiltAm = null;

    /** Seit wann der Jobsuchende dem Bewerten zugestimmt hat; erst dann läuft es (K7 analog: Treffer danach) */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $bewertenZugestimmtAm = null;

    /** Seit wann Vorausfüllen freigegeben ist; null = nicht freigegeben */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $vorausfuellenErteiltAm = null;

    /** Seit wann der Jobsuchende dem Vorausfüllen zugestimmt hat */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $vorausfuellenZugestimmtAm = null;

    /** Seit wann Anschreiben freigegeben sind (#288); null = nicht freigegeben. Gilt nur ab „erteilt am“ der Freigabe */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $anschreibenErteiltAm = null;

    /** Seit wann der Jobsuchende den Anschreiben zugestimmt hat */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $anschreibenZugestimmtAm = null;

    /** Seit wann der Admin die Freigabe beendet hat; null = nicht beendet */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $beendetAm = null;

    /**
     * @param list<KiFunktion> $funktionen mindestens eine
     *
     * @throws \InvalidArgumentException ohne Funktion oder mit negativem Tageslimit
     */
    public function __construct(Jobsuchender $jobsuchender, Jobsuchender $admin, int $tageslimit, array $funktionen, \DateTimeImmutable $am, int $tageslimitAnschreiben = self::STANDARD_TAGESLIMIT_ANSCHREIBEN)
    {
        $this->jobsuchender = $jobsuchender;
        $this->admin = $admin;
        $this->tageslimit = self::pruefen($tageslimit);
        $this->tageslimitAnschreiben = self::pruefen($tageslimitAnschreiben);
        $this->erteiltAm = self::ortszeit($am);
        $this->funktionenErteilen($funktionen, $am);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getAdmin(): ?Jobsuchender
    {
        return $this->admin;
    }

    public function istVon(Jobsuchender $admin): bool
    {
        return null !== $this->admin && null !== $admin->getId() && $this->admin->getId() === $admin->getId();
    }

    public function getTageslimit(): int
    {
        return $this->tageslimit;
    }

    public function getTageslimitJobsuchender(): ?int
    {
        return $this->tageslimitJobsuchender;
    }

    /**
     * Was für Calls über den Key des Admins gilt: das Tageslimit des Admins oder der kleinere Wert des Jobsuchenden.
     */
    public function wirksamesTageslimit(): int
    {
        return null === $this->tageslimitJobsuchender ? $this->tageslimit : min($this->tageslimit, $this->tageslimitJobsuchender);
    }

    public function getTageslimitAnschreiben(): int
    {
        return $this->tageslimitAnschreiben;
    }

    public function getTageslimitAnschreibenJobsuchender(): ?int
    {
        return $this->tageslimitAnschreibenJobsuchender;
    }

    /**
     * Was für Anschreiben über den Key des Admins gilt: sein Tageslimit für Anschreiben oder der kleinere Wert des
     * Jobsuchenden.
     */
    public function wirksamesTageslimitAnschreiben(): int
    {
        return null === $this->tageslimitAnschreibenJobsuchender ? $this->tageslimitAnschreiben : min($this->tageslimitAnschreiben, $this->tageslimitAnschreibenJobsuchender);
    }

    /**
     * Das Tageslimit, gegen das die Calls der Funktion über den Key des Admins zählen.
     */
    public function wirksamesTageslimitFuer(KiFunktion $funktion): int
    {
        return $funktion->hatEigenesTageslimit() ? $this->wirksamesTageslimitAnschreiben() : $this->wirksamesTageslimit();
    }

    public function getErteiltAm(): \DateTimeImmutable
    {
        return $this->erteiltAm;
    }

    public function getBeendetAm(): ?\DateTimeImmutable
    {
        return $this->beendetAm;
    }

    public function istBeendet(): bool
    {
        return null !== $this->beendetAm;
    }

    /**
     * Die freigegebenen Funktionen (mit oder ohne Zustimmung); leer bei einer beendeten Freigabe.
     *
     * @return list<KiFunktion>
     */
    public function funktionen(): array
    {
        return array_values(array_filter(KiFunktion::cases(), $this->hatFunktion(...)));
    }

    public function hatFunktion(KiFunktion $funktion): bool
    {
        return null !== $this->erteiltAmFuer($funktion);
    }

    /**
     * Seit wann die Funktion freigegeben ist; null = nicht freigegeben oder Freigabe beendet.
     */
    public function erteiltAmFuer(KiFunktion $funktion): ?\DateTimeImmutable
    {
        return $this->istBeendet() ? null : $this->spalten($funktion)[0];
    }

    /**
     * Seit wann der Jobsuchende der Funktion zugestimmt hat; null = noch nicht, nicht freigegeben oder beendet.
     */
    public function zugestimmtAmFuer(KiFunktion $funktion): ?\DateTimeImmutable
    {
        return $this->istBeendet() ? null : $this->spalten($funktion)[1];
    }

    public function istZugestimmtFuer(KiFunktion $funktion): bool
    {
        return null !== $this->zugestimmtAmFuer($funktion);
    }

    /**
     * Freigegebene Funktionen, denen der Jobsuchende noch nicht zugestimmt hat.
     *
     * @return list<KiFunktion>
     */
    public function wartendeFunktionen(): array
    {
        return array_values(array_filter($this->funktionen(), fn (KiFunktion $funktion): bool => !$this->istZugestimmtFuer($funktion)));
    }

    /**
     * @return list<KiFunktion>
     */
    public function zugestimmteFunktionen(): array
    {
        return array_values(array_filter($this->funktionen(), $this->istZugestimmtFuer(...)));
    }

    /**
     * Erteilt die Freigabe (neu): Eine beendete Zeile beginnt von vorn, mit neuem Admin, neuen Funktionen und neuer
     * Zustimmung.
     *
     * @param list<KiFunktion> $funktionen mindestens eine
     */
    public function neuErteilen(Jobsuchender $admin, int $tageslimit, array $funktionen, \DateTimeImmutable $am, int $tageslimitAnschreiben = self::STANDARD_TAGESLIMIT_ANSCHREIBEN): void
    {
        $this->admin = $admin;
        $this->tageslimit = self::pruefen($tageslimit);
        $this->tageslimitJobsuchender = null;
        $this->tageslimitAnschreiben = self::pruefen($tageslimitAnschreiben);
        $this->tageslimitAnschreibenJobsuchender = null;
        $this->erteiltAm = self::ortszeit($am);
        $this->beendetAm = null;
        foreach (KiFunktion::cases() as $funktion) {
            $this->spaltenSetzen($funktion, null, null);
        }
        $this->funktionenErteilen($funktionen, $am);
    }

    /**
     * Der Admin legt die Funktionen einer offenen Freigabe neu fest. Eine dazugekommene Funktion wartet auf eine neue
     * Zustimmung, auch wenn sie früher schon einmal freigegeben war; die übrigen bleiben mit ihrem Stand.
     *
     * @param list<KiFunktion> $funktionen mindestens eine
     *
     * @return array{0: list<KiFunktion>, 1: list<KiFunktion>} dazugekommen, weggefallen
     *
     * @throws \InvalidArgumentException ohne Funktion (dann beendet der Admin die Freigabe)
     */
    public function funktionenSetzen(array $funktionen, \DateTimeImmutable $am): array
    {
        if ([] === $funktionen) {
            throw new \InvalidArgumentException('Eine KI-Freigabe gilt für mindestens eine Funktion.');
        }
        $this->spaltenUebernehmen();
        // Erst lesen, dann schreiben: Zwischendurch können alle Spalten leer sein
        $vorher = $this->funktionen();
        $dazu = [];
        $weg = [];
        foreach (KiFunktion::cases() as $funktion) {
            $soll = \in_array($funktion, $funktionen, true);
            $ist = \in_array($funktion, $vorher, true);
            if ($soll && !$ist) {
                $this->spaltenSetzen($funktion, self::ortszeit($am), null);
                $dazu[] = $funktion;
            } elseif (!$soll && $ist) {
                $this->spaltenSetzen($funktion, null, null);
                $weg[] = $funktion;
            }
        }

        return [$dazu, $weg];
    }

    /**
     * Nimmt eine Funktion aus der Freigabe (der Jobsuchende lehnt sie ab oder beendet sie). Die letzte lässt sich so
     * nicht entfernen: Dann endet die ganze Freigabe, das macht der Aufrufer.
     *
     * @return bool false, wenn die Funktion nicht freigegeben war
     *
     * @throws \LogicException bei der letzten Funktion
     */
    public function funktionEntfernen(KiFunktion $funktion): bool
    {
        if (!$this->hatFunktion($funktion)) {
            return false;
        }
        if ([$funktion] === $this->funktionen()) {
            throw new \LogicException('Ohne Funktion endet die KI-Freigabe; die letzte Funktion lässt sich nicht einzeln entfernen.');
        }
        $this->spaltenUebernehmen();
        $this->spaltenSetzen($funktion, null, null);

        return true;
    }

    /**
     * Der Admin ändert sein Tageslimit. Ein kleinerer Wert des Jobsuchenden bleibt, ein größerer fällt weg.
     */
    public function tageslimitAendern(int $tageslimit): void
    {
        $this->tageslimit = self::pruefen($tageslimit);
        if (null !== $this->tageslimitJobsuchender && $this->tageslimitJobsuchender >= $this->tageslimit) {
            $this->tageslimitJobsuchender = null;
        }
    }

    /**
     * Der Jobsuchende senkt das Tageslimit; null = wieder das des Admins.
     *
     * @throws \InvalidArgumentException wenn der Wert negativ ist oder über dem Tageslimit des Admins liegt
     */
    public function tageslimitSenken(?int $tageslimit): void
    {
        if (null !== $tageslimit && ($tageslimit < 0 || $tageslimit > $this->tageslimit)) {
            throw new \InvalidArgumentException(\sprintf('Das Tageslimit lässt sich nur auf einen Wert von 0 bis %d senken.', $this->tageslimit));
        }
        $this->tageslimitJobsuchender = $tageslimit === $this->tageslimit ? null : $tageslimit;
    }

    /**
     * Der Admin ändert sein Tageslimit für Anschreiben. Ein kleinerer Wert des Jobsuchenden bleibt, ein größerer fällt
     * weg.
     */
    public function tageslimitAnschreibenAendern(int $tageslimit): void
    {
        $this->tageslimitAnschreiben = self::pruefen($tageslimit);
        if (null !== $this->tageslimitAnschreibenJobsuchender && $this->tageslimitAnschreibenJobsuchender >= $this->tageslimitAnschreiben) {
            $this->tageslimitAnschreibenJobsuchender = null;
        }
    }

    /**
     * Der Jobsuchende senkt das Tageslimit für Anschreiben; null = wieder das des Admins.
     *
     * @throws \InvalidArgumentException wenn der Wert negativ ist oder über dem Tageslimit des Admins liegt
     */
    public function tageslimitAnschreibenSenken(?int $tageslimit): void
    {
        if (null !== $tageslimit && ($tageslimit < 0 || $tageslimit > $this->tageslimitAnschreiben)) {
            throw new \InvalidArgumentException(\sprintf('Das Tageslimit für Anschreiben lässt sich nur auf einen Wert von 0 bis %d senken.', $this->tageslimitAnschreiben));
        }
        $this->tageslimitAnschreibenJobsuchender = $tageslimit === $this->tageslimitAnschreiben ? null : $tageslimit;
    }

    /**
     * Der Jobsuchende stimmt den Funktionen zu, die ihm der Hinweis gezeigt hat. Nicht freigegebene Funktionen bleiben
     * außen vor, ein früherer Zeitpunkt bleibt stehen.
     *
     * @param list<KiFunktion> $funktionen
     *
     * @return list<KiFunktion> die Funktionen, denen er damit neu zugestimmt hat
     *
     * @throws \LogicException bei einer beendeten Freigabe
     */
    public function zustimmen(array $funktionen, \DateTimeImmutable $am): array
    {
        if ($this->istBeendet()) {
            throw new \LogicException('Einer beendeten KI-Freigabe kann niemand zustimmen.');
        }
        $this->spaltenUebernehmen();
        $neu = [];
        foreach ($this->wartendeFunktionen() as $funktion) {
            if (\in_array($funktion, $funktionen, true)) {
                $this->spaltenSetzen($funktion, $this->spalten($funktion)[0], self::ortszeit($am));
                $neu[] = $funktion;
            }
        }

        return $neu;
    }

    /**
     * Der Admin beendet die Freigabe (oder sie endet mit seiner endgültigen Löschung). Ein früherer Zeitpunkt bleibt.
     * Die Funktionen fallen weg; erteilt die Version vor #287 die Zeile neu, beginnt sie so ohne alte Zustimmungen.
     */
    public function beenden(\DateTimeImmutable $am): void
    {
        $this->beendetAm ??= self::ortszeit($am);
        foreach (KiFunktion::cases() as $funktion) {
            $this->spaltenSetzen($funktion, null, null);
        }
    }

    /**
     * @param list<KiFunktion> $funktionen
     */
    private function funktionenErteilen(array $funktionen, \DateTimeImmutable $am): void
    {
        if ([] === $funktionen) {
            throw new \InvalidArgumentException('Eine KI-Freigabe gilt für mindestens eine Funktion.');
        }
        foreach ($funktionen as $funktion) {
            $this->spaltenSetzen($funktion, self::ortszeit($am), null);
        }
    }

    /**
     * Ob die Version vor #287 die Zeile zuletzt erteilt hat (Konzept § 4.10); dann gelten die Spalten je Funktion nicht,
     * sondern „erteilt am“ und „zugestimmt am“ der Freigabe für Bewerten und Vorausfüllen; Anschreiben sind dann nicht
     * freigegeben. Das ist so, wenn sie nicht beendet ist und
     * - keine gültigen Spalten je Funktion hat (von der Version davor angelegt),
     * - eine Funktion vor der Freigabe erteilt ist: Die neue Version erteilt Funktionen nie vor der Freigabe, die
     *   Version davor erteilt eine Freigabe nach einem Rollback aber neu, ohne die alten Spalten je Funktion zu leeren,
     * - oder „zugestimmt am“ leer ist, obwohl beiden Funktionen zugestimmt ist: Die neue Version setzt es dann
     *   immer, die Version davor leert es beim neuen Erteilen.
     * Setzt die Version davor „zugestimmt am“, weil der Jobsuchende dort zustimmt, gilt das hier nicht: Diese Zustimmung
     * gibt in der neuen Version keine Funktion frei und ersetzt keine Zustimmung je Funktion.
     */
    private function istZeileDerVersionDavor(): bool
    {
        if ($this->istBeendet()) {
            return false;
        }
        if (null === $this->bewertenErteiltAm && null === $this->vorausfuellenErteiltAm) {
            // Eine Freigabe nur für Anschreiben kann allein die neue Version anlegen (#288)
            return null === $this->anschreibenErteiltAm || $this->anschreibenVeraltet();
        }
        foreach ([$this->bewertenErteiltAm, $this->vorausfuellenErteiltAm] as $funktionErteiltAm) {
            if (null !== $funktionErteiltAm && $funktionErteiltAm < $this->erteiltAm) {
                return true;
            }
        }

        return null === $this->zugestimmtAm && null !== $this->bewertenZugestimmtAm && null !== $this->vorausfuellenZugestimmtAm;
    }

    /**
     * Ob die Spalten für Anschreiben aus einer früheren Freigabe stammen: Die Version vor #288 kennt sie nicht und lässt
     * sie beim Beenden und neuen Erteilen stehen; die neue Version erteilt Anschreiben nie vor der Freigabe.
     */
    private function anschreibenVeraltet(): bool
    {
        return null !== $this->anschreibenErteiltAm && $this->anschreibenErteiltAm < $this->erteiltAm;
    }

    /**
     * Schreibt den Stand einer Zeile der Version vor #287 in die Spalten je Funktion, bevor sie sich ändert; alte Werte
     * darin fallen so weg, ebenso veraltete Spalten für Anschreiben.
     */
    private function spaltenUebernehmen(): void
    {
        if ($this->istZeileDerVersionDavor()) {
            $erteiltAm = $this->erteiltAm;
            $zugestimmtAm = $this->zugestimmtAm;
            $this->spaltenSetzen(KiFunktion::Anschreiben, null, null);
            $this->spaltenSetzen(KiFunktion::Bewerten, $erteiltAm, $zugestimmtAm);
            $this->spaltenSetzen(KiFunktion::Vorausfuellen, $erteiltAm, $zugestimmtAm);
        } elseif ($this->anschreibenVeraltet()) {
            $this->spaltenSetzen(KiFunktion::Anschreiben, null, null);
        }
    }

    /**
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable} erteilt am, zugestimmt am
     */
    private function spalten(KiFunktion $funktion): array
    {
        if (KiFunktion::Anschreiben === $funktion) {
            return $this->istZeileDerVersionDavor() || $this->anschreibenVeraltet() ? [null, null] : [$this->anschreibenErteiltAm, $this->anschreibenZugestimmtAm];
        }
        if ($this->istZeileDerVersionDavor()) {
            return [$this->erteiltAm, $this->zugestimmtAm];
        }

        return match ($funktion) {
            KiFunktion::Bewerten => [$this->bewertenErteiltAm, $this->bewertenZugestimmtAm],
            KiFunktion::Vorausfuellen => [$this->vorausfuellenErteiltAm, $this->vorausfuellenZugestimmtAm],
        };
    }

    private function spaltenSetzen(KiFunktion $funktion, ?\DateTimeImmutable $erteiltAm, ?\DateTimeImmutable $zugestimmtAm): void
    {
        switch ($funktion) {
            case KiFunktion::Bewerten:
                $this->bewertenErteiltAm = $erteiltAm;
                $this->bewertenZugestimmtAm = $zugestimmtAm;
                break;
            case KiFunktion::Vorausfuellen:
                $this->vorausfuellenErteiltAm = $erteiltAm;
                $this->vorausfuellenZugestimmtAm = $zugestimmtAm;
                break;
            case KiFunktion::Anschreiben:
                $this->anschreibenErteiltAm = $erteiltAm;
                $this->anschreibenZugestimmtAm = $zugestimmtAm;
                break;
        }
        // Für die Version vor #287, die darin die Zustimmung zu beiden Funktionen liest (Konzept § 4.10)
        $this->zugestimmtAm = null === $this->bewertenZugestimmtAm || null === $this->vorausfuellenZugestimmtAm
            ? null
            : max($this->bewertenZugestimmtAm, $this->vorausfuellenZugestimmtAm);
    }

    private static function pruefen(int $tageslimit): int
    {
        if ($tageslimit < 0) {
            throw new \InvalidArgumentException('Das Tageslimit ist eine ganze Zahl ab 0.');
        }

        return $tageslimit;
    }

    /**
     * Gespeichert wird ohne Zeitzone; wie bei den übrigen Zeitpunkten steht alles in der Zeitzone von PHP.
     */
    private static function ortszeit(\DateTimeImmutable $am): \DateTimeImmutable
    {
        return $am->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}

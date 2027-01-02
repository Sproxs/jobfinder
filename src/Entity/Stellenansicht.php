<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Eine Stelle, wie ein bestimmter Jobsuchender sie sieht (Glossar „Stelle“: „nur über Anzeigen, die er sehen darf,
 * und nur mit deren Angaben“; Konzept § 4.4, ADR 0007, E6). Entsteht über Stelle::fuer() oder Stelle::fuerAlle()
 * und ändert nichts. Sichten, Testlauf, Bewertung und alle Ansichten arbeiten mit ihr statt mit der Stelle.
 */
final readonly class Stellenansicht
{
    /**
     * @param list<StellenOrt> $orte
     * @param list<Anzeige>    $anzeigen
     */
    public function __construct(
        private Stelle $stelle,
        private string $firma,
        private string $titel,
        private ?string $beschreibung,
        private array $orte,
        private array $anzeigen,
        private ?\DateTimeImmutable $nichtMehrAusgeschriebenSeit,
        private bool $keywordAusnahme = false,
        private bool $beschreibungAusMail = false,
        private ?Arbeitsmodell $arbeitsmodell = null,
    ) {
    }

    public function getStelle(): Stelle
    {
        return $this->stelle;
    }

    public function getId(): ?int
    {
        return $this->stelle->getId();
    }

    public function getFirma(): string
    {
        return $this->firma;
    }

    public function getTitel(): string
    {
        return $this->titel;
    }

    /**
     * Dieselbe wie an der Stelle: Jede Anzeige der Stelle hat denselben Fingerprint, also dieselbe normalisierte Firma.
     */
    public function getFirmaNormalisiert(): string
    {
        return $this->stelle->getFirmaNormalisiert();
    }

    public function getBeschreibung(): ?string
    {
        return $this->beschreibung;
    }

    public function getBranche(): ?string
    {
        return $this->stelle->getBranche();
    }

    /**
     * Das der Stelle, für den Empfänger einer Mail ersetzt durch die genauere Angabe aus ihr (Stelle::fuer(), #293).
     */
    public function getArbeitsmodell(): Arbeitsmodell
    {
        return $this->arbeitsmodell ?? $this->stelle->getArbeitsmodell();
    }

    public function getGehaltMin(): ?int
    {
        return $this->stelle->getGehaltMin();
    }

    public function getGehaltMax(): ?int
    {
        return $this->stelle->getGehaltMax();
    }

    public function istGehaltHochgerechnet(): bool
    {
        return $this->stelle->istGehaltHochgerechnet();
    }

    public function istVermittlerstelle(): ?bool
    {
        return $this->stelle->istVermittlerstelle();
    }

    /**
     * @return list<StellenOrt>
     */
    public function getOrte(): array
    {
        return $this->orte;
    }

    /**
     * @return list<Anzeige>
     */
    public function getAnzeigen(): array
    {
        return $this->anzeigen;
    }

    /**
     * Pro Quelle die zuletzt gesehene aktive Anzeige mit Link, in der Reihenfolge, in der die Quellen zur
     * Stelle kamen (Links in Trefferliste und Sichtungen).
     *
     * @return list<Anzeige>
     */
    public function anzeigenZumVerlinken(): array
    {
        $proQuelle = [];
        foreach ($this->anzeigen as $anzeige) {
            if (!$anzeige->istAktiv() || !$anzeige->hatLink()) {
                continue;
            }

            $bisher = $proQuelle[$anzeige->getQuelle()] ?? null;
            if (null === $bisher || $anzeige->getZuletztGesehen() > $bisher->getZuletztGesehen()) {
                $proQuelle[$anzeige->getQuelle()] = $anzeige;
            }
        }

        return array_values($proQuelle);
    }

    /**
     * Seit wann die Stelle für den Jobsuchenden nicht mehr ausgeschrieben ist (Glossar): Keine Quelle liefert mehr
     * eine Anzeige, die er sehen darf. null = noch ausgeschrieben.
     */
    public function getNichtMehrAusgeschriebenSeit(): ?\DateTimeImmutable
    {
        return $this->nichtMehrAusgeschriebenSeit;
    }

    public function istAusgeschrieben(): bool
    {
        return null === $this->nichtMehrAusgeschriebenSeit;
    }

    /**
     * Ob die Stelle für diesen Jobsuchenden keinen Keyword-Treffer braucht: Er hat an ihr eine aktive Anzeige aus
     * einer Mail (Konzept § 4.5, „Keyword-Ausnahme für Anzeigen aus Mails“). Für alle anderen gilt das Keyword weiter.
     */
    public function hatKeywordAusnahme(): bool
    {
        return $this->keywordAusnahme;
    }

    /**
     * Ob die Beschreibung nur der Ausschnitt aus einer Mail ist (StepStone, Indeed; #252, #253); die Beschreibung aus
     * einem Einzelvorschlag von StepStone (#320) ist keiner.
     */
    public function istBeschreibungAusMail(): bool
    {
        return $this->beschreibungAusMail;
    }

    /**
     * Ob über die Stelle nur bekannt ist, was Mails kurz nennen (Titel, Firma, Ort, bei StepStone und Indeed ein
     * Ausschnitt): keine Beschreibung außer einem Ausschnitt aus einer Mail und mindestens eine Anzeige aus einer Mail.
     * Die Bewertung hat dann die Datengrundlage „dünn“ (Konzept § 4.3, § 4.6). Nennt ein Einzelvorschlag von StepStone
     * die Beschreibung der Stelle (#320), ist das eine Beschreibung; die Datengrundlage bestimmt dann das LLM.
     */
    public function hatNurAngabenAusMails(): bool
    {
        if (!$this->beschreibungAusMail && null !== $this->beschreibung && '' !== trim($this->beschreibung)) {
            return false;
        }
        foreach ($this->anzeigen as $anzeige) {
            if ($anzeige->istAusMail()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Die Anzeige aus einer Mail, die „Ganze Anzeige einfügen“ vervollständigt (#376): Nur wenn über die Stelle nur
     * kurze Angaben aus Mails bekannt sind (hatNurAngabenAusMails()), die erste eigene Anzeige aus einer Mail mit nur
     * kurzen Angaben, eine aktive vor einer verschwundenen; sonst null (das Angebot fehlt). Nur sinnvoll für die Ansicht
     * eines Jobsuchenden (Stelle::fuer()), denn nur dort sind alle privaten Anzeigen seine.
     */
    public function anzeigeZumVervollstaendigen(): ?Anzeige
    {
        if (!$this->hatNurAngabenAusMails()) {
            return null;
        }
        $verschwunden = null;
        foreach ($this->anzeigen as $anzeige) {
            if (!$anzeige->hatNurKurzeAngabenAusMail()) {
                continue;
            }
            if ($anzeige->istAktiv()) {
                return $anzeige;
            }
            $verschwunden ??= $anzeige;
        }

        return $verschwunden;
    }
}

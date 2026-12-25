<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Arbeitsmodell;
use App\Entity\Datengrundlage;

/**
 * Die geprüfte Antwort des LLM auf eine Bewertung (Konzept § 4.6), dazu das JSON-Schema, nach dem das LLM antwortet
 * (strukturierte Ausgabe, ADR 0005).
 *
 * pruefen() verlangt Score als ganze Zahl von 0 bis 100, eine nicht leere Begründung, Pro und Contra als Listen von
 * Texten, eine Datengrundlage aus der festen Liste und optionale Angaben aus dem Text (Gehalt min/max, Arbeitsmodell mit
 * den Werten aus dem Glossar, Tech-Stack, Seniority). Unbekannte Felder und falsche Typen machen die Antwort ungültig;
 * leere Einträge in Listen und leere Texte werden entfernt.
 */
final readonly class Bewertungsantwort
{
    /** @var list<string> */
    private const array FELDER = ['score', 'begruendung', 'pro', 'contra', 'datengrundlage', 'aus_text'];

    /** @var list<string> */
    private const array FELDER_AUS_TEXT = ['gehalt_min', 'gehalt_max', 'arbeitsmodell', 'tech_stack', 'seniority'];

    /**
     * JSON-Schema der Antwort. Grenzen wie 0–100 stehen nur in der Beschreibung, weil die strukturierte Ausgabe
     * keine Zahlengrenzen kennt; geprüft werden sie in pruefen().
     *
     * @var array<string, mixed>
     */
    public const array SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => self::FELDER,
        'properties' => [
            'score' => [
                'type' => 'integer',
                'description' => 'Wie gut die Stelle zum Kandidatenprofil passt, ganze Zahl von 0 (gar nicht) bis 100 (perfekt)',
            ],
            'begruendung' => [
                'type' => 'string',
                'description' => 'Kurze Begründung des Scores in ein bis drei Sätzen auf Deutsch',
            ],
            'pro' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Was für die Stelle spricht, kurze Stichpunkte',
            ],
            'contra' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Was gegen die Stelle spricht, kurze Stichpunkte',
            ],
            'datengrundlage' => [
                'type' => 'string',
                'enum' => ['gut', 'mittel', 'duenn'],
                'description' => 'Wie viel über die Stelle bekannt ist; duenn, wenn nur ein Ausschnitt der Anzeige vorliegt oder die Beschreibung fehlt',
            ],
            'aus_text' => [
                'type' => 'object',
                'additionalProperties' => false,
                'description' => 'Angaben, die ausdrücklich im Anzeigentext stehen; jede weglassen, die dort nicht steht',
                'properties' => [
                    'gehalt_min' => ['type' => 'integer', 'description' => 'Untere Grenze des Gehalts, Jahresbrutto Vollzeit in Euro'],
                    'gehalt_max' => ['type' => 'integer', 'description' => 'Obere Grenze des Gehalts, Jahresbrutto Vollzeit in Euro'],
                    'arbeitsmodell' => ['type' => 'string', 'enum' => ['remote', 'hybrid', 'homeoffice_moeglich', 'vor_ort', 'unbekannt']],
                    'tech_stack' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Genannte Technologien, Sprachen und Werkzeuge'],
                    'seniority' => ['type' => 'string', 'description' => 'Geforderte Erfahrungsstufe, z. B. junior, mid, senior, lead'],
                ],
            ],
        ],
    ];

    /**
     * @param list<string> $pro
     * @param list<string> $contra
     */
    private function __construct(
        public int $score,
        public string $begruendung,
        public array $pro,
        public array $contra,
        public Datengrundlage $datengrundlage,
        public AngabenAusText $ausText,
    ) {
    }

    /**
     * @param array<mixed> $daten die Antwort des LLM als JSON-Objekt
     *
     * @throws UngueltigeBewertungsantwort mit dem Feld, das nicht passt
     */
    public static function pruefen(array $daten): self
    {
        self::nurBekannteFelder($daten, self::FELDER, '');

        $score = $daten['score'] ?? null;
        if (!\is_int($score)) {
            throw new UngueltigeBewertungsantwort('score fehlt oder ist keine ganze Zahl');
        }
        if ($score < 0 || $score > 100) {
            throw new UngueltigeBewertungsantwort(\sprintf('score %d liegt nicht zwischen 0 und 100', $score));
        }

        $begruendung = $daten['begruendung'] ?? null;
        if (!\is_string($begruendung) || '' === trim($begruendung)) {
            throw new UngueltigeBewertungsantwort('begruendung fehlt oder ist leer');
        }

        $datengrundlage = $daten['datengrundlage'] ?? null;
        $datengrundlage = \is_string($datengrundlage) ? Datengrundlage::tryFrom($datengrundlage) : null;
        if (null === $datengrundlage) {
            throw new UngueltigeBewertungsantwort('datengrundlage fehlt oder ist nicht gut, mittel oder duenn');
        }

        return new self(
            $score,
            trim($begruendung),
            self::textliste($daten, 'pro', true),
            self::textliste($daten, 'contra', true),
            $datengrundlage,
            self::ausText($daten['aus_text'] ?? null),
        );
    }

    /**
     * Dieselbe Antwort mit einer anderen Datengrundlage, etwa „dünn“ für eine Stelle, von der nur Angaben aus Mails
     * bekannt sind (Konzept § 4.3).
     */
    public function mitDatengrundlage(Datengrundlage $datengrundlage): self
    {
        return new self($this->score, $this->begruendung, $this->pro, $this->contra, $datengrundlage, $this->ausText);
    }

    private static function ausText(mixed $ausText): AngabenAusText
    {
        if (null === $ausText) {
            return new AngabenAusText();
        }
        // Ein leeres JSON-Objekt kommt als leeres Array an.
        if (!\is_array($ausText) || ([] !== $ausText && array_is_list($ausText))) {
            throw new UngueltigeBewertungsantwort('aus_text ist kein Objekt');
        }
        self::nurBekannteFelder($ausText, self::FELDER_AUS_TEXT, 'aus_text.');

        $gehaltMin = self::gehalt($ausText, 'gehalt_min');
        $gehaltMax = self::gehalt($ausText, 'gehalt_max');
        if (null !== $gehaltMin && null !== $gehaltMax && $gehaltMin > $gehaltMax) {
            throw new UngueltigeBewertungsantwort(\sprintf('aus_text.gehalt_min %d ist größer als gehalt_max %d', $gehaltMin, $gehaltMax));
        }

        $arbeitsmodell = $ausText['arbeitsmodell'] ?? null;
        if (null !== $arbeitsmodell) {
            $arbeitsmodell = \is_string($arbeitsmodell) ? Arbeitsmodell::tryFrom($arbeitsmodell) : null;
            if (null === $arbeitsmodell) {
                throw new UngueltigeBewertungsantwort('aus_text.arbeitsmodell ist keiner der Werte remote, hybrid, homeoffice_moeglich, vor_ort, unbekannt');
            }
        }

        $seniority = $ausText['seniority'] ?? null;
        if (null !== $seniority && !\is_string($seniority)) {
            throw new UngueltigeBewertungsantwort('aus_text.seniority ist kein Text');
        }
        $seniority = null === $seniority || '' === trim($seniority) ? null : trim($seniority);

        // Doppelte Technologien (ohne Groß/klein) nur einmal, die erste Schreibweise bleibt.
        $techStack = [];
        foreach (self::textliste($ausText, 'tech_stack', false, 'aus_text.') as $technologie) {
            $techStack[mb_strtolower($technologie)] ??= $technologie;
        }

        return new AngabenAusText(
            $gehaltMin,
            $gehaltMax,
            Arbeitsmodell::Unbekannt === $arbeitsmodell ? null : $arbeitsmodell,
            array_values($techStack),
            $seniority,
        );
    }

    /**
     * @param array<mixed> $daten
     */
    private static function gehalt(array $daten, string $feld): ?int
    {
        $wert = $daten[$feld] ?? null;
        if (null === $wert) {
            return null;
        }
        if (!\is_int($wert) || $wert <= 0) {
            throw new UngueltigeBewertungsantwort(\sprintf('aus_text.%s ist keine ganze Zahl über 0', $feld));
        }

        return $wert;
    }

    /**
     * @param array<mixed> $daten
     *
     * @return list<string> ohne leere Einträge, Ränder abgeschnitten
     */
    private static function textliste(array $daten, string $feld, bool $pflicht, string $praefix = ''): array
    {
        $liste = $daten[$feld] ?? null;
        if (null === $liste && !$pflicht) {
            return [];
        }
        if (!\is_array($liste) || !array_is_list($liste)) {
            throw new UngueltigeBewertungsantwort(\sprintf('%s%s fehlt oder ist keine Liste', $praefix, $feld));
        }

        $texte = [];
        foreach ($liste as $eintrag) {
            if (!\is_string($eintrag)) {
                throw new UngueltigeBewertungsantwort(\sprintf('%s%s enthält etwas anderes als Text', $praefix, $feld));
            }
            if ('' !== trim($eintrag)) {
                $texte[] = trim($eintrag);
            }
        }

        return $texte;
    }

    /**
     * @param array<mixed> $daten
     * @param list<string> $erlaubt
     */
    private static function nurBekannteFelder(array $daten, array $erlaubt, string $praefix): void
    {
        foreach (array_keys($daten) as $feld) {
            if (!\in_array((string) $feld, $erlaubt, true)) {
                throw new UngueltigeBewertungsantwort(\sprintf('unbekanntes Feld %s%s', $praefix, $feld));
            }
        }
    }
}

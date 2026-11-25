<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

/**
 * Normalisiert Firma und Titel so, dass dieselbe Stelle aus verschiedenen Quellen denselben
 * Fingerprint bekommt (Konzept § 4.4 Punkt 2). Der Ort gehört nicht zum Fingerprint.
 */
final readonly class Normalisierung
{
    /**
     * Rechtsformen, die überall im Firmennamen wegfallen. Sie sind lang oder auffällig genug,
     * dass sie kaum Teil des eigentlichen Namens sind (z. B. „zeitconcept GmbH Landshut“).
     */
    private const array RECHTSFORMEN_UEBERALL = [
        // „GmbH & Co. KG“ und Varianten, auch abgekürzt zu „GmbH & Co.“
        '(?:g?gmbh|ag|se|ug)\s*&\s*co\.?(?:\s*(?:kgaa|kg|ohg))?',
        'ug\s*\(\s*haftungsbeschränkt\s*\)',
        'e\.\s*v\.?',
        'g?gmbh',
        'mbh',
    ];

    /**
     * Kurze Rechtsformen, die nur am Ende wegfallen, damit z. B. „SE Consulting“ heil bleibt.
     * Abgeglichen wird nach dem Entfernen der Satzzeichen.
     */
    private const array RECHTSFORMEN_AM_ENDE = [
        'ag', 'se', 'kg', 'kgaa', 'ohg', 'gbr', 'eg', 'ev', 'ug', 'co',
        'ltd', 'limited', 'inc', 'llc', 'plc', 'bv', 'partg', 'partgmbb', 'mbb',
    ];

    /** Kürzel für Geschlechter in „m/w/d“ und Varianten */
    private const string GESCHLECHT = '(?:m|w|d|f|x|i|div|divers)';

    public function firma(string $firma): string
    {
        $text = $this->vorbereiten($firma);

        foreach (self::RECHTSFORMEN_UEBERALL as $rechtsform) {
            $text = $this->ersetzen('/(?<![\p{L}\p{N}])'.$rechtsform.'(?![\p{L}\p{N}])/u', ' ', $text);
        }

        $text = $this->ersetzen('/[^\p{L}\p{N}]+/u', ' ', $text);
        $woerter = $this->woerter($text);

        while (\count($woerter) > 1 && \in_array($woerter[\count($woerter) - 1], self::RECHTSFORMEN_AM_ENDE, true)) {
            array_pop($woerter);
        }

        return implode(' ', $woerter);
    }

    public function titel(string $titel): string
    {
        $text = $this->vorbereiten($titel);

        // Gendersternchen, -doppelpunkt, -unterstrich und „/in“, „/-in“: „Entwickler*innen“ → „Entwickler“
        $text = $this->ersetzen('/(?<=\p{L})[*:_\/]-?in(?:nen)?(?![\p{L}\p{N}])/u', '', $text);

        // Klammerzusätze, auch eine von der Quelle abgeschnittene offene Klammer am Ende
        $text = $this->ersetzen('/\([^()]*\)|\[[^\[\]]*\]/u', ' ', $text);
        $text = $this->ersetzen('/[(\[][^()\[\]]*$/u', ' ', $text);

        // „m/w/d“, „m|w|d“, „all genders“ ohne Klammern
        $geschlecht = self::GESCHLECHT;
        $text = $this->ersetzen('/(?<![\p{L}\p{N}])'.$geschlecht.'(?:\s*[\/|]\s*'.$geschlecht.'){1,3}(?![\p{L}\p{N}])/u', ' ', $text);
        $text = $this->ersetzen('/(?<![\p{L}\p{N}])all\s+genders?(?![\p{L}\p{N}])/u', ' ', $text);

        $text = $this->ersetzen('/\.{3,}|…/u', ' ', $text);
        $text = $this->ersetzen('/[‐‑‒–—―]/u', '-', $text);

        $woerter = [];
        foreach ($this->woerter($text) as $wort) {
            // Satzzeichen am Wortrand ohne Bedeutung; innerhalb bleiben sie („C++“, „.NET“, „Node.js“)
            $wort = $this->ersetzen('/^[,;:!?|\/"„“”]+|[,;:!?|\/"„“”]+$/u', '', $wort);
            if ('' !== $wort && 1 === preg_match('/[\p{L}\p{N}]/u', $wort)) {
                $woerter[] = $wort;
            }
        }

        return implode(' ', $woerter);
    }

    /**
     * Fingerprint der Stelle aus normalisierter Firma und normalisiertem Titel (SHA-256, hex).
     */
    public function fingerprint(string $firma, string $titel): string
    {
        return $this->fingerprintAusNormalisiert($this->firma($firma), $this->titel($titel));
    }

    public function fingerprintAusNormalisiert(string $firmaNormalisiert, string $titelNormalisiert): string
    {
        return hash('sha256', $firmaNormalisiert."\n".$titelNormalisiert);
    }

    private function vorbereiten(string $text): string
    {
        $text = mb_strtolower(mb_scrub($text, 'UTF-8'), 'UTF-8');

        return $this->ersetzen('/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', $text);
    }

    /**
     * @return list<string>
     */
    private function woerter(string $text): array
    {
        return array_values(array_filter(explode(' ', $text), static fn (string $wort): bool => '' !== $wort));
    }

    private function ersetzen(string $muster, string $ersatz, string $text): string
    {
        return preg_replace($muster, $ersatz, $text) ?? $text;
    }
}

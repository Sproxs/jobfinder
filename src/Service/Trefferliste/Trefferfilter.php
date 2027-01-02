<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;

/**
 * Filter und Sortierung der Trefferliste (Konzept § 4.7 Punkt 1): Suchprofil, Bewerbungsstand (Standard „Neu“),
 * Arbeitsmodell, Mindest-Score und „nicht mehr ausgeschrieben“ einblenden. Ohne Einblenden fehlen nicht mehr
 * ausgeschriebene Treffer bei „Neu“ oder „Gemerkt“; ab „Beworben“ sind sie immer zu sehen. Der Mindest-Score gilt
 * für die aktuelle Bewertung; Treffer ohne Bewertung bleiben sichtbar. Das Arbeitsmodell ist das der Quelle, für den Empfänger einer Mail
 * das aus ihr (#293), nie das aus dem Text einer Bewertung (ADR 0002).
 *
 * Seit #347 dazu die Suche in Titel, Firma, Ort und Tech-Stack (jedes Wort muss irgendwo vorkommen; unter
 * „Aussortiert“ ohne Tech-Stack) und das Sortieren nach Entfernung. Alles steht in der Adresse. Es zählen höchstens
 * SUCHE_HOECHSTENS_WOERTER Wörter und SUCHE_HOECHSTENS_ZEICHEN Zeichen.
 */
final readonly class Trefferfilter
{
    /** Wert des Felds `stand` für „alle Stände“ */
    public const string ALLE_STAENDE = 'alle';

    /** Längste Suche in Zeichen; der Rest wird abgeschnitten */
    public const int SUCHE_HOECHSTENS_ZEICHEN = 100;

    /** Höchstens so viele Wörter der Suche zählen */
    public const int SUCHE_HOECHSTENS_WOERTER = 5;

    /** Parameter, die Filter sind (als Chip entfernbar); Stand und Sortierung sind keine */
    public const array FILTER = ['suche', 'suchprofil', 'arbeitsmodell', 'mindest_score', 'nicht_mehr_ausgeschrieben'];

    /**
     * @param int|null             $suchprofilId     null = alle Suchprofile
     * @param Bewerbungsstand|null $stand            null = alle Stände
     * @param Arbeitsmodell|null   $arbeitsmodell    null = alle Arbeitsmodelle
     * @param int|null             $mindestScore     0–100; null = kein Mindest-Score
     * @param string               $suche            gekürzt, Leerraum zusammengefasst; '' = keine Suche
     * @param bool                 $sucheImTechStack ob die Suche auch im Tech-Stack sucht (unter „Aussortiert“ nicht)
     */
    public function __construct(
        public ?int $suchprofilId = null,
        public ?Bewerbungsstand $stand = Bewerbungsstand::Neu,
        public ?Arbeitsmodell $arbeitsmodell = null,
        public bool $nichtMehrAusgeschriebeneEinblenden = false,
        public ?int $mindestScore = null,
        public Treffersortierung $sortierung = Treffersortierung::Score,
        public string $suche = '',
        public bool $sucheImTechStack = true,
    ) {
    }

    /**
     * Liest Filter und Sortierung aus den Parametern einer Anfrage. Unbekannte Werte gelten wie fehlende; ein
     * Suchprofil zählt nur, wenn es zu den eigenen gehört, ein Mindest-Score nur als ganze Zahl von 0 bis 100.
     *
     * @param array<array-key, mixed> $parameter
     * @param list<int>               $eigeneSuchprofile IDs der Suchprofile des Jobsuchenden
     */
    public static function ausParametern(array $parameter, array $eigeneSuchprofile): self
    {
        $suchprofil = self::text($parameter, 'suchprofil');
        $suchprofilId = ctype_digit($suchprofil) && \in_array((int) $suchprofil, $eigeneSuchprofile, true) ? (int) $suchprofil : null;

        $stand = self::text($parameter, 'stand');
        $bewerbungsstand = self::ALLE_STAENDE === $stand ? null : (Bewerbungsstand::tryFrom($stand) ?? Bewerbungsstand::Neu);

        $mindestScore = self::text($parameter, 'mindest_score');
        $mindestScore = ctype_digit($mindestScore) && (int) $mindestScore <= 100 ? (int) $mindestScore : null;

        return new self(
            $suchprofilId,
            $bewerbungsstand,
            Arbeitsmodell::tryFrom(self::text($parameter, 'arbeitsmodell')),
            '1' === self::text($parameter, 'nicht_mehr_ausgeschrieben'),
            $mindestScore,
            Treffersortierung::tryFrom(self::text($parameter, 'sortierung')) ?? Treffersortierung::Score,
            self::suche($parameter),
        );
    }

    /**
     * Liest die Suche aus den Parametern: Leerraum zusammengefasst, höchstens SUCHE_HOECHSTENS_ZEICHEN Zeichen.
     *
     * @param array<array-key, mixed> $parameter
     */
    public static function suche(array $parameter): string
    {
        $suche = preg_replace('/\s+/u', ' ', self::text($parameter, 'suche')) ?? '';

        return trim(mb_substr($suche, 0, self::SUCHE_HOECHSTENS_ZEICHEN));
    }

    /**
     * Die Wörter der Suche; jedes muss in Titel, Firma, einem Ort oder (mit sucheImTechStack) dem Tech-Stack vorkommen.
     *
     * @return list<string>
     */
    public function suchwoerter(): array
    {
        return self::woerter($this->suche);
    }

    /**
     * @return list<string>
     */
    public static function woerter(string $suche): array
    {
        return '' === $suche ? [] : \array_slice(explode(' ', $suche), 0, self::SUCHE_HOECHSTENS_WOERTER);
    }

    /**
     * Ob ein Filter oder eine Suche gesetzt ist (Stand und Sortierung zählen nicht).
     */
    public function hatFilter(): bool
    {
        return '' !== $this->suche || null !== $this->suchprofilId || null !== $this->arbeitsmodell
            || null !== $this->mindestScore || $this->nichtMehrAusgeschriebeneEinblenden;
    }

    /**
     * Derselbe Filter ohne den Filter mit diesem Parameter (ein Wert aus FILTER), etwa für den Chip zum Entfernen.
     */
    public function ohne(string $parameter): self
    {
        return new self(
            'suchprofil' === $parameter ? null : $this->suchprofilId,
            $this->stand,
            'arbeitsmodell' === $parameter ? null : $this->arbeitsmodell,
            'nicht_mehr_ausgeschrieben' === $parameter ? false : $this->nichtMehrAusgeschriebeneEinblenden,
            'mindest_score' === $parameter ? null : $this->mindestScore,
            $this->sortierung,
            'suche' === $parameter ? '' : $this->suche,
            $this->sucheImTechStack,
        );
    }

    /**
     * Derselbe Filter, wie ihn das alte Design kennt (#347): ohne Suche und mit der Standard-Sortierung statt der
     * Entfernung. So wirken die neuen Parameter ohne Schalter nicht, und die Seite sieht aus wie vorher.
     */
    public function fuerAltesDesign(): self
    {
        $sortierung = \in_array($this->sortierung, Treffersortierung::ALTES_DESIGN, true) ? $this->sortierung : Treffersortierung::Score;

        return new self($this->suchprofilId, $this->stand, $this->arbeitsmodell, $this->nichtMehrAusgeschriebeneEinblenden, $this->mindestScore, $sortierung);
    }

    /**
     * Derselbe Stand und dieselbe Sortierung ohne Filter und Suche.
     */
    public function ohneFilter(): self
    {
        return new self(stand: $this->stand, sortierung: $this->sortierung);
    }

    /**
     * Derselbe Filter mit einem anderen Stand (für die Reiter und die verworfenen Treffer unter „Aussortiert“).
     */
    public function mitStand(?Bewerbungsstand $stand): self
    {
        return new self($this->suchprofilId, $stand, $this->arbeitsmodell, $this->nichtMehrAusgeschriebeneEinblenden, $this->mindestScore, $this->sortierung, $this->suche, $this->sucheImTechStack);
    }

    /**
     * Derselbe Filter mit einer anderen Sortierung.
     */
    public function mitSortierung(Treffersortierung $sortierung): self
    {
        return new self($this->suchprofilId, $this->stand, $this->arbeitsmodell, $this->nichtMehrAusgeschriebeneEinblenden, $this->mindestScore, $sortierung, $this->suche, $this->sucheImTechStack);
    }

    /**
     * Filter und Sortierung als Parameter für Links und Formulare, ohne Standardwerte. So bleiben beide beim
     * Blättern und nach den Schnellaktionen erhalten.
     *
     * @return array<string, string>
     */
    public function parameter(): array
    {
        $parameter = [];
        if (null !== $this->suchprofilId) {
            $parameter['suchprofil'] = (string) $this->suchprofilId;
        }
        if (Bewerbungsstand::Neu !== $this->stand) {
            $parameter['stand'] = $this->stand->value ?? self::ALLE_STAENDE;
        }
        if (null !== $this->arbeitsmodell) {
            $parameter['arbeitsmodell'] = $this->arbeitsmodell->value;
        }
        if ($this->nichtMehrAusgeschriebeneEinblenden) {
            $parameter['nicht_mehr_ausgeschrieben'] = '1';
        }
        if (Treffersortierung::Score !== $this->sortierung) {
            $parameter['sortierung'] = $this->sortierung->value;
        }
        if (null !== $this->mindestScore) {
            $parameter['mindest_score'] = (string) $this->mindestScore;
        }
        if ('' !== $this->suche) {
            $parameter['suche'] = $this->suche;
        }

        return $parameter;
    }

    /**
     * @param array<array-key, mixed> $parameter
     */
    private static function text(array $parameter, string $name): string
    {
        $wert = $parameter[$name] ?? '';

        return \is_string($wert) ? trim($wert) : '';
    }
}

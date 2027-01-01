<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stellenansicht;
use App\Service\Ansprechpartner\GelesenerAnsprechpartner;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;

/**
 * Speichert, was die KI beim Lesen des Anzeigentexts gesagt hat (Bewerbungsadresse, #326, und seit #331 die
 * Ansprechpartner), an der Anzeige (Konzept § 4.12, § 4.11, § 5), als JSON
 * verschlüsselt mit LLM_KEY_SCHLUESSEL wie die erkannten Adressen (Bewerbungsadressenablage), samt Prüfsumme des
 * gelesenen Texts. Gelesen wird es nur für genau diesen Text: den, den der Jobsuchende der Stellenansicht sieht. Ändert
 * sich der Text, gilt das Ergebnis nicht mehr.
 */
final readonly class Textlesungsablage
{
    /** Vor #331: nur die Adresse, ohne Personen */
    private const int FORMAT_VOR_331 = 1;

    /** Seit #331: mit den Personen und beim Nachlesen der bisherigen Adresse */
    private const int FORMAT = 2;

    public function __construct(
        private ApiKeyVerschluesselung $verschluesselung,
        private Bewerbungsadressenablage $textablage,
    ) {
    }

    public static function pruefsumme(string $text): string
    {
        return hash('sha256', $text);
    }

    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * @throws \App\Service\Llm\ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function speichern(Anzeige $anzeige, Textlesung $textlesung): void
    {
        $anzeige->textlesungSetzen($this->verschluesselung->verschluesseln(json_encode([
            'format' => self::FORMAT,
            'text' => $textlesung->textPruefsumme,
            ...self::auswahlAlsArray($textlesung->auswahl),
            'bisher' => null === $textlesung->bisher ? null : self::auswahlAlsArray($textlesung->bisher),
            'nur_ansprechpartner' => $textlesung->nurAnsprechpartner,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)));
    }

    /**
     * Das gespeicherte Ergebnis; null, wenn der Text nicht gelesen wurde oder es sich nicht lesen lässt. Ein Ergebnis von
     * vor #331 (Format 1) hat keine Personen und wird deshalb einmal nachgelesen (Textlesung::mussNachlesen()).
     */
    public function lesen(Anzeige $anzeige): ?Textlesung
    {
        $verschluesselt = $anzeige->getTextlesung();
        if (null === $verschluesselt) {
            return null;
        }
        try {
            $daten = json_decode($this->verschluesselung->entschluesseln($verschluesselt), true, 8, \JSON_THROW_ON_ERROR);
        } catch (ApiKeyNichtEntschluesselbar|\JsonException) {
            return null;
        }
        $format = \is_array($daten) ? ($daten['format'] ?? null) : null;
        if (!\is_array($daten) || !\in_array($format, [self::FORMAT_VOR_331, self::FORMAT], true) || !\is_string($daten['text'] ?? null)) {
            return null;
        }
        $auswahl = self::auswahlAusArray($daten, self::FORMAT === $format);
        if (null === $auswahl) {
            return null;
        }
        $bisher = null;
        if (self::FORMAT === $format && null !== ($daten['bisher'] ?? null)) {
            $bisher = \is_array($daten['bisher']) ? self::auswahlAusArray($daten['bisher'], false) : null;
            if (null === $bisher || !$auswahl->istOffen()) {
                return null;
            }
        }

        // Fehlt das Kennzeichen (Format 1 oder vor der Entscheidung des PO vom 01.01.2027), gilt die Adresse wie in #326
        $nurAnsprechpartner = self::FORMAT === $format ? ($daten['nur_ansprechpartner'] ?? false) : false;
        if (!\is_bool($nurAnsprechpartner)) {
            return null;
        }

        return new Textlesung($daten['text'], $auswahl, $bisher, $nurAnsprechpartner);
    }

    /**
     * @return array<string, mixed>
     */
    private static function auswahlAlsArray(Adressauswahl $auswahl): array
    {
        return [
            'stand' => $auswahl->stand->value,
            'adresse' => $auswahl->adresse,
            'begruendung' => $auswahl->begruendung,
            'fundstelle' => $auswahl->fundstelle,
            'mail_ausgeschlossen' => $auswahl->mailAusgeschlossen,
            'sichtung' => $auswahl->sichtungId,
            'seit' => $auswahl->seit?->format(\DateTimeInterface::ATOM),
            'erneut_ab' => $auswahl->erneutAb?->format(\DateTimeInterface::ATOM),
            'personen' => null === $auswahl->personen ? null : array_map(static fn (GelesenerAnsprechpartner $person): array => $person->alsArray(), $auswahl->personen),
        ];
    }

    /**
     * @param array<mixed> $daten
     * @param bool         $mitPersonen Format 2 (#331): mit den Personen eines fertigen Ergebnisses
     */
    private static function auswahlAusArray(array $daten, bool $mitPersonen): ?Adressauswahl
    {
        $stand = \is_string($daten['stand'] ?? null) ? Auswahlstand::tryFrom($daten['stand']) : null;
        $adresse = $daten['adresse'] ?? null;
        $begruendung = $daten['begruendung'] ?? null;
        $fundstelle = $daten['fundstelle'] ?? null;
        $ausgeschlossen = $daten['mail_ausgeschlossen'] ?? null;
        $sichtung = $daten['sichtung'] ?? null;
        $seit = \is_string($daten['seit'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['seit']) : null;
        $erneutAb = \is_string($daten['erneut_ab'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['erneut_ab']) : null;
        $auswahl = match ($stand) {
            Auswahlstand::Regeln, null => null,
            Auswahlstand::Gescheitert => Adressauswahl::gescheitert(),
            Auswahlstand::Gewaehlt => (null === $adresse || \is_string($adresse)) && \is_string($begruendung) && \is_bool($ausgeschlossen)
                && (null === $fundstelle || \is_string($fundstelle))
                ? Adressauswahl::gewaehlt($adresse, $begruendung, $ausgeschlossen, $fundstelle) : null,
            Auswahlstand::Offen => \is_int($sichtung) && $seit instanceof \DateTimeImmutable
                ? Adressauswahl::offen($sichtung, $seit, $erneutAb instanceof \DateTimeImmutable ? $erneutAb : null) : null,
        };
        // Ohne Personen (null) ist der Text nicht nach ihnen gelesen (Textlesung::mussNachlesen())
        if (null === $auswahl || !$mitPersonen || $auswahl->istOffen() || null === ($daten['personen'] ?? null)) {
            return $auswahl;
        }
        if (!\is_array($daten['personen'])) {
            return null;
        }
        $personen = [];
        foreach ($daten['personen'] as $eintrag) {
            $person = GelesenerAnsprechpartner::ausArray($eintrag);
            if (null === $person) {
                return null;
            }
            $personen[] = $person;
        }

        return $auswahl->mitPersonen($personen);
    }

    /**
     * Ob das Lesen des sichtbaren Anzeigentexts durch die KI aussteht (#326, F1), die eine Regel für Versand, Anzeige und
     * Zählung (Bewerbungsadressen::geltend()): Ihre Antwort steht aus, oder sie hat noch nicht begonnen, obwohl sie für
     * diesen Treffer lesen wird (er passt, PassenderTreffer; die festen Regeln nennen keine Bewerbungsadresse und kein
     * Portal; die Stelle ist ausgeschrieben; etwa bei schon 20 wartenden). Bis dahin gilt keine Adresse aus der
     * Originalanzeige. Für einen Treffer, der nicht passt, liest die KI nicht; dann steht nichts aus.
     *
     * @param ?Textlesung    $textlesung       fuerAnsicht($ansicht)
     * @param Adressergebnis $regeln           die gespeicherten Adressen des Texts nach den festen Regeln
     *                                         (Bewerbungsadressenablage::fuerAnsicht($ansicht))
     * @param bool           $passenderTreffer der Treffer der Stellenansicht passt (PassenderTreffer::ist())
     */
    public function stehtAus(Stellenansicht $ansicht, ?Textlesung $textlesung, Adressergebnis $regeln, bool $passenderTreffer): bool
    {
        // Melden die Regeln schon eine Bewerbungsadresse oder das Portal, liest die KI nur wegen der Ansprechpartner
        // (#331); darauf wartet nichts (F13)
        if ($regeln->portalVerlangt || Adressstand::Bewerbungsadresse === $regeln->stand()) {
            return false;
        }
        if (null !== $textlesung) {
            // Eine Lesung nur wegen der Ansprechpartner sperrt die Adresse aus der Originalanzeige nicht (PO, 01.01.2027)
            return !$textlesung->nurAnsprechpartner && $textlesung->adressauswahl()->istOffen();
        }
        $text = $ansicht->getBeschreibung();
        if (!$passenderTreffer || !$this->istEingerichtet() || !$ansicht->istAusgeschrieben() || null === $text || '' === trim($text) || [] === $ansicht->getAnzeigen()) {
            return false;
        }

        return true;
    }

    /**
     * Das Ergebnis für den Text, den der Jobsuchende der Stellenansicht sieht, an einer der Anzeigen, die er sehen darf;
     * null, wenn dieser Text nicht gelesen wurde.
     */
    public function fuerAnsicht(Stellenansicht $ansicht): ?Textlesung
    {
        $text = $ansicht->getBeschreibung();
        if (null === $text || '' === trim($text)) {
            return null;
        }
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $textlesung = $this->lesen($anzeige);
            if (null !== $textlesung && $textlesung->giltFuer($text)) {
                return $textlesung;
            }
        }

        return null;
    }

    /**
     * Die Anzeige, an der das Ergebnis für den sichtbaren Text steht: die, an der schon ein Ergebnis für diesen Text
     * steht, sonst die, aus deren Text die gespeicherten Adressen stammen, sonst die erste, die der Jobsuchende sehen darf.
     */
    public function anzeigeFuer(Stellenansicht $ansicht): ?Anzeige
    {
        $text = $ansicht->getBeschreibung();
        $anzeigen = $ansicht->getAnzeigen();
        if (null === $text || [] === $anzeigen) {
            return null;
        }
        foreach ($anzeigen as $anzeige) {
            if (true === $this->lesen($anzeige)?->giltFuer($text)) {
                return $anzeige;
            }
        }
        foreach ($anzeigen as $anzeige) {
            $gespeichert = $anzeige->getBewerbungsadressen();
            if (null !== $gespeichert && null !== $this->textablage->lesen($gespeichert, $text)) {
                return $anzeige;
            }
        }

        return $anzeigen[0];
    }
}

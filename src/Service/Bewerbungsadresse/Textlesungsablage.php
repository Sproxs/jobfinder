<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stellenansicht;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;

/**
 * Speichert, was die KI beim Lesen des Anzeigentexts gesagt hat, an der Anzeige (#326, Konzept § 4.12, § 5), als JSON
 * verschlüsselt mit LLM_KEY_SCHLUESSEL wie die erkannten Adressen (Bewerbungsadressenablage), samt Prüfsumme des
 * gelesenen Texts. Gelesen wird es nur für genau diesen Text: den, den der Jobsuchende der Stellenansicht sieht. Ändert
 * sich der Text, gilt das Ergebnis nicht mehr.
 */
final readonly class Textlesungsablage
{
    private const int FORMAT = 1;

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
        $auswahl = $textlesung->auswahl;
        $anzeige->textlesungSetzen($this->verschluesselung->verschluesseln(json_encode([
            'format' => self::FORMAT,
            'text' => $textlesung->textPruefsumme,
            'stand' => $auswahl->stand->value,
            'adresse' => $auswahl->adresse,
            'begruendung' => $auswahl->begruendung,
            'fundstelle' => $auswahl->fundstelle,
            'mail_ausgeschlossen' => $auswahl->mailAusgeschlossen,
            'sichtung' => $auswahl->sichtungId,
            'seit' => $auswahl->seit?->format(\DateTimeInterface::ATOM),
            'erneut_ab' => $auswahl->erneutAb?->format(\DateTimeInterface::ATOM),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)));
    }

    /**
     * Das gespeicherte Ergebnis; null, wenn der Text nicht gelesen wurde oder es sich nicht lesen lässt.
     */
    public function lesen(Anzeige $anzeige): ?Textlesung
    {
        $verschluesselt = $anzeige->getTextlesung();
        if (null === $verschluesselt) {
            return null;
        }
        try {
            $daten = json_decode($this->verschluesselung->entschluesseln($verschluesselt), true, 4, \JSON_THROW_ON_ERROR);
        } catch (ApiKeyNichtEntschluesselbar|\JsonException) {
            return null;
        }
        if (!\is_array($daten) || self::FORMAT !== ($daten['format'] ?? null) || !\is_string($daten['text'] ?? null)) {
            return null;
        }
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

        return null === $auswahl ? null : new Textlesung($daten['text'], $auswahl);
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
        if (null !== $textlesung) {
            return $textlesung->auswahl->istOffen();
        }
        $text = $ansicht->getBeschreibung();
        if (!$passenderTreffer || !$this->istEingerichtet() || !$ansicht->istAusgeschrieben() || null === $text || '' === trim($text) || [] === $ansicht->getAnzeigen()) {
            return false;
        }

        return !$regeln->portalVerlangt && Adressstand::Bewerbungsadresse !== $regeln->stand();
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

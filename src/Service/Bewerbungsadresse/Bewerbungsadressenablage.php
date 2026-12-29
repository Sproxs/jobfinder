<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stellenansicht;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;

/**
 * Speichert die im Text einer Anzeige erkannten Bewerbungsadressen an der Anzeige (#299, Konzept § 4.12, § 5; vom PO
 * am 29.12.2026 entschieden) und liest sie für den Text, den ein Jobsuchender sehen darf.
 *
 * Gespeichert wird das ganze Ergebnis der Suche (Adressen mit Einordnung, Fundstelle und Freemail, dazu „Portal
 * verlangt“) als JSON, verschlüsselt mit LLM_KEY_SCHLUESSEL wie Ansprechpartner, samt der SHA-256-Prüfsumme des Texts,
 * aus dem es stammt. Gelesen wird es nur für genau diesen Text: Die Detailansicht zeigt den Text einer der Anzeigen, die
 * der Jobsuchende sehen darf (Stellenansicht); passt keine gespeicherte Prüfsumme (etwa ohne Server-Schlüssel oder weil
 * die Stelle eine ältere Beschreibung zeigt als die Anzeige heute hat), wird der sichtbare Text durchsucht, ohne etwas
 * zu speichern.
 *
 * Ohne Abhängigkeiten vom Container, damit die Migration über den Bestand sie ebenso nutzen kann.
 */
final readonly class Bewerbungsadressenablage
{
    private const int FORMAT = 1;

    public function __construct(
        private Bewerbungsadresssuche $suche,
        private ApiKeyVerschluesselung $verschluesselung,
    ) {
    }

    /**
     * Bestimmt die Adressen im Text der Anzeige neu, wenn sich der Text geändert hat oder noch keine gespeichert sind.
     * Ohne Text oder ohne Server-Schlüssel ist danach nichts gespeichert.
     */
    public function anAnzeige(Anzeige $anzeige, ?string $text): void
    {
        if (null === $text || '' === trim($text) || !$this->verschluesselung->istEingerichtet()) {
            $anzeige->bewerbungsadressenSetzen(null);

            return;
        }
        $bisher = $anzeige->getBewerbungsadressen();
        if (null !== $bisher && $this->lesen($bisher, $text) instanceof Adressergebnis) {
            return;
        }
        $anzeige->bewerbungsadressenSetzen($this->verschluesselt($text));
    }

    /**
     * Das Ergebnis für den Text, den der Jobsuchende der Stellenansicht sieht: gespeichert an einer seiner Anzeigen, sonst
     * aus dem Text gelesen.
     */
    public function fuerAnsicht(Stellenansicht $ansicht): Adressergebnis
    {
        $text = $ansicht->getBeschreibung();
        if (null === $text || '' === trim($text)) {
            return $this->suche->imText(null);
        }
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $gespeichert = $anzeige->getBewerbungsadressen();
            $ergebnis = null === $gespeichert ? null : $this->lesen($gespeichert, $text);
            if ($ergebnis instanceof Adressergebnis) {
                return $ergebnis;
            }
        }

        return $this->suche->imText($text);
    }

    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * Durchsucht den Text und gibt das Ergebnis verschlüsselt zurück, so wie es an der Anzeige steht.
     *
     * @throws \App\Service\Llm\ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL
     */
    public function verschluesselt(string $text): string
    {
        $ergebnis = $this->suche->imText($text);

        return $this->verschluesselung->verschluesseln(json_encode([
            'format' => self::FORMAT,
            'text' => hash('sha256', $text),
            'portal_verlangt' => $ergebnis->portalVerlangt,
            'funde' => array_map(static fn (Adressfund $fund): array => [
                'adresse' => $fund->adresse,
                'einordnung' => $fund->einordnung->value,
                'fundstelle' => $fund->fundstelle,
                'freemail' => $fund->freemail,
            ], $ergebnis->funde),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * Das gespeicherte Ergebnis, wenn es aus genau diesem Text stammt; sonst (anderer Text, nicht entschlüsselbar,
     * unbekanntes Format) null.
     */
    public function lesen(string $verschluesselt, string $text): ?Adressergebnis
    {
        try {
            $daten = json_decode($this->verschluesselung->entschluesseln($verschluesselt), true, 8, \JSON_THROW_ON_ERROR);
        } catch (ApiKeyNichtEntschluesselbar|\JsonException) {
            return null;
        }
        if (!\is_array($daten) || self::FORMAT !== ($daten['format'] ?? null) || hash('sha256', $text) !== ($daten['text'] ?? null)
            || !\is_bool($daten['portal_verlangt'] ?? null) || !\is_array($daten['funde'] ?? null)) {
            return null;
        }
        $funde = [];
        foreach ($daten['funde'] as $fund) {
            $einordnung = \is_array($fund) && \is_string($fund['einordnung'] ?? null) ? Adresseinordnung::tryFrom($fund['einordnung']) : null;
            if (!\is_array($fund) || null === $einordnung || !\is_string($fund['adresse'] ?? null) || !\is_string($fund['fundstelle'] ?? null) || !\is_bool($fund['freemail'] ?? null)) {
                return null;
            }
            $funde[] = new Adressfund($fund['adresse'], $einordnung, $fund['fundstelle'], $fund['freemail']);
        }

        return new Adressergebnis($funde, $daten['portal_verlangt']);
    }
}

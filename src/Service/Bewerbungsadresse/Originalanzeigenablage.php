<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stellenansicht;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;

/**
 * Speichert das Ergebnis des Abrufs der Originalanzeige an der Anzeige (#300, Konzept § 4.12, § 5) und liest es für
 * die Anzeigen, die ein Jobsuchender sehen darf (Stellenansicht). Link, Ergebnis, Adressen samt Einordnung, Fundstelle
 * und Freemail, „Portal verlangt“ und Bewerbungslink stehen als JSON verschlüsselt mit LLM_KEY_SCHLUESSEL wie die im
 * Anzeigentext erkannten Adressen (Bewerbungsadressenablage); der Zeitpunkt des Abrufs steht unverschlüsselt daneben.
 */
final readonly class Originalanzeigenablage
{
    private const int FORMAT = 1;

    public function __construct(
        private ApiKeyVerschluesselung $verschluesselung,
    ) {
    }

    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * @throws \App\Service\Llm\ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function speichern(Anzeige $anzeige, Originalanzeige $originalanzeige): void
    {
        $adressen = $originalanzeige->adressen;
        $anzeige->originalanzeigeSetzen($this->verschluesselung->verschluesseln(json_encode([
            'format' => self::FORMAT,
            'link' => $originalanzeige->link,
            'ergebnis' => $originalanzeige->ergebnis->value,
            'portal_verlangt' => $adressen->portalVerlangt,
            'bewerbungslink' => $adressen->bewerbungslink,
            'funde' => array_map(static fn (Adressfund $fund): array => [
                'adresse' => $fund->adresse,
                'einordnung' => $fund->einordnung->value,
                'fundstelle' => $fund->fundstelle,
                'freemail' => $fund->freemail,
            ], $adressen->funde),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)), $originalanzeige->abgerufenAm);
    }

    /**
     * Das gespeicherte Ergebnis; null, wenn die Originalanzeige nicht abgerufen wurde oder sich das Ergebnis nicht lesen
     * lässt (anderer Schlüssel, unbekanntes Format).
     */
    public function lesen(Anzeige $anzeige): ?Originalanzeige
    {
        $verschluesselt = $anzeige->getOriginalanzeige();
        $am = $anzeige->getOriginalanzeigeAbgerufenAm();
        if (null === $verschluesselt || null === $am) {
            return null;
        }
        try {
            $daten = json_decode($this->verschluesselung->entschluesseln($verschluesselt), true, 8, \JSON_THROW_ON_ERROR);
        } catch (ApiKeyNichtEntschluesselbar|\JsonException) {
            return null;
        }
        $ergebnis = \is_array($daten) && \is_string($daten['ergebnis'] ?? null) ? Abrufergebnis::tryFrom($daten['ergebnis']) : null;
        if (!\is_array($daten) || self::FORMAT !== ($daten['format'] ?? null) || null === $ergebnis || !\is_string($daten['link'] ?? null)
            || !\is_bool($daten['portal_verlangt'] ?? null) || !\is_array($daten['funde'] ?? null)
            || (null !== ($daten['bewerbungslink'] ?? null) && !\is_string($daten['bewerbungslink']))) {
            return null;
        }
        $funde = [];
        foreach ($daten['funde'] as $fund) {
            $einordnung = \is_array($fund) && \is_string($fund['einordnung'] ?? null) ? Adresseinordnung::tryFrom($fund['einordnung']) : null;
            if (!\is_array($fund) || null === $einordnung || !\is_string($fund['adresse'] ?? null) || !\is_string($fund['fundstelle'] ?? null) || !\is_bool($fund['freemail'] ?? null)) {
                return null;
            }
            $funde[] = new Adressfund($fund['adresse'], $einordnung, $fund['fundstelle'], $fund['freemail'], Fundort::Originalanzeige);
        }
        /** @var ?string $bewerbungslink */
        $bewerbungslink = $daten['bewerbungslink'] ?? null;

        return new Originalanzeige($daten['link'], $am, $ergebnis, new Adressergebnis($funde, $daten['portal_verlangt'], $bewerbungslink));
    }

    /**
     * Das Ergebnis aus der ersten Anzeige der Stellenansicht, die eins hat; nur Anzeigen, die der Jobsuchende sehen darf.
     */
    public function fuerAnsicht(Stellenansicht $ansicht): ?Originalanzeige
    {
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $originalanzeige = $this->lesen($anzeige);
            if (null !== $originalanzeige) {
                return $originalanzeige;
            }
        }

        return null;
    }

    /**
     * Ob die Originalanzeige zu einer der Anzeigen, die der Jobsuchende sehen darf, schon abgerufen wurde, auch wenn
     * sich das Ergebnis nicht mehr lesen lässt.
     */
    public function istAbgerufen(Stellenansicht $ansicht): bool
    {
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            if (null !== $anzeige->getOriginalanzeigeAbgerufenAm()) {
                return true;
            }
        }

        return false;
    }
}

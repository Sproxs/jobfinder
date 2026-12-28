<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Bewerbungsadresse an Treffern (#299, Konzept § 4.12): erkennen aus dem Anzeigentext, den der Jobsuchende sehen darf
 * (Stellenansicht, ADR 0007), und seine eigene Angabe, die vorgeht. Die erkannte Adresse wird nicht gespeichert; die
 * eigene nur verschlüsselt wie Ansprechpartner. Ob der Treffer dem Jobsuchenden gehört, prüft der Aufrufer.
 */
final readonly class Bewerbungsadressen
{
    public function __construct(
        private Bewerbungsadresssuche $suche,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Nur aus dem Text, den der Jobsuchende des Treffers sehen darf.
     */
    public function erkannt(Sichtung $sichtung): Adressergebnis
    {
        return $this->suche->imText($sichtung->getStellenansicht()->getBeschreibung());
    }

    public function amTreffer(Sichtung $sichtung): TrefferAdresse
    {
        $erkannt = $this->erkannt($sichtung);
        if (null === $sichtung->getBewerbungsadresseGeaendertAm()) {
            return new TrefferAdresse($erkannt, null, false);
        }
        $verschluesselt = $sichtung->getBewerbungsadresse();
        if (null === $verschluesselt) {
            return new TrefferAdresse($erkannt, null, true);
        }
        try {
            return new TrefferAdresse($erkannt, $this->verschluesselung->entschluesseln($verschluesselt), true);
        } catch (ApiKeyNichtEntschluesselbar) {
            return new TrefferAdresse($erkannt, null, true, true);
        }
    }

    /**
     * Ob ein gültiger LLM_KEY_SCHLUESSEL gesetzt ist; ohne ihn lässt sich keine eigene Adresse speichern.
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * Eine gültige Mailadresse in Kleinbuchstaben ohne Leerraum am Rand, sonst null.
     */
    public static function gueltig(string $eingabe): ?string
    {
        $adresse = mb_strtolower(trim($eingabe));
        if ('' === $adresse || mb_strlen($adresse) > 254 || false === filter_var($adresse, \FILTER_VALIDATE_EMAIL, \FILTER_FLAG_EMAIL_UNICODE)) {
            return null;
        }

        return $adresse;
    }

    /**
     * Setzt die eigene Bewerbungsadresse. Gleicht sie der erkannten, gilt wieder die erkannte (keine eigene Angabe).
     *
     * @param string $adresse geprüft mit gueltig()
     *
     * @return bool true, wenn sie jetzt als eigene Angabe gilt; false, wenn sie der erkannten gleicht
     *
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts geändert
     */
    public function aendern(Sichtung $sichtung, string $adresse): bool
    {
        if ($adresse === $this->erkannt($sichtung)->bewerbungsadresse()?->adresse) {
            $this->zuruecksetzen($sichtung);

            return false;
        }
        if (!$this->istEingerichtet()) {
            throw new ServerSchluesselFehlt();
        }
        $sichtung->bewerbungsadresseSetzen($this->verschluesselung->verschluesseln($adresse), $this->clock->now());
        $this->entityManager->flush();

        return true;
    }

    /**
     * Entfernt die Bewerbungsadresse: Der Treffer hat dann keine, auch wenn der Text eine nennt.
     */
    public function entfernen(Sichtung $sichtung): void
    {
        $sichtung->bewerbungsadresseSetzen(null, $this->clock->now());
        $this->entityManager->flush();
    }

    /**
     * Verwirft die eigene Angabe: Es gilt wieder die erkannte Adresse.
     */
    public function zuruecksetzen(Sichtung $sichtung): void
    {
        $sichtung->bewerbungsadresseZuruecksetzen();
        $this->entityManager->flush();
    }
}

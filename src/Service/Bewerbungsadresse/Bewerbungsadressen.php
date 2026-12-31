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
 * Bewerbungsadresse an Treffern (#299, Konzept § 4.12): die erkannte aus dem Anzeigentext, den der Jobsuchende sehen
 * darf (Stellenansicht, ADR 0007; gespeichert an der Anzeige, Bewerbungsadressenablage; nach den festen Regeln oder beim
 * Lesen durch die KI, #326, Textlesungsablage), nennt der keine, auch aus der
 * schon abgerufenen Originalanzeige der Firma (#300, Originalanzeigenablage), und seine eigene Angabe, die vorgeht,
 * verschlüsselt wie Ansprechpartner. Ob der Treffer dem Jobsuchenden gehört, prüft der Aufrufer.
 */
final readonly class Bewerbungsadressen
{
    public function __construct(
        private Bewerbungsadressenablage $ablage,
        private Originalanzeigenablage $originalanzeigen,
        private Textlesungsablage $textlesungen,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Nur aus dem Text und der Originalanzeige, die der Jobsuchende des Treffers sehen darf.
     */
    public function erkannt(Sichtung $sichtung): Adressergebnis
    {
        return $this->erkanntMit($sichtung, $this->originalanzeigen->fuerAnsicht($sichtung->getStellenansicht()));
    }

    public function amTreffer(Sichtung $sichtung): TrefferAdresse
    {
        $originalanzeige = $this->originalanzeigen->fuerAnsicht($sichtung->getStellenansicht());
        $erkannt = $this->erkanntMit($sichtung, $originalanzeige);
        $textlesung = $this->textlesungen->fuerAnsicht($sichtung->getStellenansicht())?->auswahl;
        if (null === $sichtung->getBewerbungsadresseGeaendertAm()) {
            return new TrefferAdresse($erkannt, null, false, originalanzeige: $originalanzeige, textlesung: $textlesung);
        }
        $verschluesselt = $sichtung->getBewerbungsadresse();
        if (null === $verschluesselt) {
            return new TrefferAdresse($erkannt, null, true, originalanzeige: $originalanzeige, textlesung: $textlesung);
        }
        try {
            return new TrefferAdresse($erkannt, $this->verschluesselung->entschluesseln($verschluesselt), true, originalanzeige: $originalanzeige, textlesung: $textlesung);
        } catch (ApiKeyNichtEntschluesselbar) {
            return new TrefferAdresse($erkannt, null, true, true, $originalanzeige, $textlesung);
        }
    }

    private function erkanntMit(Sichtung $sichtung, ?Originalanzeige $originalanzeige): Adressergebnis
    {
        $ansicht = $sichtung->getStellenansicht();
        $text = $this->ablage->fuerAnsicht($ansicht);
        // Was die KI beim Lesen des Texts gewählt hat oder dass die Anzeige Mail ausschließt (#326)
        $textlesung = $this->textlesungen->fuerAnsicht($ansicht);
        if (null !== $textlesung) {
            $text = $textlesung->auswahl->anwendenImText($text);
        }
        // F1: Solange die KI den Text liest, gilt aus der Originalanzeige nichts, auch wenn sie früher abgerufen wurde
        if (null === $originalanzeige || true === $textlesung?->auswahl->istOffen()) {
            return $text;
        }

        return $text->mitOriginalanzeige($originalanzeige->wirksameAdressen());
    }

    /**
     * Ob das Lesen des sichtbaren Anzeigentexts durch die KI aussteht (#326, F1): Ihre Antwort steht aus, oder sie hat
     * noch nicht begonnen, obwohl sie lesen wird (die festen Regeln nennen keine Bewerbungsadresse und kein Portal, die
     * Stelle ist ausgeschrieben). Bis dahin geht nichts an eine Adresse aus der Originalanzeige
     * (AutomatischeBewerbungVersand::bewerbungsadresse()).
     */
    public function textlesungStehtAus(Sichtung $sichtung): bool
    {
        $ansicht = $sichtung->getStellenansicht();
        $textlesung = $this->textlesungen->fuerAnsicht($ansicht);
        if (null !== $textlesung) {
            return $textlesung->auswahl->istOffen();
        }
        $text = $ansicht->getBeschreibung();
        if (!$this->textlesungen->istEingerichtet() || !$ansicht->istAusgeschrieben() || null === $text || '' === trim($text) || [] === $ansicht->getAnzeigen()) {
            return false;
        }
        $regeln = $this->ablage->fuerAnsicht($ansicht);

        return !$regeln->portalVerlangt && Adressstand::Bewerbungsadresse !== $regeln->stand();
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

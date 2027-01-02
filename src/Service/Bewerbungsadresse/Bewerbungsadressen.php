<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Bewerbungsadresse an Treffern (#299, Konzept § 4.12): die erkannte aus dem Anzeigentext, den der Jobsuchende sehen
 * darf (Stellenansicht, ADR 0007; gespeichert an der Anzeige, Bewerbungsadressenablage; nach den festen Regeln oder beim
 * Lesen durch die KI, #326, Textlesungsablage), nennt der keine, auch aus der
 * schon abgerufenen Originalanzeige der Firma (#300, Originalanzeigenablage), nennt auch die keine, von der Webseite der
 * Firma (#327, Webseitenablage), und seine eigene Angabe, die vorgeht,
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
        private BewertungRepository $bewertungen,
        private ?Webseitenablage $webseiten = null,
    ) {
    }

    /**
     * Nur aus dem Text und der Originalanzeige, die der Jobsuchende des Treffers sehen darf.
     */
    public function erkannt(Sichtung $sichtung): Adressergebnis
    {
        $ansicht = $sichtung->getStellenansicht();
        $regeln = $this->ablage->fuerAnsicht($ansicht);
        $textlesung = $this->textlesungen->fuerAnsicht($ansicht);

        return self::geltend($regeln, $textlesung, $this->textlesungen->stehtAus($ansicht, $textlesung, $regeln, $this->passt($sichtung)), $this->originalanzeigen->fuerAnsicht($ansicht)?->sichtbar(), $this->webseiten?->fuerAnsicht($ansicht)?->sichtbar());
    }

    public function amTreffer(Sichtung $sichtung): TrefferAdresse
    {
        $ansicht = $sichtung->getStellenansicht();
        $abruf = $this->originalanzeigen->fuerAnsicht($ansicht);
        // Solange nach einem weiteren Abruf die Auswahl der KI aussteht, bleibt das bisherige Ergebnis sichtbar (#366, Regel 6)
        $originalanzeige = $abruf?->sichtbar();
        $regeln = $this->ablage->fuerAnsicht($ansicht);
        $textlesung = $this->textlesungen->fuerAnsicht($ansicht);
        $stehtAus = $this->textlesungen->stehtAus($ansicht, $textlesung, $regeln, $this->passt($sichtung));
        $suche = $this->webseiten?->fuerAnsicht($ansicht);
        $webseite = $suche?->sichtbar();
        $erkannt = self::geltend($regeln, $textlesung, $stehtAus, $originalanzeige, $webseite);
        // Ob für den Treffer gerade gesucht werden kann: Sonst gilt ein liegengebliebener Wunsch nicht als laufend (#366)
        $suchbar = !$stehtAus && null === $sichtung->getBewerbungsadresseGeaendertAm() && null === $erkannt->bewerbungsadresse()
            && $ansicht->istAusgeschrieben() && $this->passt($sichtung);
        $wirdErneutGesucht = true === $suche?->istOffen() && null !== $suche->vorherige
            || true === $abruf?->wirdWiederholt() && ($abruf->auswahl->istOffen() || $suchbar)
            || true === $suche?->erneutGewuenscht && $suchbar;
        $gelesen = $textlesung?->adressauswahlNach($regeln);
        $erneutAm = self::erneutAm($suche, $abruf);
        $erneut = $suchbar && !$wirdErneutGesucht && self::erneutSuchenAbgeschlossen($suche, $abruf, $erkannt, $gelesen)
            && !Webseitensuche::amSelbenTag($erneutAm, $this->clock->now());
        $adresse = static fn (?string $eigene, bool $eigeneAngabe, bool $nichtEntschluesselbar = false): TrefferAdresse => new TrefferAdresse(
            $erkannt, $eigene, $eigeneAngabe, $nichtEntschluesselbar, $originalanzeige, $gelesen, $stehtAus, $webseite,
            $wirdErneutGesucht, $erneut, $erneutAm,
        );
        if (null === $sichtung->getBewerbungsadresseGeaendertAm()) {
            return $adresse(null, false);
        }
        $verschluesselt = $sichtung->getBewerbungsadresse();
        if (null === $verschluesselt) {
            return $adresse(null, true);
        }
        try {
            return $adresse($this->verschluesselung->entschluesseln($verschluesselt), true);
        } catch (ApiKeyNichtEntschluesselbar) {
            return $adresse(null, true, true);
        }
    }

    /**
     * Ob die Suche für „Erneut suchen“ abgeschlossen ist und keine Bewerbungsadresse ergab (#366, Regel 4; die Adresse
     * prüft der Aufrufer): Die Suche auf der Webseite der Firma ist abgeschlossen, oder sie lief nicht, weil Anzeige oder
     * Originalanzeige das Portal verlangen, und die Originalanzeige ist abgerufen; keine Auswahl der KI steht aus. Nie,
     * wenn die Anzeige Mail ausschließt (K5): Dann gäbe es nichts zu suchen.
     */
    private static function erneutSuchenAbgeschlossen(?Webseitensuche $suche, ?Originalanzeige $abruf, Adressergebnis $erkannt, ?Adressauswahl $gelesen): bool
    {
        if (true === $abruf?->auswahl->istOffen() || true === $gelesen?->mailAusgeschlossen) {
            return false;
        }
        if (null !== $suche) {
            return !$suche->istOffen();
        }

        return null !== $abruf && $erkannt->portalVerlangt;
    }

    /** Wann zuletzt „Erneut suchen“ gedrückt wurde, an der Suche auf der Webseite oder an der Originalanzeige */
    public static function erneutAm(?Webseitensuche $suche, ?Originalanzeige $abruf): ?\DateTimeImmutable
    {
        $tage = array_filter([$suche?->erneutAm, $abruf?->erneutAm]);

        return [] === $tage ? null : max($tage);
    }

    /**
     * Die erkannte Bewerbungsadresse, wie sie gilt (#299, #300, #326), die eine Stelle für Versand, Detailansicht, Seite
     * „Bewerbungen“, Tagesmail und Zählung: der Text nach den festen Regeln, darauf, was die KI beim Lesen gewählt hat
     * oder dass die Anzeige Mail ausschließt, und nennt der keine, die Originalanzeige der Firma. F1: Solange das Lesen
     * aussteht (Textlesungsablage::stehtAus()), gilt aus der Originalanzeige nichts, auch wenn sie früher abgerufen wurde.
     * Nennen Text und Originalanzeige keine Bewerbungsadresse und verlangt keiner das Portal (und schließt die Anzeige Mail
     * nicht aus), gilt die Adresse, die die KI auf der Webseite der Firma gewählt hat (#327, F1).
     */
    public static function geltend(Adressergebnis $regeln, ?Textlesung $textlesung, bool $textlesungStehtAus, ?Originalanzeige $originalanzeige, ?Webseitensuche $webseite = null): Adressergebnis
    {
        // Eine Lesung nur wegen der Ansprechpartner (#331) ändert nichts (Textlesung::adressauswahlNach())
        $text = $textlesung?->adressauswahlNach($regeln)?->anwendenImText($regeln) ?? $regeln;
        if ($textlesungStehtAus) {
            return $text;
        }
        $zusammen = null === $originalanzeige ? $text : $text->mitOriginalanzeige($originalanzeige->wirksameAdressen());

        return null === $webseite ? $zusammen : $zusammen->mitWebseite($webseite);
    }

    /**
     * Ob das Lesen des sichtbaren Anzeigentexts durch die KI aussteht (#326, F1; Textlesungsablage::stehtAus()). Bis
     * dahin gilt keine Adresse aus der Originalanzeige (geltend()).
     */
    public function textlesungStehtAus(Sichtung $sichtung): bool
    {
        $ansicht = $sichtung->getStellenansicht();

        return $this->textlesungen->stehtAus($ansicht, $this->textlesungen->fuerAnsicht($ansicht), $this->ablage->fuerAnsicht($ansicht), $this->passt($sichtung));
    }

    /**
     * Ob die KI für diesen Treffer liest (PassenderTreffer, mit dem Score der aktuellen Bewertung).
     */
    private function passt(Sichtung $sichtung): bool
    {
        $id = (int) $sichtung->getId();

        return PassenderTreffer::ist($sichtung, ($this->bewertungen->aktuelleVonSichtungen([$id])[$id] ?? null)?->getScore());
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

<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use App\Service\Ansprechpartner\AnsprechpartnerAusAnzeige;
use Psr\Log\LoggerInterface;

/**
 * Stößt für einen Treffer das Lesen des Anzeigentexts durch die KI an (#326, #331, Konzept § 4.12, § 4.11, F1, F9):
 * nach den festen Regeln und vor dem Abruf der Originalanzeige. Dieselbe Antwort nennt die Bewerbungsadresse und die
 * Ansprechpartner; die Personen werden danach Ansprechpartner des Treffers (AnsprechpartnerAusAnzeige).
 *
 * - **Für wen:** Ob der Treffer passt (PassenderTreffer) oder eine Bewerbung ist (Ansprechpartnerlauf), prüft der
 *   Aufrufer (Originalanzeigenabruf, im Lauf des automatischen Bewerbens und nach „Interessant“; Ansprechpartnerlauf).
 *   Für einen passenden Treffer liest die KI nur, solange die Stelle ausgeschrieben ist (E3); für eine Bewerbung
 *   (Sichtung::istBewerbung()) auch danach, auch abgeschlossen oder unter dem Mindest-Score (#331). Ohne Text nicht.
 * - **Auch nach den Regeln** (#331): Melden die festen Regeln schon eine Bewerbungsadresse oder das Portal, liest die KI
 *   trotzdem, wegen der Ansprechpartner; die Adresse der Regeln bleibt (Adressauswahl::anwendenImText()), und darauf
 *   wartet nichts (Textlesestand::NichtNoetig).
 * - **Je Anzeige einmal** (F5): Das Ergebnis steht an der Anzeige und gilt für jeden Treffer, der denselben Text sieht;
 *   ändert sich der Text, wird er neu gelesen. Ein Text, den die KI vor #331 nur nach der Adresse gelesen hat, wird
 *   einmal nachgelesen; seine Adresse bleibt (Textlesung::nachlesen()).
 * - **Höchstens 20 wartende je Konto:** Stehen für das Konto schon so viele Lesungen aus (etwa über das Claude-Abo),
 *   beginnt keine weitere; der Treffer wartet bis zu einem späteren Lauf.
 * - Wartet das Lesen, wird die Bewerbung schon vorbereitet, aber nicht verschickt: Ohne erkannte Adresse gibt es nichts
 *   zu verschicken. Wartet es nur wegen der Ansprechpartner, wartet weder Vorbereiten noch Versand (F13).
 *
 * Speichert an der Anzeige und legt Ansprechpartner an, flusht nicht.
 */
final readonly class Textlesungen
{
    /** Höchstens so viele Lesungen dürfen je Konto zugleich ausstehen */
    public const int HOECHSTENS_WARTEND = 20;

    public function __construct(
        private Textwahl $wahl,
        private Textlesungsablage $ablage,
        private OffeneAdressauswahlen $offene,
        private Bewerbungsadressenablage $regelablage,
        private AnsprechpartnerAusAnzeige $ansprechpartner,
        private LoggerInterface $logger,
    ) {
    }

    public function fuerTreffer(Sichtung $sichtung): Textlesestand
    {
        if (!$this->ablage->istEingerichtet()) {
            return Textlesestand::NichtNoetig;
        }
        $ansicht = $sichtung->getStellenansicht();
        $regeln = $this->regelablage->fuerAnsicht($ansicht);
        $bisher = $this->ablage->fuerAnsicht($ansicht);
        if (null !== $bisher && !$bisher->mussNachlesen()) {
            return $this->fertig($sichtung, $bisher, $regeln);
        }
        $text = $ansicht->getBeschreibung();
        // E3: für einen passenden Treffer nur, solange die Stelle ausgeschrieben ist; eine Bewerbung auch danach (#331)
        if ((!$ansicht->istAusgeschrieben() && !$sichtung->istBewerbung()) || null === $text || null === $this->wahl->anfrage($sichtung)) {
            return null === $bisher ? Textlesestand::NichtNoetig : self::stand($bisher, $regeln);
        }
        $anzeige = $this->ablage->anzeigeFuer($ansicht);
        if (null === $anzeige) {
            return Textlesestand::NichtNoetig;
        }
        if (\count($this->offene->imText($sichtung->getJobsuchender())) >= self::HOECHSTENS_WARTEND) {
            $this->logger->info('Lesen des Anzeigentexts für Sichtung {sichtung} zurückgestellt: schon {anzahl} wartende des Kontos.', ['sichtung' => $sichtung->getId(), 'anzahl' => self::HOECHSTENS_WARTEND]);

            return null !== $bisher ? self::stand($bisher, $regeln) : (self::nachRegeln($regeln) ? Textlesestand::NichtNoetig : Textlesestand::Aussteht);
        }
        $auswahl = $this->wahl->waehlen($sichtung);
        if (Auswahlstand::Regeln === $auswahl->stand) {
            return Textlesestand::NichtNoetig;
        }
        $textlesung = null === $bisher ? Textlesung::neu(Textlesungsablage::pruefsumme($text), $auswahl) : $bisher->nachlesen($auswahl);
        $this->ablage->speichern($anzeige, $textlesung);

        return $this->fertig($sichtung, $textlesung, $regeln);
    }

    /**
     * Übernimmt die Ansprechpartner, wenn der Text nach ihnen gelesen ist, und nennt den Stand.
     */
    private function fertig(Sichtung $sichtung, Textlesung $textlesung, Adressergebnis $regeln): Textlesestand
    {
        $personen = $textlesung->personen();
        if (null !== $personen) {
            $this->ansprechpartner->uebernehmen($sichtung, $personen);
        }

        return self::stand($textlesung, $regeln);
    }

    /**
     * Ob schon die festen Regeln entscheiden (Bewerbungsadresse oder Portal); dann liest die KI nur wegen der
     * Ansprechpartner.
     */
    private static function nachRegeln(Adressergebnis $regeln): bool
    {
        return $regeln->portalVerlangt || Adressstand::Bewerbungsadresse === $regeln->stand();
    }

    private static function stand(Textlesung $textlesung, Adressergebnis $regeln): Textlesestand
    {
        $auswahl = $textlesung->adressauswahlNach($regeln);

        return match (true) {
            null === $auswahl => Textlesestand::NichtNoetig,
            $auswahl->istOffen() => Textlesestand::Aussteht,
            Auswahlstand::Gewaehlt === $auswahl->stand && null !== $auswahl->adresse => Textlesestand::AdresseGefunden,
            Auswahlstand::Gewaehlt === $auswahl->stand && $auswahl->mailAusgeschlossen => Textlesestand::MailAusgeschlossen,
            Auswahlstand::Regeln === $auswahl->stand => Textlesestand::NichtNoetig,
            default => Textlesestand::KeineAdresse,
        };
    }
}

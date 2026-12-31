<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use Psr\Log\LoggerInterface;

/**
 * Stößt für einen passenden Treffer das Lesen des Anzeigentexts durch die KI an (#326, Konzept § 4.12, F1): nach den
 * festen Regeln und vor dem Abruf der Originalanzeige. Ob der Treffer passt (PassenderTreffer), prüft der Aufrufer
 * (Originalanzeigenabruf, im Lauf des automatischen Bewerbens und nach „Interessant“); dass die Stelle noch
 * ausgeschrieben ist (E3), prüft diese Klasse.
 *
 * - **Je Anzeige einmal** (F5): Das Ergebnis steht an der Anzeige und gilt für jeden Treffer, der denselben Text sieht;
 *   ändert sich der Text, wird er neu gelesen. Schon eingelesene passende Treffer holt so der Lauf alle 15 Minuten nach,
 *   in dessen Reihenfolge („Interessant“ zuerst, dann der höhere Score).
 * - **Höchstens 20 wartende je Konto:** Stehen für das Konto schon so viele Lesungen aus (etwa über das Claude-Abo),
 *   beginnt keine weitere; der Treffer wartet bis zu einem späteren Lauf.
 * - Wartet das Lesen, wird die Bewerbung schon vorbereitet, aber nicht verschickt: Ohne erkannte Adresse gibt es nichts
 *   zu verschicken.
 *
 * Speichert an der Anzeige, flusht nicht.
 */
final readonly class Textlesungen
{
    /** Höchstens so viele Lesungen dürfen je Konto zugleich ausstehen */
    public const int HOECHSTENS_WARTEND = 20;

    public function __construct(
        private Textwahl $wahl,
        private Textlesungsablage $ablage,
        private OffeneAdressauswahlen $offene,
        private LoggerInterface $logger,
    ) {
    }

    public function fuerTreffer(Sichtung $sichtung): Textlesestand
    {
        if (!$this->ablage->istEingerichtet()) {
            return Textlesestand::NichtNoetig;
        }
        $ansicht = $sichtung->getStellenansicht();
        $bisher = $this->ablage->fuerAnsicht($ansicht);
        if (null !== $bisher) {
            return self::stand($bisher->auswahl);
        }
        $text = $ansicht->getBeschreibung();
        // E3: nur solange die Stelle ausgeschrieben ist
        if (!$ansicht->istAusgeschrieben() || null === $text || null === $this->wahl->anfrage($sichtung)) {
            return Textlesestand::NichtNoetig;
        }
        $anzeige = $this->ablage->anzeigeFuer($ansicht);
        if (null === $anzeige) {
            return Textlesestand::NichtNoetig;
        }
        if (\count($this->offene->imText($sichtung->getJobsuchender())) >= self::HOECHSTENS_WARTEND) {
            $this->logger->info('Lesen des Anzeigentexts für Sichtung {sichtung} zurückgestellt: schon {anzahl} wartende des Kontos.', ['sichtung' => $sichtung->getId(), 'anzahl' => self::HOECHSTENS_WARTEND]);

            return Textlesestand::Aussteht;
        }
        $auswahl = $this->wahl->waehlen($sichtung);
        if (Auswahlstand::Regeln === $auswahl->stand) {
            return Textlesestand::NichtNoetig;
        }
        $this->ablage->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), $auswahl));

        return self::stand($auswahl);
    }

    private static function stand(Adressauswahl $auswahl): Textlesestand
    {
        return match (true) {
            $auswahl->istOffen() => Textlesestand::Aussteht,
            Auswahlstand::Gewaehlt === $auswahl->stand && null !== $auswahl->adresse => Textlesestand::AdresseGefunden,
            Auswahlstand::Gewaehlt === $auswahl->stand && $auswahl->mailAusgeschlossen => Textlesestand::MailAusgeschlossen,
            Auswahlstand::Regeln === $auswahl->stand => Textlesestand::NichtNoetig,
            default => Textlesestand::KeineAdresse,
        };
    }
}

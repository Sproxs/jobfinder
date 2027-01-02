<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\GanzeAnzeigeHerkunft;
use App\Entity\Sichtung;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewertung\NeuBewerten;
use App\Service\Sichtung\Sichten;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * „Ganze Anzeige einfügen“ (Konzept § 4.3 „Job-Alert-Mails“, #376): Kennt der Jobfinder zu einem Treffer nur kurze
 * Angaben aus einer Mail, vervollständigt der Jobsuchende sie mit dem Titel und dem Text der ganzen Anzeige, die er per
 * Link oder als Text geholt und bestätigt hat.
 *
 * - **Gespeichert** wird an der vorhandenen Anzeige aus der Mail (Festlegung 3): Der volle Titel ersetzt den gekürzten,
 *   der Text die kurzen Angaben, dazu Herkunft, Link und Datum. Firma und Kennung der Anzeige bleiben, sie bleibt an
 *   ihrer Stelle; es entsteht also keine zweite Stelle, auch nicht bei gekürztem Titel oder abweichendem Firmennamen.
 *   „Zuletzt gesehen“ bleibt, die Anzeige läuft weiter 30 Tage nach der letzten Mail ab.
 * - **Bewerbungsadressen** im neuen Text bestimmt die Ablage neu, wie bei jedem geänderten Text einer Anzeige.
 * - **Danach** wird die Stelle für diesen Jobsuchenden neu gesichtet [V7]: Ein Treffer bei „Neu“ kann dabei herausfallen
 *   (etwa über ein Ausschluss-Keyword im vollen Text), einer ab „Gemerkt“ oder ein manuell aufgenommener nicht
 *   (Sichtung::ergebnisUebernehmen()). Bleibt er Treffer, wird er einmal neu bewertet (TrefferNeuBewerten, zählt ins
 *   Tageslimit), sofern er sich bewerten lässt (NeuBewerten::sperrgrundFuer()).
 */
final readonly class GanzeAnzeigeEinfuegen
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Bewerbungsadressenablage $bewerbungsadressen,
        private Sichten $sichten,
        private NeuBewerten $neuBewerten,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Die Anzeige, die der Jobsuchende an diesem Treffer vervollständigen kann; null, wenn es nichts zu vervollständigen
     * gibt (dann fehlt das Angebot).
     */
    public function anzeigeAm(Sichtung $sichtung): ?Anzeige
    {
        if (!$sichtung->istTreffer()) {
            return null;
        }
        $anzeige = $sichtung->getStellenansicht()->anzeigeZumVervollstaendigen();

        return null !== $anzeige && $anzeige->gehoert($sichtung->getJobsuchender()) ? $anzeige : null;
    }

    /**
     * @param string  $titel        der bestätigte volle Titel
     * @param string  $beschreibung der bestätigte Text der Anzeige (Markdown)
     * @param ?string $link         Link zur ganzen Anzeige; null = keiner
     *
     * @throws \LogicException wenn es an dem Treffer nichts zu vervollständigen gibt
     */
    public function einfuegen(Sichtung $sichtung, string $titel, string $beschreibung, ?string $link): GanzeAnzeigeErgebnis
    {
        $anzeige = $this->anzeigeAm($sichtung) ?? throw new \LogicException('An diesem Treffer gibt es keine Anzeige aus einer Mail zu vervollständigen.');

        $anzeige->ganzeAnzeigeSetzen($titel, $beschreibung, GanzeAnzeigeHerkunft::Eingefuegt, $link, $this->uhr->now());
        $this->bewerbungsadressen->anAnzeige($anzeige, $beschreibung);
        $this->entityManager->flush();

        $sichtung = $this->sichten->stelleSichtenFuer($sichtung->getJobsuchender(), $anzeige->getStelle());
        if (!$sichtung->istTreffer()) {
            return GanzeAnzeigeErgebnis::herausgefallen($sichtung);
        }
        if (null !== $this->neuBewerten->sperrgrundFuer($sichtung)) {
            return GanzeAnzeigeErgebnis::ohneBewertung($sichtung);
        }
        $this->neuBewerten->treffer($sichtung);

        return GanzeAnzeigeErgebnis::neuBewertet($sichtung);
    }
}

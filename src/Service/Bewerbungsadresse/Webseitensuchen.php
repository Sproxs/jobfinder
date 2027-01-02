<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Sichtung;
use App\Entity\Stellenansicht;
use App\Entity\StellenOrt;
use App\Message\WebseiteAbrufen;
use App\Service\ClaudeAbo\AboAufgabeAnstossen;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sucht die Bewerbungsadresse auf der Webseite der Firma (#327, Konzept § 4.12), wenn weder die Anzeige noch die
 * Originalanzeige eine nennt (F1: als letzter Schritt nach festen Regeln, Lesen durch die KI und Originalanzeige):
 *
 * - **Wann** (E3, E4, F7): nur für passende Treffer (prüft der Aufrufer, Originalanzeigenabruf), solange die Stelle
 *   ausgeschrieben ist, ohne eigene Angabe des Jobsuchenden, ohne Bewerbungsadresse aus Text und Originalanzeige, nicht
 *   solange das Lesen des Texts oder die Auswahl in der Originalanzeige aussteht und nie, wenn die Anzeige Mail
 *   ausschließt oder das Portal verlangt.
 * - **Je Anzeige einmal** (F5): Das Ergebnis steht an der Anzeige und gilt für alle Treffer, die sie sehen dürfen. Schon
 *   eingelesene passende Treffer holt so der Lauf alle 15 Minuten nach. Höchstens 20 Suchen dürfen je Konto zugleich
 *   ausstehen.
 * - **Wiederholen** (#366), nur solange der Treffer keine Bewerbungsadresse hat: einmal nach dem Deployment, wenn die
 *   Suche vor #366 abgeschlossen war (Regel 1; mit den bekannten Links ohne neue Websuche, wenn eine Seite die Firma
 *   nannte, sonst neu gesucht; nie, wenn die robots.txt alle Seiten verbot), nach einem vorübergehenden Ausfall einer
 *   Seite dieselben Links nach etwa einer Stunde und nach einem Tag (K6), und nach „Erneut suchen“ mit neuer Websuche
 *   (Regel 4). Bis das neue Ergebnis da ist, bleibt das bisherige sichtbar (Regel 6).
 * - **Weg** (F6): über das Claude-Abo sucht die geplante Aufgabe die Webseite per Websuche (Abo-Auftrag, AboAuftraege);
 *   über den API-Key ohne Websuche, nur mit den Links und Mail-Domains aus der Anzeige, ebenso im Ersatz nach 4 Stunden.
 * - Stehen die Links fest, ruft der Worker die Seiten ab (WebseiteAbrufen, Webseitenabruf), und die KI wählt unter den
 *   Adressen dort (Webseitenwahl).
 *
 * Speichert an der Anzeige; fuerTreffer() flusht vor dem Anstoßen des Abrufs.
 */
final readonly class Webseitensuchen
{
    /** Höchstens so viele Suchen dürfen je Konto zugleich ausstehen */
    public const int HOECHSTENS_WARTEND = 20;

    /** Wartet ein Abruf so lange, stößt der nächste Lauf ihn erneut an (etwa nach einem Absturz des Workers) */
    public const int ABRUF_ERNEUT_NACH_STUNDEN = 1;

    public function __construct(
        private Webseitenablage $ablage,
        private Webseitenwahl $wahl,
        private Webseitenabruf $abruf,
        private OffeneAdressauswahlen $offene,
        private Bewerbungsadressen $adressen,
        private Bewerbungsadressenablage $textablage,
        private Originalanzeigenablage $originalanzeigen,
        private AboAufgabeAnstossen $aboAufgabe,
        private MessageBusInterface $bus,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Beginnt die Suche für einen passenden Treffer, wenn sie nötig ist; gibt die Suche an der Anzeige zurück (null =
     * nicht gesucht).
     */
    public function fuerTreffer(Sichtung $sichtung): ?Webseitensuche
    {
        if (!$this->ablage->istEingerichtet()) {
            return null;
        }
        $ansicht = $sichtung->getStellenansicht();
        $jetzt = $this->uhr->now();
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $bisher = $this->ablage->lesen($anzeige);
            if (null !== $bisher) {
                $this->abrufNachholen($anzeige, $bisher, $jetzt);

                return $this->wiederholen($sichtung, $anzeige, $bisher, $jetzt) ?? $bisher;
            }
        }
        if ($this->ablage->istGesucht($ansicht) || !$this->noetig($sichtung)) {
            return null;
        }
        $anzeige = $ansicht->getAnzeigen()[0] ?? null;
        if (null === $anzeige) {
            return null;
        }
        if (\count($this->offene->aufWebseite($sichtung->getJobsuchender())) >= self::HOECHSTENS_WARTEND) {
            $this->logger->info('Suche auf der Webseite der Firma für Sichtung {sichtung} zurückgestellt: schon {anzahl} wartende des Kontos.', ['sichtung' => $sichtung->getId(), 'anzahl' => self::HOECHSTENS_WARTEND]);

            return null;
        }
        $jobsuchender = $sichtung->getJobsuchender();
        if ($jobsuchender->wirksamAnschreibenUeber()->ueberAbo()) {
            $suche = Webseitensuche::sucheOffen((int) $sichtung->getId(), $jetzt);
            $this->ablage->speichern($anzeige, $suche);
            $this->entityManager->flush();
            $this->aboAufgabe->anstossen($jobsuchender);

            return $suche;
        }
        $suche = $this->ohneWebsuche($sichtung, $jetzt);
        $this->ablage->speichern($anzeige, $suche);
        $this->entityManager->flush();
        $this->abrufAnstossen($anzeige, $suche);

        return $suche;
    }

    /**
     * Ob für diesen Treffer auf der Webseite gesucht werden muss (ohne „passt“, das prüft der Aufrufer): Stelle
     * ausgeschrieben, keine eigene Angabe, keine Bewerbungsadresse aus Text und Originalanzeige, Mail nicht
     * ausgeschlossen und kein Portal verlangt, das Lesen des Texts und die Auswahl in der Originalanzeige stehen nicht
     * aus, und die Originalanzeige ist abgerufen oder es gibt keine.
     */
    public function noetig(Sichtung $sichtung): bool
    {
        if ($this->nichtMehrNoetig($sichtung) || $this->adressen->textlesungStehtAus($sichtung)) {
            return false;
        }
        $ansicht = $sichtung->getStellenansicht();
        $originalanzeige = $this->originalanzeigen->fuerAnsicht($ansicht);
        if (true === $originalanzeige?->auswahl->istOffen()) {
            return false;
        }

        return null !== $originalanzeige || $this->originalanzeigen->istAbgerufen($ansicht) || null === Originalanzeigenlink::fuer($ansicht);
    }

    /**
     * Ob für diesen Treffer nichts mehr zu suchen ist, unabhängig von gerade ausstehenden Schritten: Stelle nicht mehr
     * ausgeschrieben, eigene Angabe, eine Bewerbungsadresse aus Text, Originalanzeige oder Webseite, oder das Portal ist
     * verlangt (auch, wenn die Anzeige Mail ausschließt).
     */
    private function nichtMehrNoetig(Sichtung $sichtung): bool
    {
        if (!$sichtung->getStellenansicht()->istAusgeschrieben() || null !== $sichtung->getBewerbungsadresseGeaendertAm()) {
            return true;
        }
        $erkannt = $this->adressen->erkannt($sichtung);

        return null !== $erkannt->bewerbungsadresse() || $erkannt->portalVerlangt;
    }

    /**
     * Ob die Suche auf der Webseite der Firma vor #366 abgeschlossen war oder nicht nötig ist (#366, Regel 1): Nur dann
     * wird die Originalanzeige nach dem Deployment einmal wiederholt. Nicht, solange eine Suche aussteht, auch wenn sie
     * noch gar nicht begonnen hat (etwa wegen der Grenze von HOECHSTENS_WARTEND), und nicht, wenn sie erst nach dem
     * Deployment abgeschlossen wurde.
     */
    public function vorDemDeploymentAbgeschlossen(Sichtung $sichtung): bool
    {
        $ansicht = $sichtung->getStellenansicht();
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $suche = $this->ablage->lesen($anzeige);
            if (null !== $suche) {
                return $suche->einmalWiederholen && !$suche->istOffen();
            }
        }

        return !$this->ablage->istGesucht($ansicht) && !$this->noetig($sichtung);
    }

    /**
     * Die Suche ohne Websuche (API-Key, Ersatz; F6): die Links und Mail-Domains aus der Anzeige; ohne sie keine Seite.
     */
    public function ohneWebsuche(Sichtung $sichtung, \DateTimeImmutable $am, ?Webseitensuche $bisher = null): Webseitensuche
    {
        $ansicht = $sichtung->getStellenansicht();
        $links = Firmenwebseite::hinweise($ansicht, $this->textablage->fuerAnsicht($ansicht), Webseitenabruf::HOECHSTENS_LINKS);

        return $this->mitLinks((int) $sichtung->getId(), $links, false, $am, $bisher);
    }

    /**
     * @param list<string>    $links
     * @param ?Webseitensuche $bisher die offene Suche, deren Links jetzt feststehen; weitere Versuche, bisheriges Ergebnis
     *                                und „Erneut suchen“ bleiben (#366)
     */
    public function mitLinks(int $sichtungId, array $links, bool $mitWebsuche, \DateTimeImmutable $am, ?Webseitensuche $bisher = null): Webseitensuche
    {
        if (null !== $bisher) {
            return $bisher->mitLinks($sichtungId, $links, $mitWebsuche, $am);
        }

        return [] === $links ? Webseitensuche::keineSeite($mitWebsuche, $am) : Webseitensuche::abrufOffen($sichtungId, $am, $links, $mitWebsuche);
    }

    /**
     * „Erneut suchen“ (#366, Regel 4): merkt die neue Suche an der Anzeige vor, an der die bisherige steht; sie beginnt,
     * sobald die Originalanzeige noch einmal abgerufen ist (Originalanzeigenabruf::erneut() im Worker, F1). Lief noch keine
     * Suche auf der Webseite (etwa weil die Originalanzeige das Portal verlangt), steht der Wunsch an der Originalanzeige.
     * Je Anzeige einmal am Tag (erneutAm()). Ob der Treffer das darf (TrefferAdresse::$erneutSuchen), prüft der Aufrufer.
     * Flusht.
     */
    public function erneutVormerken(Sichtung $sichtung): bool
    {
        $jetzt = $this->uhr->now();
        $ansicht = $sichtung->getStellenansicht();
        if (Webseitensuche::amSelbenTag($this->erneutAm($ansicht), $jetzt)) {
            return false;
        }
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $bisher = $this->ablage->lesen($anzeige);
            if (null !== $bisher) {
                if (!$bisher->erneutMoeglichAm($jetzt)) {
                    return false;
                }
                $this->ablage->speichern($anzeige, $bisher->erneutGewuenschtAm($jetzt));
                $this->entityManager->flush();

                return true;
            }
        }
        $originalanzeige = $this->originalanzeigen->mitAnzeige($ansicht);
        if (null === $originalanzeige || $originalanzeige[1]->erneutGewuenscht || $originalanzeige[1]->auswahl->istOffen()) {
            return false;
        }
        $this->originalanzeigen->aktualisieren($originalanzeige[0], $originalanzeige[1]->erneutGewuenschtAm($jetzt));
        $this->entityManager->flush();

        return true;
    }

    /**
     * Wann für diese Stelle zuletzt „Erneut suchen“ gedrückt wurde, an der Suche auf der Webseite oder an der
     * Originalanzeige (#366, Regel 4: je Anzeige einmal am Tag).
     */
    private function erneutAm(Stellenansicht $ansicht): ?\DateTimeImmutable
    {
        return Bewerbungsadressen::erneutAm($this->ablage->fuerAnsicht($ansicht), $this->originalanzeigen->fuerAnsicht($ansicht));
    }

    /**
     * Der Wunsch nach „Erneut suchen“ entfällt an Suche und Originalanzeige, etwa weil der Treffer nicht mehr passt
     * (#366): Sonst hieße es dauerhaft „wird gerade erneut gesucht“, und der Knopf käme nicht zurück. Flusht.
     */
    public function erneutVerwerfen(Sichtung $sichtung): void
    {
        $ansicht = $sichtung->getStellenansicht();
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $suche = $this->ablage->lesen($anzeige);
            if (null !== $suche && $suche->erneutGewuenscht) {
                $this->ablage->speichern($anzeige, $suche->ohneErneutWunsch());
            }
        }
        $originalanzeige = $this->originalanzeigen->mitAnzeige($ansicht);
        if (null !== $originalanzeige && $originalanzeige[1]->erneutGewuenscht) {
            $this->originalanzeigen->aktualisieren($originalanzeige[0], $originalanzeige[1]->ohneErneutWunsch());
        }
        $this->entityManager->flush();
    }

    /**
     * Gibt den Abruf an den Worker, wenn er aussteht; erst nach dem Speichern aufrufen.
     */
    public function abrufAnstossen(Anzeige $anzeige, Webseitensuche $suche): void
    {
        $seit = $suche->auswahl->seit;
        if (Webseitenstand::AbrufOffen === $suche->stand && null !== $seit) {
            $this->bus->dispatch(new WebseiteAbrufen((int) $anzeige->getId(), $seit));
        }
    }

    /**
     * Ruft die Seiten ab (im Worker) und lässt die KI unter den Adressen wählen, über den Weg des Kontos des Treffers.
     * Nur, wenn der Abruf noch seit $seit wartet; übernommen wird das Ergebnis nur, wenn er danach noch genauso wartet.
     */
    public function abrufen(int $anzeigeId, \DateTimeImmutable $seit): void
    {
        $anzeige = $this->entityManager->find(Anzeige::class, $anzeigeId);
        $suche = null === $anzeige ? null : $this->ablage->lesen($anzeige);
        if (null === $anzeige || null === $suche || Webseitenstand::AbrufOffen !== $suche->stand || !self::wartetSeit($suche, $seit)) {
            return;
        }
        $stelle = $anzeige->getStelle();
        $abgerufen = $this->abruf->abrufen($suche, $stelle->getFirma(), array_map(static fn (StellenOrt $ort): string => $ort->getLabel(), $stelle->getOrte()), $stelle->getTitel());
        // War eine Seite vorübergehend nicht erreichbar, folgen bis zu zwei weitere Versuche (#366, K6)
        $abgerufen = $abgerufen->mitWiederholung($abgerufen->hatVoruebergehendenAusfall() && null !== $abgerufen->abgerufenAm
            ? $suche->wiederholung->nachAusfall($abgerufen->abgerufenAm)
            : $suche->wiederholung->ohneAusfall());
        $sichtung = $this->entityManager->find(Sichtung::class, (int) $suche->auswahl->sichtungId);
        if (null !== $suche->vorherige && $suche->vorherige->hatGeleseneSeite() && !$abgerufen->hatGeleseneSeite()) {
            // Die Wiederholung las keine Seite: Das bisherige Ergebnis bleibt, ohne Auswahl durch die KI (#366, Regel 6)
            $sichtung = null;
        } elseif (null !== $sichtung && !$this->offene->kannSuchen($sichtung, $anzeige)) {
            // Passt der Treffer nicht mehr (E3), wählt die KI nicht über sein Konto; wie ohne Treffer
            $sichtung = null;
        }
        $auswahl = null === $sichtung
            // Ohne (passenden) Treffer bleibt die Auswahl offen; ein passender Treffer eines anderen Kontos übernimmt sie
            ? ([] === $abgerufen->adressen->funde || $abgerufen->adressen->portalVerlangt ? Adressauswahl::regeln() : Adressauswahl::offen((int) $suche->auswahl->sichtungId, $this->uhr->now()))
            // Kamen die Links ohne Websuche (Ersatz nach 4 Stunden), geht auch die Auswahl gleich über den eigenen Key
            : $this->wahl->waehlen($sichtung, $abgerufen, ueberApiKey: !$suche->mitWebsuche);
        $this->gesperrt($anzeige, function () use ($anzeige, $seit, $abgerufen, $auswahl): void {
            $frisch = $this->ablage->lesen($anzeige);
            if (null !== $frisch && Webseitenstand::AbrufOffen === $frisch->stand && self::wartetSeit($frisch, $seit)) {
                $this->ablage->speichern($anzeige, $abgerufen->mitAuswahl($auswahl));
                $this->entityManager->flush();
            }
        });
    }

    /**
     * Wiederholt die abgeschlossene Suche, wenn der Treffer noch keine Bewerbungsadresse hat (noetig()) und eine
     * Wiederholung fällig ist (#366): nach „Erneut suchen“ mit neuer Websuche, nach einem vorübergehenden Ausfall mit
     * denselben Links, oder einmal nach dem Deployment (Regel 1, Regel 2: bekannte Links ohne neue Websuche, wenn eine
     * Seite die Firma nannte). Höchstens HOECHSTENS_WARTEND wartende je Konto, auch nach „Erneut suchen“ (F5, Regel 2);
     * dann bleibt der Wunsch stehen, und ein späterer Lauf beginnt die Suche. Ist nichts mehr zu suchen (nichtMehrNoetig()),
     * entfällt ein vorgemerktes „Erneut suchen“.
     *
     * @return ?Webseitensuche die neue Suche; null = nicht wiederholt
     */
    private function wiederholen(Sichtung $sichtung, Anzeige $anzeige, Webseitensuche $bisher, \DateTimeImmutable $jetzt): ?Webseitensuche
    {
        if ($bisher->istOffen()) {
            return null;
        }
        if (!$this->noetig($sichtung)) {
            if ($bisher->erneutGewuenscht && $this->nichtMehrNoetig($sichtung)) {
                $this->ablage->speichern($anzeige, $bisher->ohneErneutWunsch());
                $this->entityManager->flush();
            }

            return null;
        }
        $id = (int) $sichtung->getId();
        $neu = match (true) {
            $bisher->erneutGewuenscht => $this->neueSuche($sichtung, $jetzt)->wiederholtVon($bisher, new Abrufwiederholung()),
            $bisher->wiederholung->istFaelligAm($jetzt) && [] !== $bisher->links => Webseitensuche::abrufOffen($id, $jetzt, $bisher->links, $bisher->mitWebsuche)->wiederholtVon($bisher, $bisher->wiederholung->versucht()),
            !$bisher->einmalWiederholen || !$bisher->istWiederholbar() => null,
            [] !== $bisher->links && $bisher->firmaGenannt() => Webseitensuche::abrufOffen($id, $jetzt, $bisher->links, $bisher->mitWebsuche)->wiederholtVon($bisher, new Abrufwiederholung()),
            default => $this->neueSuche($sichtung, $jetzt)->wiederholtVon($bisher, new Abrufwiederholung()),
        };
        if (null === $neu) {
            return null;
        }
        if (\count($this->offene->aufWebseite($sichtung->getJobsuchender())) >= self::HOECHSTENS_WARTEND) {
            $this->logger->info('Wiederholung der Suche auf der Webseite der Firma für Sichtung {sichtung} zurückgestellt: schon {anzahl} wartende des Kontos.', ['sichtung' => $id, 'anzahl' => self::HOECHSTENS_WARTEND]);

            return null;
        }
        $this->ablage->speichern($anzeige, $neu);
        $this->entityManager->flush();
        if (Webseitenstand::SucheOffen === $neu->stand) {
            $this->aboAufgabe->anstossen($sichtung->getJobsuchender());
        } else {
            $this->abrufAnstossen($anzeige, $neu);
        }
        $this->logger->info('Suche auf der Webseite der Firma für Sichtung {sichtung} wiederholt.', ['sichtung' => $id]);

        return $neu;
    }

    /**
     * Eine neue Suche mit Websuche (Claude-Abo) oder, über den API-Key, nur mit den Hinweisen aus der Anzeige (F6).
     */
    private function neueSuche(Sichtung $sichtung, \DateTimeImmutable $jetzt): Webseitensuche
    {
        if ($sichtung->getJobsuchender()->wirksamAnschreibenUeber()->ueberAbo()) {
            return Webseitensuche::sucheOffen((int) $sichtung->getId(), $jetzt);
        }

        return $this->ohneWebsuche($sichtung, $jetzt);
    }

    /**
     * Ein Abruf, der seit einer Stunde wartet (etwa nach einem Absturz des Workers), wird erneut angestoßen.
     */
    private function abrufNachholen(Anzeige $anzeige, Webseitensuche $suche, \DateTimeImmutable $jetzt): void
    {
        $seit = $suche->auswahl->seit;
        if (Webseitenstand::AbrufOffen !== $suche->stand || null === $seit || null === $suche->auswahl->sichtungId
            || $seit > $jetzt->modify(\sprintf('-%d hours', self::ABRUF_ERNEUT_NACH_STUNDEN))) {
            return;
        }
        $neu = $suche->mitLinks($suche->auswahl->sichtungId, $suche->links, $suche->mitWebsuche, $jetzt);
        $this->ablage->speichern($anzeige, $neu);
        $this->entityManager->flush();
        $this->abrufAnstossen($anzeige, $neu);
    }

    private static function wartetSeit(Webseitensuche $suche, \DateTimeImmutable $seit): bool
    {
        return $suche->istOffen() && $suche->auswahl->seit?->format('YmdHis') === $seit->format('YmdHis');
    }

    /**
     * @param callable(): void $tun
     */
    private function gesperrt(Anzeige $anzeige, callable $tun): void
    {
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            $this->entityManager->refresh($anzeige, LockMode::PESSIMISTIC_WRITE);
            $tun();
            $verbindung->commit();
        } catch (\Throwable $e) {
            $verbindung->rollBack();

            throw $e;
        }
    }
}

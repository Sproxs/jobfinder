<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Sichtung;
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
 * - **Höchstens einmal je Anzeige** (F5): Das Ergebnis steht an der Anzeige und gilt für alle Treffer, die sie sehen
 *   dürfen. Schon eingelesene passende Treffer holt so der Lauf alle 15 Minuten nach. Höchstens 20 Suchen dürfen je Konto
 *   zugleich ausstehen.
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

                return $bisher;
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
        $ansicht = $sichtung->getStellenansicht();
        if (!$ansicht->istAusgeschrieben() || null !== $sichtung->getBewerbungsadresseGeaendertAm()) {
            return false;
        }
        $erkannt = $this->adressen->erkannt($sichtung);
        if (null !== $erkannt->bewerbungsadresse() || $erkannt->portalVerlangt || $this->adressen->textlesungStehtAus($sichtung)) {
            return false;
        }
        $originalanzeige = $this->originalanzeigen->fuerAnsicht($ansicht);
        if (true === $originalanzeige?->auswahl->istOffen()) {
            return false;
        }

        return null !== $originalanzeige || $this->originalanzeigen->istAbgerufen($ansicht) || null === Originalanzeigenlink::fuer($ansicht);
    }

    /**
     * Die Suche ohne Websuche (API-Key, Ersatz; F6): die Links und Mail-Domains aus der Anzeige; ohne sie keine Seite.
     */
    public function ohneWebsuche(Sichtung $sichtung, \DateTimeImmutable $am): Webseitensuche
    {
        $ansicht = $sichtung->getStellenansicht();
        $links = Firmenwebseite::hinweise($ansicht, $this->textablage->fuerAnsicht($ansicht), Webseitenabruf::HOECHSTENS_LINKS);

        return $this->mitLinks((int) $sichtung->getId(), $links, false, $am);
    }

    /**
     * @param list<string> $links
     */
    public function mitLinks(int $sichtungId, array $links, bool $mitWebsuche, \DateTimeImmutable $am): Webseitensuche
    {
        return [] === $links ? Webseitensuche::keineSeite($mitWebsuche, $am) : Webseitensuche::abrufOffen($sichtungId, $am, $links, $mitWebsuche);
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
        $sichtung = $this->entityManager->find(Sichtung::class, (int) $suche->auswahl->sichtungId);
        if (null !== $sichtung && !$this->offene->kannSuchen($sichtung, $anzeige)) {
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
     * Ein Abruf, der seit einer Stunde wartet (etwa nach einem Absturz des Workers), wird erneut angestoßen.
     */
    private function abrufNachholen(Anzeige $anzeige, Webseitensuche $suche, \DateTimeImmutable $jetzt): void
    {
        $seit = $suche->auswahl->seit;
        if (Webseitenstand::AbrufOffen !== $suche->stand || null === $seit || null === $suche->auswahl->sichtungId
            || $seit > $jetzt->modify(\sprintf('-%d hours', self::ABRUF_ERNEUT_NACH_STUNDEN))) {
            return;
        }
        $neu = Webseitensuche::abrufOffen($suche->auswahl->sichtungId, $jetzt, $suche->links, $suche->mitWebsuche);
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

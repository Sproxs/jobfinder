<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\AutomatischeBewerbungenFortsetzen;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\AutomatischeBewerbung\EinmaligeNeufassung;
use App\Service\Llm\Kalendertag;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Setzt Vorbereitungen automatischer Bewerbungen fort, die an einem früheren Kalendertag (Europe/Berlin) das Tageslimit
 * für Anschreiben angehalten hat (Konzept § 4.12, #302): je eine Message an den Worker, älteste zuerst. Reicht das
 * Tageslimit heute nicht für alle, hält der Rest wieder an und folgt am nächsten Tag; ohne Call, weil Llm das Limit vor
 * dem Call prüft. Konten, die nicht mehr freigegeben sind oder ruhen (Löschfrist, wartend), und gestoppte Bewerbungen
 * (#344) bleiben angehalten.
 *
 * Danach stößt er einmal die Bewerbungen neu an, deren Mailtext noch im alten Stil steht (EinmaligeNeufassung, #341);
 * so geschieht das nach dem Deployment von selbst, ohne Befehl auf dem Server.
 */
#[AsMessageHandler]
final readonly class AutomatischeBewerbungenFortsetzenMessageHandler
{
    public function __construct(
        private AutomatischeBewerbungRepository $bewerbungen,
        private Bewerbungsvorbereitung $vorbereitung,
        private EinmaligeNeufassung $neufassung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AutomatischeBewerbungenFortsetzen $nachricht): void
    {
        $jetzt = $this->uhr->now();
        $fortgesetzt = 0;
        foreach ($this->bewerbungen->vomTageslimitAngehaltenVor(Kalendertag::beginn($jetzt)) as $bewerbung) {
            $jobsuchender = $bewerbung->getSichtung()->getJobsuchender();
            if (!$jobsuchender->istAutomatischBewerbenFreigegeben() || $jobsuchender->ruht() || $bewerbung->getSichtung()->istBewerbungGestoppt()) {
                continue;
            }
            $bewerbung->fortsetzen($jetzt);
            $this->entityManager->flush();
            $this->vorbereitung->schicken($bewerbung);
            ++$fortgesetzt;
        }
        if ($fortgesetzt > 0) {
            $this->logger->info('{anzahl} automatische Bewerbungen nach dem Tageslimit fortgesetzt.', ['anzahl' => $fortgesetzt]);
        }
        $this->neufassung->anstossen();
    }
}

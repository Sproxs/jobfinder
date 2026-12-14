<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\FaelligeKontenLoeschen;
use App\Service\Konto\Kontoloeschung;
use App\Service\Konto\Zulassung;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class FaelligeKontenLoeschenMessageHandler
{
    public function __construct(
        private Kontoloeschung $loeschung,
        private Zulassung $zulassung,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(FaelligeKontenLoeschen $loeschen): void
    {
        $geloescht = $this->loeschung->faelligeLoeschen();

        // Nur die Zahl: Wer gelöscht ist, steht danach in keinem Log.
        $this->logger->info('Konten nach Ablauf der Löschfrist endgültig gelöscht: {anzahl}', ['anzahl' => $geloescht]);

        // Derselbe tägliche Task für wartende Konten (#198): erst die abgelaufenen löschen, dann an die bald
        // verfallenden erinnern.
        $wartendeGeloescht = $this->zulassung->fristAbgelaufeneLoeschen();
        $this->logger->info('Wartende Konten nach Ablauf der Zulassungsfrist endgültig gelöscht: {anzahl}', ['anzahl' => $wartendeGeloescht]);
        $erinnert = $this->zulassung->erinnern();
        $this->logger->info('Admins an bald verfallende wartende Konten erinnert: {anzahl}', ['anzahl' => $erinnert]);
    }
}

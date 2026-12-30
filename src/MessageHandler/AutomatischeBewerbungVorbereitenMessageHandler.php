<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Sichtung;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Bereitet die angestoßene automatische Bewerbung vor (Konzept § 4.12, #302). Nur, solange die Bewerbung genau diesen
 * Anstoß erwartet: Ist der Treffer weg, die Bewerbung fertig, gescheitert, vom Tageslimit angehalten oder inzwischen neu
 * angestoßen, endet die Message ohne Call.
 */
#[AsMessageHandler]
final readonly class AutomatischeBewerbungVorbereitenMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AutomatischeBewerbungRepository $bewerbungen,
        private Bewerbungsvorbereitung $vorbereitung,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AutomatischeBewerbungVorbereiten $nachricht): void
    {
        $this->verarbeiten($nachricht->sichtungId, $nachricht->angestossenAm);
    }

    /**
     * @param bool $ueberApiKey auch bei „Anschreiben schreiben über“ mit Abo über den API-Key (Ersatz, AboErsatz, #306)
     */
    public function verarbeiten(int $sichtungId, \DateTimeImmutable $angestossenAm, bool $ueberApiKey = false): void
    {
        $sichtung = $this->entityManager->find(Sichtung::class, $sichtungId);
        $bewerbung = null === $sichtung ? null : $this->bewerbungen->vonSichtung($sichtung);
        // Die Spalte speichert die Uhrzeit ohne Zeitzone; verglichen wird die Uhrzeit, wie sie gespeichert wurde
        if (null === $bewerbung
            || AutomatischeBewerbungZustand::WirdVorbereitet !== $bewerbung->getZustand()
            || null !== $bewerbung->getTageslimitErreichtAm()
            || null !== $bewerbung->getAboAuftragSeit()
            || $bewerbung->getAngestossenAm()->format('Y-m-d H:i:s') !== $angestossenAm->format('Y-m-d H:i:s')) {
            $this->logger->info('Automatische Bewerbung übersprungen: Sichtung {sichtung} erwartet diesen Anstoß nicht (mehr).', ['sichtung' => $sichtungId]);

            return;
        }

        $this->vorbereitung->weiter($bewerbung, $ueberApiKey);
    }
}

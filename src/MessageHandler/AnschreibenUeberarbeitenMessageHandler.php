<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\AnschreibenUeberarbeiten;
use App\Repository\AnschreibenRepository;
use App\Service\Anschreiben\Anschreibenentwurf;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Überarbeitet ein Anschreiben nach der Anweisung des Jobsuchenden (Konzept § 4.11, #216). Wie beim Entwurf nur, solange
 * das Anschreiben genau diese Anforderung erwartet; sonst endet die Message ohne Call. Ob ein Call stattfinden darf,
 * prüft Llm; geht er nicht, nennt das Anschreiben den Grund.
 */
#[AsMessageHandler]
final readonly class AnschreibenUeberarbeitenMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnschreibenRepository $anschreiben,
        private Anschreibenentwurf $entwurf,
        private ApiKeyVerschluesselung $verschluesselung,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AnschreibenUeberarbeiten $nachricht): void
    {
        $this->verarbeiten($nachricht->sichtungId, $nachricht->angefordertAm);
    }

    /**
     * @param bool $ueberApiKey auch bei „Anschreiben schreiben über“ mit Abo über den API-Key (Ersatz, AboErsatz, #306)
     */
    public function verarbeiten(int $sichtungId, \DateTimeImmutable $angefordertAmLaut, bool $ueberApiKey = false): void
    {
        $kontext = ['sichtung' => $sichtungId];
        $sichtung = $this->entityManager->find(Sichtung::class, $sichtungId);
        $anschreiben = null === $sichtung ? null : $this->anschreiben->vonSichtung($sichtung);
        $angefordertAm = $anschreiben?->getEntwurfAngefordertAm();
        // Vergleich der Uhrzeit, wie sie gespeichert wurde (siehe AnschreibenEntwerfenMessageHandler)
        // Wartet der Schritt schon auf das Claude-Abo, ändert eine wiederholte Zustellung nichts (#306)
        if (null === $anschreiben || null === $angefordertAm || null !== $anschreiben->getAboAuftragSeit() || $angefordertAm->format('Y-m-d H:i:s') !== $angefordertAmLaut->format('Y-m-d H:i:s')) {
            $this->logger->info('Anschreiben-Überarbeitung übersprungen: Sichtung {sichtung} erwartet sie nicht (mehr).', $kontext);

            return;
        }

        // Die Anweisung liegt verschlüsselt am Anschreiben, nicht in der Message (Entscheidung des PO vom 17.12.2026)
        $anweisungVerschluesselt = $anschreiben->getAnweisung();
        if (null === $anweisungVerschluesselt) {
            $anschreiben->entwurfGescheitert('Zu dieser Überarbeitung fehlt die Anweisung; der Text ist unverändert. Versuch es noch einmal.');
            $this->entityManager->flush();
            $this->logger->warning('Anschreiben-Überarbeitung für Sichtung {sichtung}: keine Anweisung am Anschreiben.', $kontext);

            return;
        }

        try {
            $anweisung = $this->verschluesselung->entschluesseln($anweisungVerschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            $anschreiben->entwurfGescheitert('Die Anweisung ließ sich nicht entschlüsseln; der Text ist unverändert. Versuch es noch einmal.');
            $this->entityManager->flush();
            $this->logger->warning('Anschreiben-Überarbeitung für Sichtung {sichtung}: Anweisung nicht entschlüsselbar.', $kontext);

            return;
        }

        if ($this->entwurf->ueberarbeiten($anschreiben, $anweisung, $ueberApiKey)) {
            $this->logger->info('Anschreiben für Sichtung {sichtung} überarbeitet.', $kontext);
        } elseif ($anschreiben->wartetAufAbo()) {
            $this->logger->info('Anschreiben-Überarbeitung für Sichtung {sichtung} wartet auf das Claude-Abo.', $kontext);
        } else {
            $this->logger->info('Anschreiben für Sichtung {sichtung} nicht überarbeitet: {grund}', $kontext + ['grund' => $anschreiben->getEntwurfFehler()]);
        }
    }
}

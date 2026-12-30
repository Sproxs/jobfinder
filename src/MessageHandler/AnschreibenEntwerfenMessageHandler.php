<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\AnschreibenEntwerfen;
use App\Repository\AnschreibenRepository;
use App\Service\Anschreiben\Anschreibenentwurf;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Schreibt den angeforderten Anschreiben-Entwurf (Konzept § 4.11, #215). Nur, solange das Anschreiben genau diese
 * Anforderung erwartet: Ist der Treffer weg, der Entwurf schon geschrieben oder gescheitert, inzwischen neu
 * angefordert oder durch Speichern von Hand verworfen, endet die Message ohne Call. Ob ein Call stattfinden darf
 * (eigener Key, Tageslimit, Löschfrist, wartendes Konto), prüft Llm; geht er nicht, nennt das Anschreiben den Grund.
 * Steht „Anschreiben schreiben über“ auf einem Abo-Wert, wartet der Entwurf stattdessen auf das Claude-Abo (#306).
 */
#[AsMessageHandler]
final readonly class AnschreibenEntwerfenMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnschreibenRepository $anschreiben,
        private Anschreibenentwurf $entwurf,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AnschreibenEntwerfen $nachricht): void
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
        // Die Spalte speichert die Uhrzeit ohne Zeitzone; deshalb vergleicht der Handler die Uhrzeit, wie sie gespeichert
        // wurde, nicht den Zeitpunkt
        // Wartet der Schritt schon auf das Claude-Abo, ändert eine wiederholte Zustellung nichts (#306)
        if (null === $anschreiben || null === $angefordertAm || null !== $anschreiben->getAboAuftragSeit() || $angefordertAm->format('Y-m-d H:i:s') !== $angefordertAmLaut->format('Y-m-d H:i:s')) {
            $this->logger->info('Anschreiben-Entwurf übersprungen: Sichtung {sichtung} erwartet diesen Entwurf nicht (mehr).', $kontext);

            return;
        }

        if ($this->entwurf->entwerfen($anschreiben, $ueberApiKey)) {
            $this->logger->info('Anschreiben für Sichtung {sichtung} entworfen.', $kontext);
        } elseif ($anschreiben->wartetAufAbo()) {
            $this->logger->info('Anschreiben-Entwurf für Sichtung {sichtung} wartet auf das Claude-Abo.', $kontext);
        } else {
            $this->logger->info('Anschreiben für Sichtung {sichtung} nicht entworfen: {grund}', $kontext + ['grund' => $anschreiben->getEntwurfFehler()]);
        }
    }
}

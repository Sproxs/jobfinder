<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Message\TagesmailSenden;
use App\Repository\JobsuchenderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Scheitert ein Durchlauf der Tagesmail endgültig (nach allen Wiederholungen, die Message geht in den
 * Failure-Transport), vermerkt das Konto den Zeitpunkt (`tagesmail_zuletzt_gescheitert_am`, #269). Die Statusseite
 * zählt damit die heute gescheiterten Tagesmails. Ein Versuch, der noch wiederholt wird, zählt nicht.
 *
 * Gezählt wird jeder endgültig gescheiterte Durchlauf, meist weil der Mailserver die Mail nicht annahm
 * (TagesmailNichtVerschickt), aber auch bei einem anderen Fehler: Auch dann ging keine Tagesmail raus.
 */
#[AsEventListener]
final readonly class TagesmailScheitern
{
    public function __construct(
        private JobsuchenderRepository $jobsuchende,
        private ManagerRegistry $doctrine,
        private ClockInterface $uhr,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $nachricht = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$nachricht instanceof TagesmailSenden) {
            return;
        }

        // Ein Datenbankfehler im Handler schließt den EntityManager; zum Vermerken braucht es einen neuen.
        $entityManager = $this->doctrine->getManager();
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $this->doctrine->resetManager();
        }

        $this->jobsuchende->tagesmailGescheitertVermerken($nachricht->jobsuchenderId, $this->uhr->now());
    }
}

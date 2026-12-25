<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Message\TagesmailSenden;
use App\Repository\JobsuchenderRepository;
use App\Service\Tagesmail\TagesmailVerschicktNichtVermerkt;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;

/**
 * Scheitert ein Durchlauf der Tagesmail endgültig (nach allen Wiederholungen, die Message geht in den
 * Failure-Transport), vermerkt das Konto den Zeitpunkt (`tagesmail_zuletzt_gescheitert_am`, #269). Die Statusseite
 * zählt damit die heute gescheiterten Tagesmails. Ein Versuch, der noch wiederholt wird, zählt nicht.
 *
 * Gezählt wird ein Durchlauf, dessen Mail im letzten Versuch nicht rausging: meist weil der Mailserver sie nicht annahm
 * (TagesmailNichtVerschickt), aber auch bei einem anderen Fehler vor dem Versand. Hat der Mailserver die Mail
 * angenommen und scheiterte erst das Vermerken (TagesmailVerschicktNichtVermerkt), zählt das Konto nicht.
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
        if ($event->willRetry() || !$nachricht instanceof TagesmailSenden || self::mailAngenommen($event->getThrowable())) {
            return;
        }

        // Ein Datenbankfehler im Handler schließt den EntityManager; zum Vermerken und für die nächsten Messages des
        // Workers braucht es einen neuen.
        $entityManager = $this->doctrine->getManager();
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $this->doctrine->resetManager();
        }

        $this->jobsuchende->tagesmailGescheitertVermerken($nachricht->jobsuchenderId, $this->uhr->now());
    }

    private static function mailAngenommen(\Throwable $fehler): bool
    {
        for ($aktuell = $fehler; null !== $aktuell; $aktuell = $aktuell->getPrevious()) {
            if ($aktuell instanceof TagesmailVerschicktNichtVermerkt) {
                return true;
            }
            if ($aktuell instanceof WrappedExceptionsInterface) {
                foreach ($aktuell->getWrappedExceptions() as $eingepackt) {
                    if (self::mailAngenommen($eingepackt)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}

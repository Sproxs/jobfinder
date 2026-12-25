<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Message\TagesmailSenden;
use App\Repository\JobsuchenderRepository;
use App\Service\Tagesmail\TagesmailOhneMailNichtVermerkt;
use App\Service\Tagesmail\TagesmailVerschicktNichtVermerkt;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;

/**
 * Scheitert ein Durchlauf der Tagesmail endgültig (nach allen Wiederholungen, die Message geht in den
 * Failure-Transport), hält das Konto fest, was die Statusseite zählen soll (#269). Ein Versuch, der noch wiederholt
 * wird, zählt nicht. Entscheidend ist der letzte Versuch:
 *
 * - Ging die Mail nicht raus, meist weil der Mailserver sie nicht annahm (TagesmailNichtVerschickt), aber auch bei
 *   einem anderen Fehler vor dem Versand, vermerkt das Konto den Zeitpunkt als gescheitert
 *   (`tagesmail_zuletzt_gescheitert_am`).
 * - Hat der Mailserver die Mail angenommen und scheiterte erst das Vermerken (TagesmailVerschicktNichtVermerkt), ging
 *   die Mail raus: Das Konto vermerkt den Zeitpunkt als letzte Tagesmail (`letzte_tagesmail_am`) und zählt als
 *   verschickt.
 * - Hatte der Durchlauf nichts zu melden und scheiterte nur das Vermerken (TagesmailOhneMailNichtVermerkt), war keine
 *   Mail fällig: Das Konto zählt weder als verschickt noch als gescheitert.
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
        $fehler = $event->getThrowable();
        if (null !== self::finden($fehler, TagesmailOhneMailNichtVermerkt::class)) {
            return;
        }

        // Ein Datenbankfehler im Handler schließt den EntityManager; zum Vermerken und für die nächsten Messages des
        // Workers braucht es einen neuen.
        $entityManager = $this->doctrine->getManager();
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $this->doctrine->resetManager();
        }

        if (null !== self::finden($fehler, TagesmailVerschicktNichtVermerkt::class)) {
            $this->jobsuchende->tagesmailVerschicktVermerken($nachricht->jobsuchenderId, $this->uhr->now());

            return;
        }
        $this->jobsuchende->tagesmailGescheitertVermerken($nachricht->jobsuchenderId, $this->uhr->now());
    }

    /**
     * Sucht die Ausnahme der Klasse in der Kette der vorherigen und in eingepackten Ausnahmen (der Messenger packt den
     * Fehler des Handlers in eine HandlerFailedException).
     *
     * @template T of \Throwable
     *
     * @param class-string<T> $klasse
     *
     * @return T|null
     */
    private static function finden(\Throwable $fehler, string $klasse): ?\Throwable
    {
        for ($aktuell = $fehler; null !== $aktuell; $aktuell = $aktuell->getPrevious()) {
            if ($aktuell instanceof $klasse) {
                return $aktuell;
            }
            if ($aktuell instanceof WrappedExceptionsInterface) {
                foreach ($aktuell->getWrappedExceptions() as $eingepackt) {
                    $gefunden = self::finden($eingepackt, $klasse);
                    if (null !== $gefunden) {
                        return $gefunden;
                    }
                }
            }
        }

        return null;
    }
}

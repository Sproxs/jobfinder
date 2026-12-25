<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Message\TagesmailAngenommenStamp;
use App\Message\TagesmailSenden;
use App\Repository\JobsuchenderRepository;
use App\Service\Tagesmail\TagesmailOhneMailNichtVermerkt;
use App\Service\Tagesmail\TagesmailVerschicktNichtVermerkt;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;

/**
 * Scheitert ein Durchlauf der Tagesmail endgültig (nach allen Wiederholungen, die Message geht in den
 * Failure-Transport), hält das Konto fest, was die Statusseite zählen soll (#269). Ein Versuch, der noch wiederholt
 * wird, zählt nicht.
 *
 * - Hat der Mailserver die Mail in irgendeinem Versuch angenommen und scheiterte erst das Vermerken
 *   (TagesmailVerschicktNichtVermerkt), ging die Mail raus. annahmeFesthalten() stempelt das an die Message
 *   (TagesmailAngenommenStamp), bevor Symfony sie zur Wiederholung neu einstellt; so gilt das auch, wenn ein späterer
 *   Versuch an etwas anderem scheitert (abgelehnte Mail, Datenbankstörung). Das Konto vermerkt dann den Zeitpunkt der
 *   Annahme als letzte Tagesmail (`letzte_tagesmail_am`) und zählt als verschickt.
 * - Hatte der Durchlauf nichts zu melden und scheiterte nur das Vermerken (TagesmailOhneMailNichtVermerkt), war keine
 *   Mail fällig: Das Konto zählt weder als verschickt noch als gescheitert.
 * - Sonst ging die Mail nicht raus, meist weil der Mailserver sie nicht annahm (TagesmailNichtVerschickt), aber auch
 *   bei einem anderen Fehler vor dem Versand: Das Konto vermerkt den Zeitpunkt als gescheitert
 *   (`tagesmail_zuletzt_gescheitert_am`).
 *
 * Scheitert das Vermerken selbst, wird das nur geloggt: Die übrigen Listener (Failure-Transport) laufen weiter, und der
 * Worker bricht nicht ab.
 */
final readonly class TagesmailScheitern
{
    public function __construct(
        private JobsuchenderRepository $jobsuchende,
        private ManagerRegistry $doctrine,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Vor SendFailedMessageForRetryListener (Priorität 100), damit der Stempel mit der Wiederholung und in den
     * Failure-Transport reist. Ohne Datenbank, kann also nicht an ihr scheitern.
     */
    #[AsEventListener(priority: 200)]
    public function annahmeFesthalten(WorkerMessageFailedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        if (!$envelope->getMessage() instanceof TagesmailSenden || null !== $envelope->last(TagesmailAngenommenStamp::class)) {
            return;
        }
        $angenommen = self::finden($event->getThrowable(), TagesmailVerschicktNichtVermerkt::class);
        if (null !== $angenommen) {
            $event->addStamps(new TagesmailAngenommenStamp($angenommen->angenommenAm));
        }
    }

    /**
     * Nach SendFailedMessageForRetryListener (dort entscheidet sich willRetry()) und vor
     * SendFailedMessageToFailureTransportListener (Priorität -100).
     */
    #[AsEventListener(priority: 0)]
    public function scheiternVermerken(WorkerMessageFailedEvent $event): void
    {
        $nachricht = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$nachricht instanceof TagesmailSenden) {
            return;
        }

        try {
            $this->vermerken($nachricht->jobsuchenderId, $event->getEnvelope()->last(TagesmailAngenommenStamp::class), $event->getThrowable());
        } catch (\Throwable $fehler) {
            $this->logger->error('Das Ergebnis der Tagesmail für Konto {konto} ließ sich nicht vermerken; die Statusseite zählt es nicht.', [
                'konto' => $nachricht->jobsuchenderId,
                'exception' => $fehler,
            ]);
        }
    }

    private function vermerken(int $jobsuchenderId, ?TagesmailAngenommenStamp $angenommen, \Throwable $fehler): void
    {
        if (null === $angenommen && null !== self::finden($fehler, TagesmailOhneMailNichtVermerkt::class)) {
            return;
        }

        // Ein Datenbankfehler im Handler schließt den EntityManager; zum Vermerken und für die nächsten Messages des
        // Workers braucht es einen neuen.
        $entityManager = $this->doctrine->getManager();
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $this->doctrine->resetManager();
        }

        if (null !== $angenommen) {
            $this->jobsuchende->tagesmailVerschicktVermerken($jobsuchenderId, $angenommen->am);

            return;
        }
        $this->jobsuchende->tagesmailGescheitertVermerken($jobsuchenderId, $this->uhr->now());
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

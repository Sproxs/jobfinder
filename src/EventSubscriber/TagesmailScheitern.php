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
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;

/**
 * Scheitert ein Durchlauf der Tagesmail endgültig (nach allen Wiederholungen, die Message geht in den
 * Failure-Transport), hält das Konto fest, was die Statusseite zählen soll (#269). Ein Versuch, der noch wiederholt
 * wird, zählt nicht.
 *
 * - Hat der Mailserver die Mail in irgendeinem Versuch angenommen und scheiterte erst das Vermerken
 *   (TagesmailVerschicktNichtVermerkt), ging die Mail raus. Frühere Versuche stehen in den ErrorDetailsStamps, die
 *   Symfony (AddErrorDetailsStampListener, Priorität 200) bei jedem Fehlschlag anhängt und die mit den Wiederholungen
 *   und in den Failure-Transport reisen; der Code der Ausnahme trägt den Zeitpunkt der Annahme. So gilt das auch, wenn
 *   ein späterer Versuch an etwas anderem scheitert (abgelehnte Mail, Datenbankstörung), und die gespeicherte Message
 *   enthält keine eigene Klasse, die eine ältere Version nach einem Rollback nicht lesen könnte (Konzept § 4.10). Das
 *   Konto vermerkt dann den Zeitpunkt der ersten Annahme als letzte Tagesmail (`letzte_tagesmail_am`) und zählt als
 *   verschickt.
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
     * Nach SendFailedMessageForRetryListener (dort entscheidet sich willRetry()) und vor
     * SendFailedMessageToFailureTransportListener (Priorität -100), also auch nach AddErrorDetailsStampListener
     * (Priorität 200).
     */
    #[AsEventListener(priority: 0)]
    public function scheiternVermerken(WorkerMessageFailedEvent $event): void
    {
        $nachricht = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$nachricht instanceof TagesmailSenden) {
            return;
        }

        try {
            $this->vermerken($nachricht->jobsuchenderId, $this->angenommenAm($event->getEnvelope(), $event->getThrowable()), $event->getThrowable());
        } catch (\Throwable $fehler) {
            $this->logger->error('Das Ergebnis der Tagesmail für Konto {konto} ließ sich nicht vermerken; die Statusseite zählt es nicht.', [
                'konto' => $nachricht->jobsuchenderId,
                'exception' => $fehler,
            ]);
        }
    }

    private function vermerken(int $jobsuchenderId, ?\DateTimeImmutable $angenommen, \Throwable $fehler): void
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
            $this->jobsuchende->tagesmailVerschicktVermerken($jobsuchenderId, $angenommen);

            return;
        }
        $this->jobsuchende->tagesmailGescheitertVermerken($jobsuchenderId, $this->uhr->now());
    }

    /**
     * Wann der Mailserver die Mail im ersten Versuch angenommen hat, der danach am Vermerken scheiterte, oder null, wenn
     * er sie in keinem Versuch angenommen hat. Der laufende Versuch steht im Fehler, die früheren in den
     * ErrorDetailsStamps (dort nur als Klassenname und Code, auf die Sekunde genau).
     */
    private function angenommenAm(Envelope $envelope, \Throwable $fehler): ?\DateTimeImmutable
    {
        $zeitpunkte = [];
        $aktuell = self::finden($fehler, TagesmailVerschicktNichtVermerkt::class);
        if (null !== $aktuell) {
            $zeitpunkte[] = $aktuell->angenommenAm;
        }
        $zeitzone = $this->uhr->now()->getTimezone();
        foreach ($envelope->all(ErrorDetailsStamp::class) as $details) {
            for ($ausnahme = $details->getFlattenException(); null !== $ausnahme; $ausnahme = $ausnahme->getPrevious()) {
                if (TagesmailVerschicktNichtVermerkt::class === $ausnahme->getClass() && is_numeric($ausnahme->getCode())) {
                    $zeitpunkte[] = (new \DateTimeImmutable('@'.(int) $ausnahme->getCode()))->setTimezone($zeitzone);
                }
            }
        }

        return [] === $zeitpunkte ? null : min($zeitpunkte);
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

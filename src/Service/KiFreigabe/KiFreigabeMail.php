<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFunktion;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Mails zur KI-Freigabe (ADR 0008): erteilt (mit den erteilten Funktionen und ihren Daten, #287, und dem Link zur
 * Zustimmung in den Einstellungen, nach einer Anfrage ohne Zustimmungsschritt) und beendet (allgemein für alle Funktionen,
 * weil die ganze Freigabe endet, #287). Sie enthalten kein Token und keinen Key und gehen deshalb wie gewohnt über den
 * Mailer und den Worker.
 *
 * Der Link beginnt mit `DEFAULT_URI`, nicht mit dem Host der Anfrage (wie bei den übrigen Mails).
 */
final readonly class KiFreigabeMail
{
    public function __construct(
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'MAILER_ABSENDER')]
        private string $absender,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
    ) {
    }

    /**
     * @param list<KiFunktion> $funktionen die erteilten Funktionen; die Mail nennt nur diese und ihre Daten (#287)
     * @param bool             $angefragt  der Jobsuchende hatte angefragt (#197): Die Freigabe wirkt sofort, ohne
     *                                     Zustimmungsschritt
     * @param list<KiFunktion> $wartend    nach einer Anfrage: Funktionen, die trotzdem auf Zustimmung warten (#288)
     */
    public function erteilt(Jobsuchender $jobsuchender, int $tageslimit, array $funktionen, bool $angefragt = false, int $tageslimitAnschreiben = KiFreigabe::STANDARD_TAGESLIMIT_ANSCHREIBEN, array $wartend = []): void
    {
        $this->mailer->send(
            (new TemplatedEmail())
                ->from(Address::create($this->absender))
                ->to($jobsuchender->getEmail())
                ->subject('Jobfinder: KI über den Betreiber freigegeben')
                ->textTemplate('emails/ki_freigabe_erteilt.txt.twig')
                ->context([
                    'link' => $this->link(),
                    'tageslimit' => $tageslimit,
                    'tageslimit_anschreiben' => $tageslimitAnschreiben,
                    'funktionen' => $funktionen,
                    'angefragt' => $angefragt,
                    'wartend' => $wartend,
                ]),
        );
    }

    public function beendet(Jobsuchender $jobsuchender): void
    {
        $this->mailer->send(
            (new TemplatedEmail())
                ->from(Address::create($this->absender))
                ->to($jobsuchender->getEmail())
                ->subject('Jobfinder: KI über den Betreiber beendet')
                ->textTemplate('emails/ki_freigabe_beendet.txt.twig')
                ->context([
                    'link' => $this->link(),
                ]),
        );
    }

    private function link(): string
    {
        return rtrim($this->basisAdresse, '/').$this->urlGenerator->generate('einstellungen', ['_fragment' => 'ki-freigabe']);
    }
}

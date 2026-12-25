<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Jobsuchender;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;

/**
 * Die Tagesmail an die Adresse des Kontos (Konzept § 4.8, #259): HTML und Textfassung mit demselben Inhalt, ohne
 * Bilder, nachgeladene Inhalte und Tracking. Der Betreff nennt nur die Zahl der neuen Treffer, keine Firmen oder
 * Titel.
 *
 * Verschickt wird sofort über den Mail-Transport (`MAILER_DSN`) statt über den Mailer: Der legte die Mail als
 * `SendEmailMessage` in den Transport `async` und damit in die Datenbank (wie Bestaetigungsmail).
 */
final readonly class Tagesmail
{
    public function __construct(
        private TransportInterface $versand,
        #[Autowire(env: 'MAILER_ABSENDER')]
        private string $absender,
    ) {
    }

    public function senden(Jobsuchender $jobsuchender, Tagesmailinhalt $inhalt): void
    {
        $this->versand->send($this->email($jobsuchender, $inhalt));
    }

    public function email(Jobsuchender $jobsuchender, Tagesmailinhalt $inhalt): TemplatedEmail
    {
        $betreff = self::betreff($inhalt->anzahl());

        return (new TemplatedEmail())
            ->from(Address::create($this->absender))
            ->to($jobsuchender->getEmail())
            ->subject($betreff)
            ->htmlTemplate('emails/tagesmail.html.twig')
            ->textTemplate('emails/tagesmail.txt.twig')
            ->context([
                'betreff' => $betreff,
                'inhalt' => $inhalt,
            ]);
    }

    public static function betreff(int $anzahl): string
    {
        return 1 === $anzahl ? 'Jobfinder: 1 neuer Treffer' : \sprintf('Jobfinder: %d neue Treffer', $anzahl);
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Mail mit dem Bestätigungslink (Konzept § 4.1). Der Mailer reicht sie als Message an den Worker weiter
 * (`SendEmailMessage` → Transport `async`), der sie über `MAILER_DSN` verschickt.
 *
 * Der Link beginnt mit `DEFAULT_URI` aus der Konfiguration, nicht mit dem Host der Anfrage: So kann niemand
 * über einen gefälschten Host-Header einen Link auf eine fremde Seite in die Mail bringen.
 */
final readonly class Bestaetigungsmail
{
    public function __construct(
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        /* Absender aller Mails, z. B. `Jobfinder <jobfinder@example.org>` */
        #[Autowire(env: 'MAILER_ABSENDER')]
        private string $absender,
        /* Adresse, unter der der Jobfinder erreichbar ist, z. B. `https://jobfinder.example.org` */
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
    ) {
    }

    public function senden(Jobsuchender $jobsuchender, string $token, \DateTimeImmutable $gueltigBis): void
    {
        $link = rtrim($this->basisAdresse, '/').$this->urlGenerator->generate('registrieren_bestaetigen', ['token' => $token]);

        $this->mailer->send(
            (new TemplatedEmail())
                ->from(Address::create($this->absender))
                ->to($jobsuchender->getEmail())
                ->subject('Jobfinder: Bitte E-Mail-Adresse bestätigen')
                ->textTemplate('emails/bestaetigung.txt.twig')
                ->context([
                    'link' => $link,
                    'gueltig_stunden' => Bestaetigung::GUELTIG_STUNDEN,
                    'gueltig_bis' => $gueltigBis,
                ]),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Mail zum Löschantrag mit dem Datum der endgültigen Löschung und dem Link „Löschung abbrechen“ (Konzept § 4.1).
 * Läuft im Worker (`LoeschmailSenden`) und verschickt die Mail dort sofort über den Mail-Transport selbst statt über
 * den Mailer, aus demselben Grund wie die Bestätigungsmail: Der Mailer legte die fertige Mail samt Token in den
 * Transport `async` und damit in die Datenbank.
 *
 * Der Link beginnt mit `DEFAULT_URI` aus der Konfiguration, nicht mit dem Host der Anfrage: So kann niemand
 * über einen gefälschten Host-Header einen Link auf eine fremde Seite in die Mail bringen.
 */
final readonly class Loeschmail
{
    public function __construct(
        private TransportInterface $versand,
        private UrlGeneratorInterface $urlGenerator,
        /* Absender aller Mails, z. B. `Jobfinder <jobfinder@example.org>` */
        #[Autowire(env: 'MAILER_ABSENDER')]
        private string $absender,
        /* Adresse, unter der der Jobfinder erreichbar ist, z. B. `https://jobfinder.example.org` */
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
    ) {
    }

    public function senden(Jobsuchender $jobsuchender, string $token, \DateTimeImmutable $loeschtermin): void
    {
        $link = rtrim($this->basisAdresse, '/').$this->urlGenerator->generate('konto_loeschung_abbrechen', ['token' => $token]);

        $this->versand->send(
            (new TemplatedEmail())
                ->from(Address::create($this->absender))
                ->to($jobsuchender->getEmail())
                ->subject('Jobfinder: Dein Konto wird gelöscht')
                ->textTemplate('emails/konto_loeschung.txt.twig')
                ->context([
                    'link' => $link,
                    'loeschtermin' => $loeschtermin,
                    'tage' => Jobsuchender::LOESCHFRIST_TAGE,
                ]),
        );
    }
}

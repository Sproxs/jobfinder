<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Jobsuchender;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Mit einem Konto in der Löschfrist kann sich niemand anmelden (Konzept § 4.1, ADR 0007 E5).
 *
 * Läuft vor der Passwortprüfung von Symfony (Priorität 0), aber nach Drosselung und CSRF-Prüfung. Den Hinweis auf
 * die Mail gibt es nur nach richtigem Passwort, sonst denselben Fehler wie bei falschen Zugangsdaten: So verrät die
 * Anmeldung niemandem ohne Passwort, dass es das Konto gibt und es gerade gelöscht wird (vom PO am 11.12.2026
 * entschieden).
 */
#[AsEventListener(event: CheckPassportEvent::class, priority: 10)]
final readonly class KontoInLoeschfristListener
{
    public function __construct(
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    public function __invoke(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        $zugangsdaten = $passport->getBadge(PasswordCredentials::class);
        if (!$zugangsdaten instanceof PasswordCredentials || $zugangsdaten->isResolved()) {
            return;
        }

        $jobsuchender = $passport->getUser();
        if (!$jobsuchender instanceof Jobsuchender) {
            return;
        }
        $loeschtermin = $jobsuchender->getLoeschtermin();
        if (null === $loeschtermin) {
            return;
        }

        if (!$this->passwordHasher->isPasswordValid($jobsuchender, $zugangsdaten->getPassword())) {
            throw new BadCredentialsException('The presented password is invalid.');
        }

        throw new KontoInLoeschfrist($loeschtermin);
    }
}

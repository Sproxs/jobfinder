<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Jobsuchender;
use App\Service\Konto\Bestaetigung;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Mit einem unbestätigten Konto kann sich niemand anmelden (Konzept § 4.1, ADR 0007 E2).
 *
 * Läuft vor der Passwortprüfung von Symfony (Priorität 0), aber nach Drosselung und CSRF-Prüfung. Das Konto hat
 * bis zum Klick kein eigenes Passwort; „richtig“ ist das Passwort des neuesten gültigen Bestätigungslinks. Nur
 * damit gibt es den Hinweis auf das unbestätigte Konto, sonst denselben Fehler wie bei falschen Zugangsdaten,
 * damit die Anmeldung niemandem ohne Passwort verrät, dass es das Konto gibt (B3).
 */
#[AsEventListener(event: CheckPassportEvent::class, priority: 10)]
final readonly class UnbestaetigtesKontoListener
{
    /** Session-Eintrag mit der ID des unbestätigten Kontos, für das „Mail erneut senden“ erlaubt ist */
    public const string SESSION_KONTO = 'bestaetigung_erneut_senden_konto';

    public function __construct(
        private Bestaetigung $bestaetigung,
        private RequestStack $requestStack,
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
        if (!$jobsuchender instanceof Jobsuchender || $jobsuchender->istBestaetigt()) {
            return;
        }

        if (!$this->bestaetigung->passwortPasst($jobsuchender, $zugangsdaten->getPassword())) {
            throw new BadCredentialsException('The presented password is invalid.');
        }

        // Wer das Passwort kennt, darf sich die Mail erneut senden lassen (BestaetigungController).
        $this->requestStack->getSession()->set(self::SESSION_KONTO, $jobsuchender->getId());

        throw new KontoUnbestaetigt();
    }
}

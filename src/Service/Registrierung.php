<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Einstellung;
use App\Entity\Jobsuchender;
use App\Repository\EinstellungRepository;
use App\Repository\JobsuchenderRepository;
use App\Service\Konto\Bestaetigung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Registrierung neuer Jobsuchender und der Admin-Schalter „Registrierung offen/zu“
 * (Konzept § 4.1).
 *
 * Der erste registrierte Jobsuchende wird Admin und gilt ohne Bestätigungsmail als bestätigt, danach schließt
 * sich die Registrierung. Jedes weitere Konto ist erst nach dem Klick auf den Bestätigungslink aktiv (ADR 0007).
 * Fehlt die Einstellung noch, ist die Registrierung offen, damit sich der erste Nutzer
 * überhaupt registrieren kann. Ist ein Setup-Token konfiguriert, verlangt die erste
 * Registrierung dieses Token; ab dem zweiten Nutzer spielt es keine Rolle mehr.
 */
final readonly class Registrierung
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private JobsuchenderRepository $jobsuchenderRepository,
        private EinstellungRepository $einstellungRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
        private SetupToken $setupToken,
        private Bestaetigung $bestaetigung,
    ) {
    }

    public function istOffen(): bool
    {
        return '0' !== $this->einstellungRepository->wert(Einstellung::REGISTRIERUNG_OFFEN);
    }

    public function oeffnen(): void
    {
        $this->einstellungRepository->setzen(Einstellung::REGISTRIERUNG_OFFEN, '1');
        $this->entityManager->flush();
    }

    public function schliessen(): void
    {
        $this->einstellungRepository->setzen(Einstellung::REGISTRIERUNG_OFFEN, '0');
        $this->entityManager->flush();
    }

    /**
     * Ob die Registrierung jetzt das Setup-Token verlangt: Es ist konfiguriert und es gibt
     * noch keinen Jobsuchenden.
     */
    public function verlangtSetupToken(): bool
    {
        return $this->setupToken->istGesetzt() && 0 === $this->jobsuchenderRepository->count();
    }

    /**
     * Registriert die Adresse. Das Passwort muss vorher gegen PasswortRegeln geprüft sein.
     *
     * - Erstes Konto der Instanz: Admin, sofort bestätigt (ohne Mail), die Registrierung schließt sich.
     * - Neue Adresse: unbestätigtes Konto ohne Passwort und eine Bestätigungsmail; das Passwort gilt erst mit
     *   dem Klick auf den Link.
     * - Unbestätigte Adresse: neue Bestätigungsmail mit dem Passwort dieser Registrierung, ältere Links gelten
     *   nicht mehr; `registriert_am` bleibt.
     * - Bestätigte Adresse: nichts ändert sich, keine Mail. Der Aufrufer antwortet wie bei einer neuen Adresse.
     *
     * @throws RegistrierungGeschlossen
     * @throws SetupTokenFalsch
     */
    public function registrieren(string $email, string $klartextPasswort, ?string $setupToken = null): RegistrierungErgebnis
    {
        return $this->entityManager->wrapInTransaction(function () use ($email, $klartextPasswort, $setupToken): RegistrierungErgebnis {
            // Sperre bis zum Ende der Transaktion: Zwei gleichzeitige erste Registrierungen
            // dürfen nicht beide Admin werden, und ein Schließen der Registrierung gilt sofort.
            $this->entityManager->getConnection()->executeStatement('LOCK TABLE jobsuchender IN SHARE ROW EXCLUSIVE MODE');

            if (!$this->istOffen()) {
                throw new RegistrierungGeschlossen();
            }

            $istErster = 0 === $this->jobsuchenderRepository->count();

            if ($istErster && $this->setupToken->istGesetzt() && !$this->setupToken->passt($setupToken)) {
                throw new SetupTokenFalsch();
            }

            $vorhanden = $this->jobsuchenderRepository->findeMitEmail($email);
            $jobsuchender = $vorhanden ?? new Jobsuchender($email, $this->clock->now());
            // Auch bei einer bestätigten Adresse gehasht, damit die Antwortzeit nicht verrät, dass es das Konto gibt.
            $passwortHash = $this->passwordHasher->hashPassword($jobsuchender, $klartextPasswort);

            if ($jobsuchender->istBestaetigt()) {
                return new RegistrierungErgebnis($jobsuchender, erstesKonto: false, mailVerschickt: false);
            }

            if (null === $vorhanden) {
                $this->entityManager->persist($jobsuchender);
            }

            if ($istErster) {
                $jobsuchender->setPasswort($passwortHash);
                $jobsuchender->bestaetigen($this->clock->now());
                $jobsuchender->zulassen($this->clock->now());
                $jobsuchender->setIstAdmin(true);
                $this->einstellungRepository->setzen(Einstellung::REGISTRIERUNG_OFFEN, '0');

                return new RegistrierungErgebnis($jobsuchender, erstesKonto: true, mailVerschickt: false);
            }

            $this->bestaetigung->linkAusstellen($jobsuchender, $passwortHash);

            return new RegistrierungErgebnis($jobsuchender, erstesKonto: false, mailVerschickt: true);
        });
    }
}

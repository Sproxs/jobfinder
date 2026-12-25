<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Jobsuchender;
use App\Repository\JobsuchenderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Der Link „Tagesmail abbestellen“ aus der Tagesmail (#262, Konzept § 4.8): ohne Anmeldung, signiert, für genau ein
 * Konto, und er kann nur die Tagesmail ausschalten.
 *
 * Das Token ist `<ID des Kontos>.<Signatur>`, die Signatur ein HMAC-SHA256 über Zweck und ID mit dem Symfony-Secret
 * (`APP_SECRET`), base64url ohne Auffüllung. Gespeichert wird nichts und es läuft nicht ab: Der Link wirkt auch in
 * älteren Mails und beliebig oft. Ein neues `APP_SECRET` macht alle bisherigen Links ungültig. Ist das Konto gelöscht,
 * verhält sich der Link wie ein ungültiger; Konto-IDs werden nicht wiederverwendet (Sequenz).
 */
final readonly class TagesmailAbbestellung
{
    /** Zweck in der Signatur, damit sie nicht für einen anderen Link mit demselben Secret taugt */
    private const string ZWECK = 'tagesmail-abbestellen';

    /** Form des Tokens; alles andere ist ungültig */
    private const string MUSTER = '~^([1-9][0-9]{0,17})\.([A-Za-z0-9_-]{43})$~';

    public function __construct(
        private JobsuchenderRepository $jobsuchende,
        private EntityManagerInterface $entityManager,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire(env: 'DEFAULT_URI')]
        private string $basisAdresse,
        #[Autowire(param: 'kernel.secret')]
        #[\SensitiveParameter]
        private string $secret,
    ) {
    }

    /**
     * Der Link für die Mail, beginnt mit `DEFAULT_URI`.
     */
    public function link(Jobsuchender $jobsuchender): string
    {
        return rtrim($this->basisAdresse, '/').$this->urlGenerator->generate('tagesmail_abbestellen', [
            'token' => $this->token((int) $jobsuchender->getId()),
        ]);
    }

    /**
     * Ob der Link gilt: richtige Signatur und das Konto gibt es noch.
     */
    public function istGueltig(string $token): bool
    {
        return null !== $this->konto($token);
    }

    /**
     * Schaltet die Tagesmail des Kontos aus, auch wenn sie schon aus ist.
     *
     * @return bool false, wenn der Link nicht gilt; dann ändert sich nichts
     */
    public function abbestellen(string $token): bool
    {
        $jobsuchender = $this->konto($token);
        if (null === $jobsuchender) {
            return false;
        }

        $jobsuchender->tagesmailAusschalten();
        $this->entityManager->flush();

        return true;
    }

    private function konto(string $token): ?Jobsuchender
    {
        if (1 !== preg_match(self::MUSTER, $token, $teile)) {
            return null;
        }

        $id = (int) $teile[1];
        if (!hash_equals($this->signatur($id), $teile[2])) {
            return null;
        }

        return $this->jobsuchende->find($id);
    }

    private function token(int $id): string
    {
        return $id.'.'.$this->signatur($id);
    }

    private function signatur(int $id): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', self::ZWECK.':'.$id, $this->secret, true)), '+/', '-_'), '=');
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Repository\KontoLinkRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Bestätigung eines Kontos über den Link aus der Bestätigungsmail (Konzept § 4.1, ADR 0007 E2 und B3).
 *
 * Der Link trägt ein zufälliges Token, von dem nur der Hash gespeichert ist, gilt 48 Stunden und ist einmal
 * nutzbar. Er trägt außerdem das Passwort der Registrierung als Hash: Es gilt erst mit dem Klick. Jeder neue Link
 * macht ältere ungültig.
 */
final readonly class Bestaetigung
{
    public const int GUELTIG_STUNDEN = 48;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private KontoLinkRepository $links,
        private Bestaetigungsmail $mail,
        private PasswordHasherFactoryInterface $hasherFactory,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Stellt einem unbestätigten Konto einen neuen Bestätigungslink aus und schickt ihn per Mail. Ältere Links
     * des Kontos gelten danach nicht mehr. Der Aufrufer speichert (flush).
     *
     * @param string $passwortHash Hash des Passworts, das mit dem Klick auf diesen Link gilt
     */
    public function linkAusstellen(Jobsuchender $jobsuchender, string $passwortHash): void
    {
        if ($jobsuchender->istBestaetigt()) {
            throw new \LogicException('Ein bestätigtes Konto braucht keinen Bestätigungslink.');
        }

        $jetzt = $this->clock->now();
        $gueltigBis = $jetzt->modify(\sprintf('+%d hours', self::GUELTIG_STUNDEN));
        // 32 zufällige Bytes, als base64url 43 Zeichen
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        // Ein gerade erst angelegtes Konto hat noch keine ID und keine älteren Links.
        if (null !== $jobsuchender->getId()) {
            $this->links->loeschen($jobsuchender, KontoLinkZweck::Bestaetigen);
        }
        $this->entityManager->persist(new KontoLink(
            $jobsuchender,
            KontoLinkZweck::Bestaetigen,
            KontoLink::hashFuer($token),
            $jetzt,
            $gueltigBis,
            $passwortHash,
        ));

        $this->mail->senden($jobsuchender, $token, $gueltigBis);
    }

    /**
     * Löst das Token aus einem Bestätigungslink ein: Das Konto ist danach bestätigt, und es gilt das Passwort der
     * Registrierung, zu der der Link gehört.
     *
     * @return bool false, wenn es den Link nicht gibt, er abgelaufen, schon eingelöst oder durch einen neueren
     *              ersetzt ist
     */
    public function einloesen(string $token): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($token): bool {
            $link = $this->links->findeMitToken($token, KontoLinkZweck::Bestaetigen);
            if (null === $link) {
                return false;
            }
            // Zwei gleichzeitige Klicks lösen den Link nur einmal ein.
            $this->entityManager->lock($link, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($link);

            $jetzt = $this->clock->now();
            $jobsuchender = $link->getJobsuchender();
            $passwortHash = $link->getPasswortHash();
            if (!$link->istGueltig($jetzt) || null === $passwortHash || $jobsuchender->istBestaetigt()) {
                return false;
            }

            $jobsuchender->setPasswort($passwortHash);
            $jobsuchender->bestaetigen($jetzt);
            $link->einloesen($jetzt);

            return true;
        });
    }

    /**
     * Ob das Passwort zum unbestätigten Konto passt: „Richtig“ ist das Passwort des neuesten gültigen
     * Bestätigungslinks (vom PO am 11.12.2026 entschieden, Konzept § 4.1).
     */
    public function passwortPasst(Jobsuchender $jobsuchender, string $klartextPasswort): bool
    {
        $hash = $this->neuesterGueltigerLink($jobsuchender)?->getPasswortHash();
        if (null === $hash || '' === $klartextPasswort) {
            return false;
        }

        return $this->hasherFactory->getPasswordHasher($jobsuchender)->verify($hash, $klartextPasswort);
    }

    /**
     * „Mail erneut senden“: ersetzt den neuesten gültigen Bestätigungslink durch einen neuen mit demselben
     * Passwort-Hash und schickt ihn per Mail.
     *
     * @return bool false, wenn das Konto schon bestätigt ist oder keinen gültigen Link mehr hat
     */
    public function erneutSenden(Jobsuchender $jobsuchender): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($jobsuchender): bool {
            $hash = $this->neuesterGueltigerLink($jobsuchender)?->getPasswortHash();
            if (null === $hash) {
                return false;
            }

            $this->linkAusstellen($jobsuchender, $hash);

            return true;
        });
    }

    private function neuesterGueltigerLink(Jobsuchender $jobsuchender): ?KontoLink
    {
        if ($jobsuchender->istBestaetigt()) {
            return null;
        }

        return $this->links->neuesterGueltiger($jobsuchender, KontoLinkZweck::Bestaetigen, $this->clock->now());
    }
}

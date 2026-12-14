<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Message\BestaetigungsmailSenden;
use App\Repository\KontoLinkRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Bestätigung eines Kontos über den Link aus der Bestätigungsmail (Konzept § 4.1, ADR 0007 E2 und B3).
 *
 * Der Link trägt ein zufälliges Token, von dem nur der Hash gespeichert ist, gilt 48 Stunden und ist einmal
 * nutzbar. Er trägt außerdem das Passwort der Registrierung als Hash: Es gilt erst mit dem Klick. Jeder neue Link
 * macht ältere ungültig. Der Abruf des Links allein bestätigt nichts (istEinloesbar); „Klick“ ist der Knopf auf der
 * Seite, die der Link zeigt (einloesen).
 *
 * Das Token entsteht erst im Worker, unmittelbar vor dem Versand der Mail (mailVerschicken): Die Message dorthin
 * trägt nur die ID des Links. So steht das Token nirgends in der Datenbank, auch nicht in `messenger_messages`.
 */
final readonly class Bestaetigung
{
    public const int GUELTIG_STUNDEN = 48;

    /**
     * @param \Closure(): Zulassung $zulassung erst beim Einlösen geladen: Die Anmeldung braucht diesen Service
     *                                         (UnbestaetigtesKontoListener), die Zulassung samt Mailversand nicht
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private KontoLinkRepository $links,
        private Bestaetigungsmail $mail,
        #[AutowireServiceClosure(Zulassung::class)]
        private \Closure $zulassung,
        private MessageBusInterface $bus,
        private PasswordHasherFactoryInterface $hasherFactory,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Stellt einem unbestätigten Konto einen neuen Bestätigungslink aus und beauftragt den Worker, ihn per Mail
     * zu schicken. Ältere Links des Kontos gelten danach nicht mehr. Speichert selbst (flush), weil die Message
     * die ID des Links braucht; läuft der Aufrufer in einer Transaktion, gehören Link und Message dazu.
     *
     * @param string $passwortHash Hash des Passworts, das mit dem Klick auf diesen Link gilt
     */
    public function linkAusstellen(Jobsuchender $jobsuchender, string $passwortHash): void
    {
        if ($jobsuchender->istBestaetigt()) {
            throw new \LogicException('Ein bestätigtes Konto braucht keinen Bestätigungslink.');
        }

        $jetzt = $this->clock->now();

        // Ein gerade erst angelegtes Konto hat noch keine ID und keine älteren Links.
        if (null !== $jobsuchender->getId()) {
            $this->links->loeschen($jobsuchender, KontoLinkZweck::Bestaetigen);
        }
        // Platzhalter: der Hash eines Tokens, das sofort verworfen wird. Bis der Worker das Token der Mail erzeugt,
        // lässt sich der Link deshalb mit nichts einlösen.
        $link = new KontoLink(
            $jobsuchender,
            KontoLinkZweck::Bestaetigen,
            KontoLink::hashFuer(self::neuesToken()),
            $jetzt,
            $jetzt->modify(\sprintf('+%d hours', self::GUELTIG_STUNDEN)),
            $passwortHash,
        );
        $this->entityManager->persist($link);
        $this->entityManager->flush();

        $this->bus->dispatch(new BestaetigungsmailSenden($link->getId() ?? throw new \LogicException('Der Link hat nach dem Speichern keine ID.')));
    }

    /**
     * Läuft im Worker: erzeugt das Token des Links, speichert dessen Hash und verschickt die Mail mit dem Link.
     * Gilt der Link nicht mehr (ersetzt, eingelöst, abgelaufen, Konto schon bestätigt), geht keine Mail raus.
     *
     * Scheitert der Versand, wiederholt der Worker die Message; jeder Versuch erzeugt ein neues Token, es gilt
     * immer nur das zuletzt erzeugte.
     */
    public function mailVerschicken(int $kontoLinkId): void
    {
        $token = self::neuesToken();

        $link = $this->entityManager->wrapInTransaction(function () use ($kontoLinkId, $token): ?KontoLink {
            $link = $this->links->findeUndSperre($kontoLinkId);
            if (null === $link
                || !$link->istGueltig($this->clock->now())
                || $link->getJobsuchender()->istBestaetigt()
            ) {
                return null;
            }
            $link->tokenErsetzen(KontoLink::hashFuer($token));

            return $link;
        });
        if (null === $link) {
            return;
        }

        $this->mail->senden($link->getJobsuchender(), $token, $link->getGueltigBis());
    }

    /**
     * 32 zufällige Bytes, als base64url 43 Zeichen.
     */
    private static function neuesToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Ob sich das Token aus einem Bestätigungslink jetzt einlösen ließe. Prüft nur und ändert nichts: Das ist der
     * Abruf des Links aus der Mail, den auch der Link-Scanner eines Postfachs macht (vom PO am 12.12.2026
     * entschieden, Konzept § 4.1). Eingelöst wird erst mit dem Knopf auf der Seite (einloesen).
     */
    public function istEinloesbar(string $token): bool
    {
        $link = $this->links->findeMitToken($token, KontoLinkZweck::Bestaetigen);

        return null !== $link && $this->giltNoch($link);
    }

    private function giltNoch(KontoLink $link): bool
    {
        return $link->istGueltig($this->clock->now())
            && null !== $link->getPasswortHash()
            && !$link->getJobsuchender()->istBestaetigt();
    }

    /**
     * Löst das Token aus einem Bestätigungslink ein: Das Konto ist danach bestätigt, und es gilt das Passwort der
     * Registrierung, zu der der Link gehört. Mit Pflicht zur Zulassung wartet es danach auf einen Admin, sonst ist es
     * zugelassen (Zulassung::nachBestaetigung).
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
            if (null === $passwortHash || !$this->giltNoch($link)) {
                return false;
            }

            $jobsuchender->setPasswort($passwortHash);
            $jobsuchender->bestaetigen($jetzt);
            $link->einloesen($jetzt);
            // Je nach Admin-Schalter zugelassen oder wartend (#198)
            ($this->zulassung)()->nachBestaetigung($jobsuchender);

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

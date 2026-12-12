<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Message\PasswortMailSenden;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * „Passwort vergessen?“: neues Passwort über einen Link aus einer Mail (Konzept § 4.1, ADR 0007 E3).
 *
 * Der Link trägt ein zufälliges Token, von dem nur der Hash gespeichert ist, gilt 1 Stunde und ist einmal nutzbar.
 * Jeder neue Link macht ältere ungültig. Der Abruf des Links allein ändert nichts (istEinloesbar); eingelöst wird
 * er erst mit dem neuen Passwort (einloesen).
 *
 * Wie beim Bestätigungslink entsteht das Token erst im Worker, unmittelbar vor dem Versand der Mail
 * (mailVerschicken): Die Message dorthin trägt nur die ID des Links. So steht das Token nirgends in der Datenbank,
 * auch nicht in `messenger_messages`.
 *
 * Bestehende Sitzungen des Kontos enden mit dem neuen Passwort von selbst: Die Sitzung trägt einen Hash des
 * Passwort-Hashes (Jobsuchender::__serialize), und Symfony meldet bei der nächsten Anfrage ab, wenn er nicht mehr
 * zum Konto passt.
 */
final readonly class PasswortZuruecksetzung
{
    public const int GUELTIG_STUNDEN = 1;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private JobsuchenderRepository $jobsuchende,
        private KontoLinkRepository $links,
        private PasswortMail $mail,
        private MessageBusInterface $bus,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Stellt dem bestätigten Konto mit dieser Adresse einen neuen Link aus und beauftragt den Worker, ihn per Mail
     * zu schicken; ältere Links des Kontos gelten danach nicht mehr. Gibt es kein solches Konto, passiert nichts.
     * Der Aufrufer erfährt den Unterschied nicht.
     *
     * Ein unbestätigtes Konto bekommt keinen Link: Es hat noch kein Passwort, und ein Link zum Zurücksetzen
     * bestätigte die Adresse nicht (dafür gibt es die Bestätigungsmail und „Mail erneut senden“).
     */
    public function anfragen(string $email): void
    {
        $jobsuchender = $this->jobsuchende->findeMitEmail($email);
        if (null === $jobsuchender || !$jobsuchender->istBestaetigt()) {
            return;
        }

        $this->entityManager->wrapInTransaction(function () use ($jobsuchender): void {
            $jetzt = $this->clock->now();

            $this->links->loeschen($jobsuchender, KontoLinkZweck::PasswortZuruecksetzen);
            // Platzhalter: der Hash eines Tokens, das sofort verworfen wird. Bis der Worker das Token der Mail
            // erzeugt, lässt sich der Link deshalb mit nichts einlösen.
            $link = new KontoLink(
                $jobsuchender,
                KontoLinkZweck::PasswortZuruecksetzen,
                KontoLink::hashFuer(self::neuesToken()),
                $jetzt,
                $jetzt->modify(\sprintf('+%d hours', self::GUELTIG_STUNDEN)),
            );
            $this->entityManager->persist($link);
            $this->entityManager->flush();

            $this->bus->dispatch(new PasswortMailSenden($link->getId() ?? throw new \LogicException('Der Link hat nach dem Speichern keine ID.')));
        });
    }

    /**
     * Läuft im Worker: erzeugt das Token des Links, speichert dessen Hash und verschickt die Mail mit dem Link.
     * Gilt der Link nicht mehr (ersetzt, eingelöst, abgelaufen), geht keine Mail raus.
     *
     * Scheitert der Versand, wiederholt der Worker die Message; jeder Versuch erzeugt ein neues Token, es gilt
     * immer nur das zuletzt erzeugte.
     */
    public function mailVerschicken(int $kontoLinkId): void
    {
        $token = self::neuesToken();

        $link = $this->entityManager->wrapInTransaction(function () use ($kontoLinkId, $token): ?KontoLink {
            $link = $this->links->findeUndSperre($kontoLinkId);
            if (null === $link || !$this->giltNoch($link)) {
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
     * Ob sich das Token aus einem Link jetzt einlösen ließe. Prüft nur und ändert nichts: Das ist der Abruf des
     * Links aus der Mail, den auch der Link-Scanner eines Postfachs macht.
     */
    public function istEinloesbar(string $token): bool
    {
        $link = $this->links->findeMitToken($token, KontoLinkZweck::PasswortZuruecksetzen);

        return null !== $link && $this->giltNoch($link);
    }

    /**
     * Löst das Token aus einem Link ein: Danach gilt für das Konto das neue Passwort, und der Link gilt nicht mehr.
     * Die Regeln für Passwörter prüft der Aufrufer vorher.
     *
     * @return bool false, wenn es den Link nicht gibt, er abgelaufen, schon eingelöst oder durch einen neueren
     *              ersetzt ist
     */
    public function einloesen(string $token, #[\SensitiveParameter] string $neuesPasswort): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($token, $neuesPasswort): bool {
            $link = $this->links->findeMitToken($token, KontoLinkZweck::PasswortZuruecksetzen);
            if (null === $link) {
                return false;
            }
            // Zwei gleichzeitige Anfragen lösen den Link nur einmal ein.
            $this->entityManager->lock($link, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($link);

            if (!$this->giltNoch($link)) {
                return false;
            }

            $jobsuchender = $link->getJobsuchender();
            $jobsuchender->setPasswort($this->passwordHasher->hashPassword($jobsuchender, $neuesPasswort));
            $link->einloesen($this->clock->now());

            return true;
        });
    }

    /**
     * Macht alle offenen Links des Kontos ungültig, etwa nachdem der Jobsuchende sein Passwort in den Einstellungen
     * geändert hat. Speichert nicht selbst; das Löschen gilt sofort.
     */
    public function linksVerwerfen(Jobsuchender $jobsuchender): void
    {
        $this->links->loeschen($jobsuchender, KontoLinkZweck::PasswortZuruecksetzen);
    }

    private function giltNoch(KontoLink $link): bool
    {
        return KontoLinkZweck::PasswortZuruecksetzen === $link->getZweck()
            && $link->istGueltig($this->clock->now())
            && $link->getJobsuchender()->istBestaetigt();
    }

    /**
     * 32 zufällige Bytes, als base64url 43 Zeichen.
     */
    private static function neuesToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}

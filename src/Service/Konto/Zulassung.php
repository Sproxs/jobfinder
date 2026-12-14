<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Einstellung;
use App\Entity\Jobsuchender;
use App\Message\NeuesSichten;
use App\Repository\EinstellungRepository;
use App\Repository\JobsuchenderRepository;
use App\Service\Llm\Kalendertag;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Zulassung neuer Konten durch den Admin (#198, ADR 0009, Glossar „Zugelassenes Konto“).
 *
 * Ist der Admin-Schalter „Neue Konten müssen zugelassen werden“ an (Standard), ist ein Konto nach dem Bestätigen der
 * E-Mail wartend: Es kann sich anmelden und alles einrichten, ruht aber wie in der Löschfrist. Ein Admin lässt es auf
 * der Seite „Konten“ zu (dann holt ein neues Sichten im Worker nach, was bisher nicht lief) oder lehnt es ab (dann ist
 * es sofort endgültig gelöscht). Nach 30 Tagen ohne Zulassung löscht der tägliche Task es ebenso; 7 Tage vorher
 * erinnert er die Admins. Ist der Schalter aus, wird ein Konto mit der Bestätigung zugelassen; wartende Konten bleiben
 * wartend.
 *
 * Mails gehen nur, wenn der Mailversand eingerichtet ist; zulassen und ablehnen gehen auch ohne.
 */
final readonly class Zulassung
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private JobsuchenderRepository $jobsuchende,
        private EinstellungRepository $einstellungen,
        private Kontoloeschung $kontoloeschung,
        private ZulassungMail $mail,
        private Mailversand $mailversand,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Admin-Schalter „Neue Konten müssen zugelassen werden“; ohne gespeicherte Einstellung an.
     */
    public function istPflicht(): bool
    {
        return '0' !== $this->einstellungen->wert(Einstellung::ZULASSUNG_NOETIG);
    }

    /**
     * Schaltet die Pflicht zur Zulassung. Wartende Konten bleiben, wie sie sind.
     */
    public function pflichtSchalten(bool $an): void
    {
        $this->einstellungen->setzen(Einstellung::ZULASSUNG_NOETIG, $an ? '1' : '0');
        $this->entityManager->flush();
    }

    public function istMailversandEingerichtet(): bool
    {
        return $this->mailversand->istEingerichtet();
    }

    /**
     * Läuft beim Bestätigen der E-Mail, in derselben Transaktion und vor dem flush: Ohne Pflicht ist das Konto damit
     * zugelassen. Mit Pflicht wartet es; wartete bisher kein anderes Konto, bekommt jeder Admin außerhalb der
     * Löschfrist eine Mail (über den Worker). Weitere wartende Konten zeigt nur die Zahl am Link „Konten“.
     */
    public function nachBestaetigung(Jobsuchender $jobsuchender): void
    {
        if (!$this->istPflicht()) {
            $jobsuchender->zulassen($this->clock->now());

            return;
        }
        if (!$jobsuchender->istWartend() || $this->jobsuchende->anzahlWartender($jobsuchender) > 0 || !$this->istMailversandEingerichtet()) {
            return;
        }

        $this->mail->neuesKontoWartet($this->adminAdressen(), $jobsuchender->getEmail());
    }

    /**
     * Lässt ein wartendes Konto zu; der Jobsuchende bekommt die Mail „Dein Konto ist zugelassen“, und ein neues
     * Sichten im Worker holt nach, was bisher nicht lief.
     *
     * @return ZulassungErgebnis|null null, wenn es kein wartendes Konto mit dieser ID außerhalb der Löschfrist gibt
     */
    public function zulassen(int $id): ?ZulassungErgebnis
    {
        $email = $this->entityManager->wrapInTransaction(function () use ($id): ?string {
            $konto = $this->jobsuchende->find($id, LockMode::PESSIMISTIC_WRITE);
            if (null === $konto) {
                return null;
            }
            $this->entityManager->refresh($konto);
            if (!$konto->istWartend() || $konto->istInLoeschfrist()) {
                return null;
            }
            $konto->zulassen($this->clock->now());
            $this->entityManager->flush();
            $this->bus->dispatch(new NeuesSichten($id));

            return $konto->getEmail();
        });
        if (null === $email) {
            return null;
        }

        $mailVerschickt = $this->istMailversandEingerichtet();
        if ($mailVerschickt) {
            $this->mail->zugelassen($email);
        }

        return new ZulassungErgebnis($email, $mailVerschickt);
    }

    /**
     * Lehnt ein wartendes Konto ab: Es ist sofort endgültig gelöscht, ohne Löschfrist, mit allem, was die endgültige
     * Löschung entfernt; die Adresse ist danach wieder frei. Der Jobsuchende bekommt eine kurze Mail mit festem Text.
     * Leert den EntityManager.
     *
     * @return ZulassungErgebnis|null null, wenn es kein wartendes Konto mit dieser ID außerhalb der Löschfrist gibt
     */
    public function ablehnen(int $id): ?ZulassungErgebnis
    {
        $konto = $this->jobsuchende->find($id);
        if (null === $konto || !$konto->istWartend() || $konto->istInLoeschfrist()) {
            return null;
        }
        $email = $konto->getEmail();
        if ([] === $this->kontoloeschung->wartendeLoeschen([$id])) {
            return null;
        }

        $mailVerschickt = $this->istMailversandEingerichtet();
        if ($mailVerschickt) {
            $this->mail->abgelehnt($email);
        }

        return new ZulassungErgebnis($email, $mailVerschickt);
    }

    /**
     * Täglicher Task: löscht wartende Konten 30 Tage nach der Bestätigung der E-Mail endgültig, mit derselben Mail wie
     * beim Ablehnen. Leert den EntityManager, wenn etwas gelöscht wurde.
     *
     * @return int Zahl der gelöschten Konten
     */
    public function fristAbgelaufeneLoeschen(): int
    {
        $grenze = $this->clock->now()->modify(\sprintf('-%d days', Jobsuchender::ZULASSUNGSFRIST_TAGE));
        $adressen = [];
        foreach ($this->jobsuchende->wartendeBestaetigtBis($grenze) as $konto) {
            $adressen[$konto->getId() ?? 0] = $konto->getEmail();
        }
        if ([] === $adressen) {
            return 0;
        }

        $geloescht = $this->kontoloeschung->wartendeLoeschen(array_keys($adressen));
        if ($this->istMailversandEingerichtet()) {
            foreach ($geloescht as $id) {
                $this->mail->abgelehnt($adressen[$id]);
            }
        }

        return \count($geloescht);
    }

    /**
     * Täglicher Task: Verfällt ein wartendes Konto in höchstens 7 Tagen, bekommen die Admins außerhalb der Löschfrist
     * eine Sammelmail mit den Adressen und dem Löschtermin; höchstens eine am Tag (Europe/Berlin) und je Konto nur
     * einmal. Ohne eingerichteten Mailversand wird nichts vermerkt, die Erinnerung kommt dann mit dem ersten Lauf
     * danach.
     *
     * @return int Zahl der Konten in der Mail (0 ohne Mail)
     */
    public function erinnern(): int
    {
        $jetzt = $this->clock->now();
        $heute = $jetzt->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('Y-m-d');
        if (!$this->istMailversandEingerichtet() || $heute === $this->einstellungen->wert(Einstellung::ZULASSUNG_ERINNERT_TAG)) {
            return 0;
        }

        $grenze = $jetzt->modify(\sprintf('-%d days', Jobsuchender::ZULASSUNGSFRIST_TAGE - Jobsuchender::ZULASSUNG_ERINNERUNG_TAGE_VORHER));
        $konten = $this->jobsuchende->wartendeOhneErinnerungBestaetigtBis($grenze);
        $admins = $this->adminAdressen();
        if ([] === $konten || [] === $admins) {
            return 0;
        }

        $zeilen = [];
        foreach ($konten as $konto) {
            $zeilen[] = ['email' => $konto->getEmail(), 'frist' => $konto->getZulassungsfrist() ?? $jetzt];
            $konto->zulassungErinnert($jetzt);
        }
        $this->einstellungen->setzen(Einstellung::ZULASSUNG_ERINNERT_TAG, $heute);
        $this->entityManager->flush();

        $this->mail->kontenVerfallenBald($admins, $zeilen);

        return \count($zeilen);
    }

    /**
     * @return list<string>
     */
    private function adminAdressen(): array
    {
        return array_map(static fn (Jobsuchender $admin): string => $admin->getEmail(), $this->jobsuchende->adminsAusserhalbDerLoeschfrist());
    }
}

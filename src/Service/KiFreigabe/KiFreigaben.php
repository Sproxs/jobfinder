<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeStand;
use App\Repository\KiFreigabeAnfrageRepository;
use App\Repository\KiFreigabeRepository;
use App\Service\Konto\Mailversand;
use App\Service\Llm\LlmWegwahl;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * KI-Freigabe durch den Admin (ADR 0008, Entscheidungen des PO vom 14.12.2026): Ein Admin gibt einem Jobsuchenden in
 * der Kontenliste seinen eigenen API-Key frei, mit einem Tageslimit (vorbelegt mit LLM_TAGESLIMIT). Die Freigabe wirkt
 * erst nach der Zustimmung des Jobsuchenden; der Jobsuchende kann das Tageslimit nur senken und die Freigabe jederzeit
 * beenden. Ein Admin ändert und beendet nur seine eigenen Freigaben.
 *
 * Mails: Erteilen und Ausschalten durch den Admin schicken dem Jobsuchenden eine Mail, ebenso das Ende mit der
 * endgültigen Löschung des Admins; ohne eingerichteten Mailversand geht keine raus, geschaltet wird trotzdem. Beendet
 * der Jobsuchende selbst, geht keine Mail raus.
 *
 * Anfragen (#197): Hat der Jobsuchende die Freigabe angefragt, gilt das als Zustimmung; erteilt ein Admin sie, ist sie
 * sofort zugestimmt, und die Mail kommt ohne Zustimmungsschritt. Mit dem Erteilen verschwindet die Anfrage, auch eine
 * abgelehnte.
 */
final readonly class KiFreigaben
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private KiFreigabeRepository $freigaben,
        private KiFreigabeAnfrageRepository $anfragen,
        private LlmWegwahl $wegwahl,
        private KiFreigabeMail $mail,
        private Mailversand $mailversand,
        private ClockInterface $uhr,
        #[Autowire(env: 'int:LLM_TAGESLIMIT')]
        private int $standardTageslimit,
    ) {
    }

    /**
     * Vorbelegung des Tageslimits beim Freigeben: LLM_TAGESLIMIT.
     */
    public function standardTageslimit(): int
    {
        return $this->standardTageslimit;
    }

    /**
     * Die nicht beendete Freigabe des Jobsuchenden; null ohne oder wenn der Admin sie beendet hat.
     */
    public function offeneVon(Jobsuchender $jobsuchender): ?KiFreigabe
    {
        $freigabe = $this->freigaben->vonJobsuchendem($jobsuchender);

        return null === $freigabe || $freigabe->istBeendet() ? null : $freigabe;
    }

    /**
     * Eine vom Admin beendete Freigabe, deren Hinweis der Jobsuchende noch nicht ausgeblendet hat; sonst null.
     */
    public function beendeteVon(Jobsuchender $jobsuchender): ?KiFreigabe
    {
        $freigabe = $this->freigaben->vonJobsuchendem($jobsuchender);

        return null !== $freigabe && $freigabe->istBeendet() ? $freigabe : null;
    }

    public function stand(?KiFreigabe $freigabe): KiFreigabeStand
    {
        return $this->wegwahl->stand($freigabe);
    }

    /**
     * Der Admin schaltet die Freigabe für den Jobsuchenden ein (mit Tageslimit), ändert das Tageslimit seiner
     * Freigabe oder schaltet sie aus.
     *
     * @throws FremdeKiFreigabe          wenn ein anderer Admin dem Jobsuchenden schon freigegeben hat; nichts geändert
     * @throws GleichzeitigeKiFreigabe   wenn ein anderer Admin im selben Moment freigegeben hat; nichts geändert, keine
     *                                   Mail. Der EntityManager ist danach geschlossen.
     * @throws \InvalidArgumentException wenn $admin kein Admin ist, beide dasselbe Konto sind oder das Tageslimit
     *                                   negativ ist
     */
    public function schalten(Jobsuchender $admin, Jobsuchender $jobsuchender, bool $an, int $tageslimit): KiFreigabeSchaltung
    {
        if (!$admin->istAdmin()) {
            throw new \InvalidArgumentException('Nur ein Admin kann die KI freigeben.');
        }
        if ($admin->getId() === $jobsuchender->getId()) {
            throw new \InvalidArgumentException('Für das eigene Konto gibt es keine KI-Freigabe.');
        }
        if ($tageslimit < 0) {
            throw new \InvalidArgumentException('Das Tageslimit ist eine ganze Zahl ab 0.');
        }

        $jetzt = $this->uhr->now();
        $zeile = $this->freigaben->vonJobsuchendem($jobsuchender);
        $offen = null !== $zeile && !$zeile->istBeendet() ? $zeile : null;
        if (null !== $offen && !$offen->istVon($admin)) {
            throw new FremdeKiFreigabe($offen);
        }

        if (!$an) {
            if (null === $offen) {
                return new KiFreigabeSchaltung(KiFreigabeSchaltung::UNVERAENDERT, false);
            }
            $offen->beenden($jetzt);
            $this->entityManager->flush();

            return new KiFreigabeSchaltung(KiFreigabeSchaltung::AUSGESCHALTET, $this->mailSchicken(fn () => $this->mail->beendet($jobsuchender)));
        }

        if (null !== $offen) {
            $offen->tageslimitAendern($tageslimit);
            $this->entityManager->flush();

            return new KiFreigabeSchaltung(KiFreigabeSchaltung::GEAENDERT, false);
        }

        if (null === $zeile) {
            $zeile = new KiFreigabe($jobsuchender, $admin, $tageslimit, $jetzt);
            $this->entityManager->persist($zeile);
        } else {
            $zeile->neuErteilen($admin, $tageslimit, $jetzt);
        }
        // Eine offene Anfrage gilt als Zustimmung (#197); erledigt ist mit dem Erteilen jede Anfrage
        $anfrage = $this->anfragen->vonJobsuchendem($jobsuchender);
        $angefragt = null !== $anfrage && $anfrage->istOffen();
        if ($angefragt) {
            $zeile->zustimmen($jetzt);
        }
        if (null !== $anfrage) {
            $this->entityManager->remove($anfrage);
        }
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            // Ein anderer Admin hat zwischen Lesen und Speichern freigegeben (höchstens eine Zeile je Jobsuchendem).
            throw new GleichzeitigeKiFreigabe($e);
        }

        return new KiFreigabeSchaltung(
            KiFreigabeSchaltung::ERTEILT,
            $this->mailSchicken(fn () => $this->mail->erteilt($jobsuchender, $tageslimit, $angefragt)),
            $angefragt,
        );
    }

    /**
     * Der Jobsuchende stimmt nach dem Hinweis zur Datenweitergabe zu; erst danach ist die Freigabe aktiv.
     *
     * @return bool false, wenn es keine offene Freigabe gibt
     */
    public function zustimmen(Jobsuchender $jobsuchender): bool
    {
        $freigabe = $this->offeneVon($jobsuchender);
        if (null === $freigabe) {
            return false;
        }
        $freigabe->zustimmen($this->uhr->now());
        $this->entityManager->flush();

        return true;
    }

    /**
     * Der Jobsuchende beendet die Freigabe selbst (auch vor der Zustimmung), ohne Mail. Danach kann der Admin neu
     * freigeben.
     *
     * @return bool false, wenn es keine offene Freigabe gibt
     */
    public function beendenDurchJobsuchenden(Jobsuchender $jobsuchender): bool
    {
        $freigabe = $this->offeneVon($jobsuchender);
        if (null === $freigabe) {
            return false;
        }
        $this->entityManager->remove($freigabe);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Der Jobsuchende senkt das Tageslimit seiner Freigabe; null = wieder das des Admins.
     *
     * @return bool false, wenn es keine offene Freigabe gibt
     *
     * @throws \InvalidArgumentException wenn der Wert über dem Tageslimit des Admins liegt
     */
    public function tageslimitSenken(Jobsuchender $jobsuchender, ?int $tageslimit): bool
    {
        $freigabe = $this->offeneVon($jobsuchender);
        if (null === $freigabe) {
            return false;
        }
        $freigabe->tageslimitSenken($tageslimit);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Blendet den Hinweis auf eine vom Admin beendete Freigabe aus.
     */
    public function hinweisAusblenden(Jobsuchender $jobsuchender): void
    {
        $freigabe = $this->beendeteVon($jobsuchender);
        if (null !== $freigabe) {
            $this->entityManager->remove($freigabe);
            $this->entityManager->flush();
        }
    }

    /**
     * Vor der endgültigen Löschung von Admins: Ihre offenen Freigaben enden, und die Jobsuchenden bekommen die Mail
     * wie beim Ausschalten. Jobsuchende, die mit gelöscht werden, bekommen keine. Ohne flush; der Aufrufer löscht im
     * selben Zug.
     *
     * @param list<int> $adminIds
     * @param list<int> $mitGeloeschteIds Jobsuchende, die im selben Zug gelöscht werden
     */
    public function beiLoeschungDerAdmins(array $adminIds, array $mitGeloeschteIds): void
    {
        $jetzt = $this->uhr->now();
        foreach ($this->freigaben->offeneDerAdmins($adminIds) as $freigabe) {
            $freigabe->beenden($jetzt);
            $jobsuchender = $freigabe->getJobsuchender();
            if (!\in_array($jobsuchender->getId(), $mitGeloeschteIds, true)) {
                $this->mailSchicken(fn () => $this->mail->beendet($jobsuchender));
            }
        }
    }

    /**
     * @param callable(): void $senden
     *
     * @return bool ob eine Mail rausging
     */
    private function mailSchicken(callable $senden): bool
    {
        if (!$this->mailversand->istEingerichtet()) {
            return false;
        }
        $senden();

        return true;
    }
}

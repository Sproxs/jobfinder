<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Jobsuchender;
use App\Entity\UnverarbeiteteMail;
use App\Repository\UnverarbeiteteMailRepository;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Nicht erkannte Mails (Glossar, Konzept § 4.3, #250): aufheben, für ihren Jobsuchenden auflisten (alle für die
 * Einstellungen, die teilweise gelesenen für die Trefferliste, #292), einzeln löschen und nach 30 Tagen löschen.
 *
 * Absender, Betreff und Text verschlüsselt sie mit demselben Verfahren und Server-Schlüssel wie Dokumente und
 * Ansprechpartner (`sodium_crypto_secretbox` mit LLM_KEY_SCHLUESSEL). Jeder Zugriff geht über den Jobsuchenden:
 * Mails anderer gibt es für ihn nicht, auch nicht für einen Admin.
 */
final readonly class NichtErkannteMails
{
    /** So viele Tage nach dem Empfang wird eine nicht erkannte Mail gelöscht */
    public const int AUFBEWAHRUNG_TAGE = 30;

    public function __construct(
        private UnverarbeiteteMailRepository $mails,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Hebt eine Mail verschlüsselt auf und speichert sofort.
     *
     * @param bool $teilweiseGelesen ob ein Teil der Stellen gelesen und übernommen ist (#292)
     *
     * @throws \App\Service\Llm\ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; dann wird nichts gespeichert
     */
    public function aufheben(Jobsuchender $jobsuchender, Mailinhalt $inhalt, string $fehler, \DateTimeImmutable $empfangenAm, bool $teilweiseGelesen = false): void
    {
        $this->entityManager->persist(new UnverarbeiteteMail(
            $jobsuchender,
            $this->verschluesselung->verschluesseln($inhalt->absender),
            $this->verschluesselung->verschluesseln($inhalt->betreff),
            $empfangenAm,
            null === $inhalt->text ? null : $this->verschluesselung->verschluesseln($inhalt->text),
            $fehler,
            $teilweiseGelesen,
        ));
        $this->entityManager->flush();
    }

    /**
     * Die nicht erkannten Mails des Jobsuchenden, neueste zuerst. Ältere als 30 Tage fehlen, auch wenn der tägliche
     * Lauf sie noch nicht gelöscht hat.
     *
     * @return list<NichtErkannteMailEintrag>
     */
    public function von(Jobsuchender $jobsuchender): array
    {
        $grenze = $this->grenze();
        $eintraege = [];
        foreach ($this->mails->vonJobsuchendem($jobsuchender) as $mail) {
            if ($mail->getEmpfangenAm() < $grenze) {
                continue;
            }
            $eintraege[] = $this->eintrag($mail);
        }

        return $eintraege;
    }

    /**
     * Die teilweise gelesenen Mails des Jobsuchenden für die Trefferliste (#292), neueste zuerst, ohne ältere als 30
     * Tage.
     *
     * @return list<NichtErkannteMailEintrag>
     */
    public function teilweiseGeleseneVon(Jobsuchender $jobsuchender): array
    {
        $eintraege = [];
        foreach ($this->mails->teilweiseGeleseneVon($jobsuchender, $this->grenze()) as $mail) {
            $eintraege[] = $this->eintrag($mail);
        }

        return $eintraege;
    }

    /**
     * Löscht eine nicht erkannte Mail des Jobsuchenden.
     *
     * @return bool false, wenn es sie nicht gibt oder sie einem anderen gehört
     */
    public function loeschen(Jobsuchender $jobsuchender, int $id): bool
    {
        $mail = $this->mails->vonJobsuchendemMitId($jobsuchender, $id);
        if (null === $mail) {
            return false;
        }
        $this->entityManager->remove($mail);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Löscht alle nicht erkannten Mails, die vor mehr als 30 Tagen empfangen wurden.
     *
     * @return int Zahl der gelöschten Mails
     */
    public function abgelaufeneLoeschen(): int
    {
        return $this->mails->loescheEmpfangenVor($this->grenze());
    }

    private function grenze(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('-%d days', self::AUFBEWAHRUNG_TAGE));
    }

    private function eintrag(UnverarbeiteteMail $mail): NichtErkannteMailEintrag
    {
        $id = $mail->getId();
        \assert(null !== $id);
        try {
            $text = $mail->getText();

            return new NichtErkannteMailEintrag(
                $id,
                $this->verschluesselung->entschluesseln($mail->getAbsender()),
                $this->verschluesselung->entschluesseln($mail->getBetreff()),
                $mail->getEmpfangenAm(),
                null === $text ? null : $this->verschluesselung->entschluesseln($text),
                $mail->getFehler(),
                true,
                $mail->istTeilweiseGelesen(),
            );
        } catch (ApiKeyNichtEntschluesselbar) {
            return new NichtErkannteMailEintrag($id, '', '', $mail->getEmpfangenAm(), null, $mail->getFehler(), false, $mail->istTeilweiseGelesen());
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeAnfrage;
use App\Repository\KiFreigabeAnfrageRepository;
use App\Repository\KiFreigabeRepository;
use App\Service\Llm\ApiKeyZugang;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Anfragen der KI-Freigabe (#197, ADR 0008, Entscheidungen des PO vom 14.12.2026): Ein Jobsuchender ohne gültigen
 * eigenen API-Key und ohne KI-Freigabe fragt per Knopf an, ohne Nachricht und ohne Mail an die Admins; die Anfrage
 * erscheint in der Kontenliste. Sie gilt als Zustimmung: Gibt ein Admin frei, ist die Freigabe sofort aktiv
 * (KiFreigaben::schalten). Ein Admin kann ablehnen, ohne Mail; danach kann der Jobsuchende frühestens nach
 * {@see KiFreigabeAnfrage::SPERRE_TAGE} Tagen erneut anfragen. Der Jobsuchende kann eine offene Anfrage zurückziehen;
 * ein gültiger eigener Key erledigt sie (ApiKeyHinterlegung).
 */
final readonly class KiFreigabeAnfragen
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private KiFreigabeAnfrageRepository $anfragen,
        private KiFreigabeRepository $freigaben,
        private ApiKeyZugang $zugang,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Was der Jobsuchende zur Anfrage sieht; null, wenn sie für ihn nicht in Frage kommt (gültiger eigener Key, eine
     * KI-Freigabe, auch eine, die auf seine Zustimmung wartet oder ruht, oder ein wartendes Konto, #198).
     */
    public function stand(Jobsuchender $jobsuchender): ?KiFreigabeAnfrageStand
    {
        if (!$this->kommtInFrage($jobsuchender)) {
            return null;
        }
        $anfrage = $this->anfragen->vonJobsuchendem($jobsuchender);

        return new KiFreigabeAnfrageStand(
            null === $anfrage || $anfrage->kannErneutAnfragen($this->uhr->now()),
            $anfrage,
        );
    }

    /**
     * Der Jobsuchende fragt die KI-Freigabe an. Keine Mail.
     *
     * @return bool false, wenn er nicht anfragen kann (gültiger eigener Key, KI-Freigabe, offene Anfrage oder
     *              Ablehnung vor weniger als 30 Tagen); dann ist nichts geändert
     */
    public function anfragen(Jobsuchender $jobsuchender): bool
    {
        $stand = $this->stand($jobsuchender);
        if (null === $stand || !$stand->kannAnfragen) {
            return false;
        }

        $jetzt = $this->uhr->now();
        if (null === $stand->anfrage) {
            $this->entityManager->persist(new KiFreigabeAnfrage($jobsuchender, $jetzt));
        } else {
            $stand->anfrage->erneutAnfragen($jetzt);
        }
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            // Dieselbe Anfrage kam im selben Moment schon einmal (Doppelklick); sie steht also.
            return false;
        }

        return true;
    }

    /**
     * Der Jobsuchende zieht seine offene Anfrage zurück.
     *
     * @return bool false, wenn es keine offene Anfrage gibt
     */
    public function zurueckziehen(Jobsuchender $jobsuchender): bool
    {
        $anfrage = $this->anfragen->vonJobsuchendem($jobsuchender);
        if (null === $anfrage || !$anfrage->istOffen()) {
            return false;
        }
        $this->entityManager->remove($anfrage);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Ein Admin lehnt die offene Anfrage ab. Keine Mail; der Jobsuchende sieht „abgelehnt am …“.
     *
     * @return bool false, wenn es keine offene Anfrage gibt
     */
    public function ablehnen(Jobsuchender $jobsuchender): bool
    {
        $anfrage = $this->anfragen->vonJobsuchendem($jobsuchender);
        if (null === $anfrage || !$anfrage->istOffen()) {
            return false;
        }
        $anfrage->ablehnen($this->uhr->now());
        $this->entityManager->flush();

        return true;
    }

    /**
     * Zahl der offenen Anfragen in der Kontenliste des Admins (für den Navigationslink „Konten“).
     */
    public function anzahlOffene(Jobsuchender $admin): int
    {
        return $this->anfragen->anzahlOffene($admin);
    }

    private function kommtInFrage(Jobsuchender $jobsuchender): bool
    {
        // Ein wartendes Konto fragt erst nach der Zulassung an; die Kontenliste zeigt es bis dahin nicht (#198).
        if ($jobsuchender->istWartend()) {
            return false;
        }
        if ($this->zugang->zustand($jobsuchender)->istBereit()) {
            return false;
        }
        $freigabe = $this->freigaben->vonJobsuchendem($jobsuchender);

        return null === $freigabe || $freigabe->istBeendet();
    }
}

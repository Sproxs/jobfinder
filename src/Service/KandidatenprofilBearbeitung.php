<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Message\NeuesSichten;
use App\Repository\KandidatenprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Kandidatenprofil\KandidatenprofilSperre;
use App\Service\Kandidatenprofil\KandidatenprofilVerschluesselung;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Lädt und speichert das Kandidatenprofil eines Jobsuchenden samt Wohnort.
 * Der Wohnort wird bei jedem Speichern über den Geocoder aufgelöst (dank Ortscache meist ohne Anfrage).
 * Ändert er sich (Label oder Koordinaten), geht nach dem Speichern ein neues Sichten an den Worker (Konzept § 3).
 *
 * Lebenslauf, Prioritäten und Musteranschreiben stehen verschlüsselt in der Datenbank (#152, #215). Fehlt der Server-Schlüssel oder lässt
 * sich Gespeichertes nicht entschlüsseln, gilt eine Sperre: Lebenslauf und Prioritäten bleiben dann unberührt.
 */
final readonly class KandidatenprofilBearbeitung
{
    public function __construct(
        private KandidatenprofilRepository $kandidatenprofile,
        private Geocoder $geocoder,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private MessageBusInterface $bus,
        private KandidatenprofilVerschluesselung $verschluesselung,
    ) {
    }

    /**
     * Warum sich Lebenslauf und Prioritäten des Jobsuchenden gerade nicht speichern lassen; null, wenn es geht.
     */
    public function sperre(Jobsuchender $jobsuchender): ?KandidatenprofilSperre
    {
        if (false === $this->laden($jobsuchender)?->istEntschluesselbar()) {
            return KandidatenprofilSperre::NichtEntschluesselbar;
        }

        return $this->verschluesselung->istEingerichtet() ? null : KandidatenprofilSperre::SchluesselFehlt;
    }

    /**
     * Null, solange der Jobsuchende noch kein Kandidatenprofil gespeichert hat.
     */
    public function laden(Jobsuchender $jobsuchender): ?Kandidatenprofil
    {
        return $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
    }

    /**
     * Gilt eine Sperre, speichert das nur den Wohnort; Lebenslauf, Prioritäten und Musteranschreiben bleiben, wie sie
     * gespeichert sind. $musteranschreiben null lässt das Musteranschreiben unverändert.
     */
    public function speichern(Jobsuchender $jobsuchender, string $lebenslauf, string $prioritaeten, string $wohnort, ?string $musteranschreiben = null): KandidatenprofilGespeichert
    {
        $jetzt = $this->uhr->now();

        $inhaltGespeichert = null === $this->sperre($jobsuchender);
        if ($inhaltGespeichert) {
            $profil = $this->laden($jobsuchender);
            if (null === $profil) {
                $profil = new Kandidatenprofil($jobsuchender, $lebenslauf, $prioritaeten, $jetzt);
                $this->entityManager->persist($profil);
            } else {
                $profil->aendern($lebenslauf, $prioritaeten, $jetzt);
                $this->altbestandVormerken($profil);
            }
            if (null !== $musteranschreiben) {
                $profil->musteranschreibenAendern($musteranschreiben);
            }
        }

        $vorher = [$jobsuchender->getWohnortLabel(), $jobsuchender->getWohnortLat(), $jobsuchender->getWohnortLon()];
        $ergebnis = $this->wohnortSetzen($jobsuchender, $wohnort);
        $geaendert = $vorher !== [$jobsuchender->getWohnortLabel(), $jobsuchender->getWohnortLat(), $jobsuchender->getWohnortLon()];
        $this->entityManager->flush();

        if ($geaendert) {
            $this->bus->dispatch(new NeuesSichten($jobsuchender->getId() ?? throw new \LogicException('Nur gespeicherte Jobsuchende können sichten.')));
        }

        return new KandidatenprofilGespeichert($ergebnis, $geaendert, $inhaltGespeichert);
    }

    /**
     * Ersetzt nur den Lebenslauf, z. B. durch den Text aus einem PDF. Prioritäten und Wohnort bleiben.
     *
     * @return bool false, wenn eine Sperre gilt; dann bleibt der Lebenslauf, wie er gespeichert ist
     */
    public function lebenslaufErsetzen(Jobsuchender $jobsuchender, string $lebenslauf): bool
    {
        if (null !== $this->sperre($jobsuchender)) {
            return false;
        }

        $jetzt = $this->uhr->now();

        $profil = $this->laden($jobsuchender);
        if (null === $profil) {
            $this->entityManager->persist(new Kandidatenprofil($jobsuchender, $lebenslauf, '', $jetzt));
        } else {
            $profil->aendern($lebenslauf, $profil->getPrioritaeten(), $jetzt);
            $this->altbestandVormerken($profil);
        }

        $this->entityManager->flush();

        return true;
    }

    /**
     * Altbestand von vor #152 steht noch im Klartext in der Datenbank: Das Speichern verschlüsselt ihn, auch wenn
     * sich am Inhalt nichts ändert.
     */
    private function altbestandVormerken(Kandidatenprofil $profil): void
    {
        $gespeichert = $profil->gespeicherteWerte();
        if (!KandidatenprofilVerschluesselung::istVerschluesselt($gespeichert['lebenslauf']) || !KandidatenprofilVerschluesselung::istVerschluesselt($gespeichert['prioritaeten'])) {
            $profil->verschluesselnVormerken();
        }
    }

    private function wohnortSetzen(Jobsuchender $jobsuchender, string $wohnort): ?Geocodierung
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', $wohnort));
        if ('' === $label) {
            $jobsuchender->setWohnort(null, null, null);

            return null;
        }

        $ergebnis = $this->geocoder->geocode($label);
        $jobsuchender->setWohnort($label, $ergebnis->lat, $ergebnis->lon);

        return $ergebnis;
    }
}

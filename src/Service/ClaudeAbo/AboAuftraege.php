<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use App\Entity\Anschreiben;
use App\Entity\AnschreibenUeber;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Message\AboErsatz;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\Anschreiben\Anschreibenentwurf;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Llm\Llm;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schreib- und Prüfaufträge für die geplante Aufgabe im Claude-Abo (Konzept § 4.12, ADR 0011 A10, #306).
 *
 * Ein Auftrag ist ein KI-Schritt, der auf das Abo wartet: ein Entwurf oder eine Überarbeitung eines Anschreibens
 * (Anschreiben::wartetAufAbo()) oder das Schreiben oder Prüfen einer automatischen Bewerbung
 * (AutomatischeBewerbung::wartetAufAbo()). Gespeichert wird dafür nichts weiter: Die Anfrage entsteht beim Abholen neu,
 * genau wie sie über den API-Key an Anthropic ginge. Die Kennung nennt den Schritt und seit wann er wartet; ein Ergebnis
 * zählt nur, solange genau dieser Schritt noch wartet. Doppelte oder verspätete Rückgaben (nach einem Ergebnis, dem
 * Ersatz oder einer neuen Anforderung) ändern deshalb nichts. Gleichzeitige Rückgaben und eine Rückgabe parallel zum
 * Ersatz schließt eine Zeilensperre aus: Vor dem Übernehmen wird der Schritt gesperrt (SELECT … FOR UPDATE) und frisch
 * gelesen; passt die Kennung dann nicht mehr, ist er nicht mehr offen.
 *
 * Ein Ergebnis durchläuft dieselben Prüfungen wie eine Antwort über den API-Key (Anschreibenentwurf,
 * Bewerbungsvorbereitung). Die Schnittstelle macht selbst keinen Call und verschickt nichts.
 *
 * **Ersatz:** Bei „Claude-Abo mit API-Key als Ersatz“ geht ein Schritt nach 4 Stunden ohne Antwort über den API-Key,
 * aber nur über den eigenen gültigen Key, nie über die KI-Freigabe; ohne ihn wartet er weiter auf das Abo (Frage 3 des
 * PO vom 30.12.2026). Steht die Einstellung nicht mehr auf einem Abo-Wert (Wechsel auf „API-Key“, Freigabe entzogen), sofort. Dann gibt
 * ersetzen() ihn als AboErsatz an den Worker.
 */
final readonly class AboAuftraege
{
    public function __construct(
        private AnschreibenRepository $anschreiben,
        private AutomatischeBewerbungRepository $bewerbungen,
        private Anschreibenentwurf $entwurf,
        private Bewerbungsvorbereitung $vorbereitung,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        private Llm $llm,
    ) {
    }

    /**
     * Die offenen Aufträge des Kontos, älteste zuerst. Lässt sich eine Anfrage nicht mehr bauen (etwa ohne
     * Kandidatenprofil), scheitert der Schritt mit Hinweis und fehlt in der Liste.
     *
     * @return list<AboAuftrag>
     */
    public function offene(Jobsuchender $jobsuchender): array
    {
        $auftraege = [];
        if (!$jobsuchender->wirksamAnschreibenUeber()->ueberAbo()) {
            return [];
        }
        foreach ($this->anschreiben->wartenAufAbo($jobsuchender) as $anschreiben) {
            $anfrage = $this->entwurf->aboAnfrage($anschreiben);
            $id = self::idAnschreiben($anschreiben);
            if (null !== $anfrage && null !== $id) {
                $auftraege[] = new AboAuftrag($id, $anfrage);
            }
        }
        foreach ($this->bewerbungen->wartenAufAbo($jobsuchender) as $bewerbung) {
            $anfrage = $this->vorbereitung->aboAnfrage($bewerbung);
            $id = self::idBewerbung($bewerbung);
            if (null !== $anfrage && null !== $id) {
                $auftraege[] = new AboAuftrag($id, $anfrage);
            }
        }

        return $auftraege;
    }

    /**
     * Übernimmt das Ergebnis für den Auftrag, wenn er noch offen ist und zum Konto gehört.
     *
     * @param array<string, mixed> $daten die Antwort nach dem Schema des Auftrags
     */
    public function zurueckgeben(Jobsuchender $jobsuchender, string $id, array $daten): AboRueckgabe
    {
        if (!$jobsuchender->wirksamAnschreibenUeber()->ueberAbo()) {
            return AboRueckgabe::NichtOffen;
        }
        if (1 === preg_match('/^anschreiben-(\d+)-\d{14}$/', $id, $teile)) {
            foreach ($this->anschreiben->wartenAufAbo($jobsuchender) as $anschreiben) {
                if ((string) $anschreiben->getSichtung()->getId() === $teile[1] && self::idAnschreiben($anschreiben) === $id) {
                    return $this->gesperrt($anschreiben, function () use ($anschreiben, $id, $daten, $teile): AboRueckgabe {
                        if (!$anschreiben->wartetAufAbo() || self::idAnschreiben($anschreiben) !== $id) {
                            return AboRueckgabe::NichtOffen;
                        }
                        $ok = $this->entwurf->aboErgebnisUebernehmen($anschreiben, $daten);
                        $this->logger->info('Ergebnis aus dem Claude-Abo für das Anschreiben von Sichtung {sichtung}: {ergebnis}.', ['sichtung' => $teile[1], 'ergebnis' => $ok ? 'übernommen' : 'unbrauchbar']);

                        return $ok ? AboRueckgabe::Uebernommen : AboRueckgabe::Unbrauchbar;
                    });
                }
            }
        } elseif (1 === preg_match('/^bewerbung-(\d+)-[a-z]+\d+-\d{14}$/', $id, $teile)) {
            foreach ($this->bewerbungen->wartenAufAbo($jobsuchender) as $bewerbung) {
                if ((string) $bewerbung->getSichtung()->getId() === $teile[1] && self::idBewerbung($bewerbung) === $id) {
                    return $this->gesperrt($bewerbung, function () use ($bewerbung, $id, $daten, $teile): AboRueckgabe {
                        if (!$bewerbung->wartetAufAbo() || self::idBewerbung($bewerbung) !== $id) {
                            return AboRueckgabe::NichtOffen;
                        }
                        $zweck = AutomatischeBewerbung::SCHRITT_PRUEFEN === $bewerbung->getNaechsterSchritt() ? LlmZweck::BewerbungPruefen : LlmZweck::BewerbungSchreiben;
                        $this->vorbereitung->weiter($bewerbung, abo: new AboErgebnis($zweck, $daten), ohneCall: true);
                        $gescheitert = AutomatischeBewerbungZustand::Gescheitert === $bewerbung->getZustand();
                        $this->logger->info('Ergebnis aus dem Claude-Abo für die Bewerbung von Sichtung {sichtung}: {ergebnis}.', ['sichtung' => $teile[1], 'ergebnis' => $gescheitert ? 'unbrauchbar' : 'übernommen']);

                        return $gescheitert ? AboRueckgabe::Unbrauchbar : AboRueckgabe::Uebernommen;
                    });
                }
            }
        }

        return AboRueckgabe::NichtOffen;
    }

    /**
     * Gibt fällige Aufträge über den API-Key an den Worker: sofort, wenn die Einstellung des Kontos nicht mehr auf
     * einem Abo-Wert steht, bei „mit Ersatz“ nach 4 Stunden ohne Antwort, wenn das Konto einen gültigen eigenen Key hat.
     *
     * @param Jobsuchender|null $nur null = alle Konten (Scheduler), sonst nur dieses (nach dem Ändern der Einstellung)
     *
     * @return int wie viele an den Worker gingen
     */
    public function ersetzen(\DateTimeImmutable $jetzt, ?Jobsuchender $nur = null): int
    {
        $grenze = $jetzt->modify(\sprintf('-%d hours', AnschreibenUeber::ABO_ERSATZ_STUNDEN));
        // Auf ganze Sekunden, wie der Zeitpunkt in der Datenbank steht; sonst passte die Message nie
        $am = $jetzt->setTime((int) $jetzt->format('G'), (int) $jetzt->format('i'), (int) $jetzt->format('s'));
        $ersetzt = 0;
        // Unter der Sperre frisch gelesen entscheiden; die Message geht erst nach dem Commit an den Worker
        foreach ($this->anschreiben->wartenAufAbo($nur) as $anschreiben) {
            if (!$this->faellig($anschreiben->getSichtung()->getJobsuchender(), $anschreiben->getAboAuftragSeit(), $grenze)) {
                continue;
            }
            $faellig = $this->gesperrt($anschreiben, function () use ($anschreiben, $grenze, $am): bool {
                if (!$anschreiben->wartetAufAbo() || !$this->faellig($anschreiben->getSichtung()->getJobsuchender(), $anschreiben->getAboAuftragSeit(), $grenze)) {
                    return false;
                }
                $anschreiben->aboErsatz($am);
                $this->entityManager->flush();

                return true;
            });
            if ($faellig) {
                $this->bus->dispatch(new AboErsatz((int) $anschreiben->getSichtung()->getId(), $am, false));
                ++$ersetzt;
            }
        }
        foreach ($this->bewerbungen->wartenAufAbo($nur) as $bewerbung) {
            if (!$this->faellig($bewerbung->getSichtung()->getJobsuchender(), $bewerbung->getAboAuftragSeit(), $grenze)) {
                continue;
            }
            $faellig = $this->gesperrt($bewerbung, function () use ($bewerbung, $grenze, $am): bool {
                if (!$bewerbung->wartetAufAbo() || !$this->faellig($bewerbung->getSichtung()->getJobsuchender(), $bewerbung->getAboAuftragSeit(), $grenze)) {
                    return false;
                }
                $bewerbung->aboErsatz($am);
                $this->entityManager->flush();

                return true;
            });
            if ($faellig) {
                $this->bus->dispatch(new AboErsatz((int) $bewerbung->getSichtung()->getId(), $bewerbung->getAngestossenAm(), true));
                ++$ersetzt;
            }
        }
        if ($ersetzt > 0) {
            $this->logger->info('{anzahl} Aufträge aus dem Claude-Abo gehen über den API-Key.', ['anzahl' => $ersetzt]);
        }

        return $ersetzt;
    }

    /**
     * Führt $tun in einer Transaktion aus, nachdem die Zeile des wartenden Schritts gesperrt (FOR UPDATE) und frisch
     * gelesen wurde. Eine gleichzeitige Rückgabe oder der Ersatz wartet so, bis diese fertig ist, und sieht dann den
     * neuen Stand. Über die Verbindung statt wrapInTransaction, damit eine Ausnahme den EntityManager nicht schließt.
     *
     * @template T
     *
     * @param callable(): T $tun
     *
     * @return T
     */
    private function gesperrt(Anschreiben|AutomatischeBewerbung $schritt, callable $tun): mixed
    {
        $verbindung = $this->entityManager->getConnection();
        $verbindung->beginTransaction();
        try {
            $this->entityManager->refresh($schritt, LockMode::PESSIMISTIC_WRITE);
            $ergebnis = $tun();
            $verbindung->commit();
        } catch (\Throwable $e) {
            $verbindung->rollBack();

            throw $e;
        }

        return $ergebnis;
    }

    private function faellig(Jobsuchender $jobsuchender, ?\DateTimeImmutable $seit, \DateTimeImmutable $grenze): bool
    {
        return match ($jobsuchender->wirksamAnschreibenUeber()) {
            AnschreibenUeber::ApiKey => true,
            AnschreibenUeber::Abo => false,
            AnschreibenUeber::AboMitErsatz => null !== $seit && $seit->format('Y-m-d H:i:s') <= $grenze->format('Y-m-d H:i:s')
                && $this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit(),
        };
    }

    private static function idAnschreiben(Anschreiben $anschreiben): ?string
    {
        $seit = $anschreiben->getAboAuftragSeit();

        return null === $seit ? null : \sprintf('anschreiben-%d-%s', (int) $anschreiben->getSichtung()->getId(), $seit->format('YmdHis'));
    }

    private static function idBewerbung(AutomatischeBewerbung $bewerbung): ?string
    {
        $seit = $bewerbung->getAboAuftragSeit();

        return null === $seit ? null : \sprintf('bewerbung-%d-%s%d-%s', (int) $bewerbung->getSichtung()->getId(), $bewerbung->getNaechsterSchritt(), $bewerbung->getSchreibversuche(), $seit->format('YmdHis'));
    }
}

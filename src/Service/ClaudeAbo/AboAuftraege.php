<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use App\Entity\Anschreiben;
use App\Entity\AnschreibenUeber;
use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Message\AboErsatz;
use App\Message\AdressauswahlErsatz;
use App\Message\TextlesungErsatz;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\Anschreiben\Anschreibenentwurf;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresswahl;
use App\Service\Bewerbungsadresse\Auswahlstand;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewerbungsadresse\Textwahl;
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
 * (AutomatischeBewerbung::wartetAufAbo()) oder die Auswahl der Bewerbungsadresse in einer Originalanzeige (Korrektur zu
 * #300, Adressauswahl offen; OffeneAdressauswahlen). Gespeichert wird dafür nichts weiter: Die Anfrage entsteht beim Abholen neu,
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
 *
 * **Auswahl der Bewerbungsadresse:** Sie wartet auch über den API-Key, wenn der Call nicht ging (kein eigener Key,
 * Tageslimit für Anschreiben erreicht, Guthabenpause, vorübergehender Fehler). ersetzen() gibt sie dann als
 * AdressauswahlErsatz an den Worker, sobald ein eigener gültiger Key da und das Tageslimit nicht erreicht ist; bei
 * „mit Ersatz“ erst nach 4 Stunden. Bis der Worker sie übernimmt, bleibt sie als Abo-Auftrag sichtbar; wer zuerst
 * kommt, zählt (Zeilensperre an der Anzeige). Eine verwaiste Auswahl übernimmt dabei der Treffer eines anderen
 * freigegebenen Kontos. Ebenso eine liegengebliebene: Wartet sie seit 4 Stunden für einen Treffer, dessen Konto keinen
 * einsatzfähigen Weg über den API-Key hat (Claude-Abo, ohne gültigen eigenen Key, Tageslimit erreicht), übernimmt der
 * nächste passende Treffer eines anderen Kontos, reihum (Entscheidung des PO vom 30.12.2026).
 *
 * **Lesen des Anzeigentexts** (#326): genauso wie die Auswahl in der Originalanzeige, mit eigener Kennung
 * (`anzeigetext-…`), Textlesungsablage statt Originalanzeigenablage und TextlesungErsatz für den Weg über den API-Key.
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
        private OffeneAdressauswahlen $adressauswahlen,
        private Adresswahl $adresswahl,
        private Originalanzeigenablage $originalanzeigen,
        private Textwahl $textwahl,
        private Textlesungsablage $textlesungen,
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
        foreach ($this->adressauswahlen->von($jobsuchender) as $offen) {
            $anfrage = $this->adresswahl->anfrage($offen->sichtung, $offen->originalanzeige);
            $id = self::idAdresse($offen->anzeige, $offen->originalanzeige);
            if (null !== $anfrage && null !== $id) {
                $auftraege[] = new AboAuftrag($id, $anfrage);
            }
        }
        foreach ($this->adressauswahlen->imText($jobsuchender) as $offen) {
            $anfrage = $this->textwahl->anfrage($offen->sichtung);
            $id = self::idText($offen->anzeige, $offen->textlesung);
            if (null !== $anfrage && null !== $id) {
                $auftraege[] = new AboAuftrag($id, $anfrage);
            }
        }

        return $auftraege;
    }

    /**
     * Ob die Abholung für das Konto gerade etwas ausliefern würde (für den Start der geplanten Aufgabe, #322). Zählt
     * genau, was offene() liefert: Ein wartender Schritt ohne baubare Anfrage löst keinen Start aus, sonst holte die
     * Aufgabe alle 5 Minuten eine leere Liste ab. Wie beim Abholen scheitert dabei ein Schritt, dessen Anfrage sich
     * nicht mehr bauen lässt.
     */
    public function hatOffene(Jobsuchender $jobsuchender): bool
    {
        return [] !== $this->offene($jobsuchender);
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
        } elseif (1 === preg_match('/^adresse-(\d+)-\d{14}$/', $id, $teile)) {
            foreach ($this->adressauswahlen->von($jobsuchender) as $offen) {
                $anzeige = $offen->anzeige;
                if ((string) $anzeige->getId() === $teile[1] && self::idAdresse($anzeige, $offen->originalanzeige) === $id) {
                    return $this->gesperrt($anzeige, function () use ($anzeige, $id, $daten, $teile): AboRueckgabe {
                        $originalanzeige = $this->originalanzeigen->lesen($anzeige);
                        if (null === $originalanzeige || self::idAdresse($anzeige, $originalanzeige) !== $id) {
                            return AboRueckgabe::NichtOffen;
                        }
                        $auswahl = $this->adresswahl->auswerten($originalanzeige, $daten);
                        $this->originalanzeigen->aktualisieren($anzeige, $originalanzeige->mitAuswahl($auswahl));
                        $this->entityManager->flush();
                        $gescheitert = Auswahlstand::Gescheitert === $auswahl->stand;
                        $this->logger->info('Ergebnis aus dem Claude-Abo für die Bewerbungsadresse an Anzeige {anzeige}: {ergebnis}.', ['anzeige' => $teile[1], 'ergebnis' => $gescheitert ? 'unbrauchbar' : 'übernommen']);

                        return $gescheitert ? AboRueckgabe::Unbrauchbar : AboRueckgabe::Uebernommen;
                    });
                }
            }
        } elseif (1 === preg_match('/^anzeigetext-(\d+)-\d{14}$/', $id, $teile)) {
            foreach ($this->adressauswahlen->imText($jobsuchender) as $offen) {
                $anzeige = $offen->anzeige;
                $sichtung = $offen->sichtung;
                if ((string) $anzeige->getId() === $teile[1] && self::idText($anzeige, $offen->textlesung) === $id) {
                    return $this->gesperrt($anzeige, function () use ($anzeige, $sichtung, $id, $daten, $teile): AboRueckgabe {
                        $textlesung = $this->textlesungen->lesen($anzeige);
                        if (null === $textlesung || self::idText($anzeige, $textlesung) !== $id) {
                            return AboRueckgabe::NichtOffen;
                        }
                        $auswahl = $this->textwahl->auswerten($sichtung, $daten);
                        $this->textlesungen->speichern($anzeige, $textlesung->mitAuswahl($auswahl));
                        $this->entityManager->flush();
                        $gescheitert = Auswahlstand::Gescheitert === $auswahl->stand;
                        $this->logger->info('Ergebnis aus dem Claude-Abo für den Anzeigentext von Anzeige {anzeige}: {ergebnis}.', ['anzeige' => $teile[1], 'ergebnis' => $gescheitert ? 'unbrauchbar' : 'übernommen']);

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
        foreach ($this->adressauswahlen->von($nur) as $offen) {
            $originalanzeige = $offen->originalanzeige;
            $sichtung = $offen->sichtung;
            $seit = $originalanzeige->auswahl->seit;
            $uebernimmt = $offen->verwaist ? $sichtung : null;
            if (null === $uebernimmt && null === $nur && null !== $seit && $seit->format('Y-m-d H:i:s') <= $grenze->format('Y-m-d H:i:s')
                && !$this->adresseFaellig($sichtung->getJobsuchender(), $seit, $grenze)) {
                // Liegengeblieben: 4 Stunden ohne Ergebnis und über dieses Konto kein einsatzfähiger Weg
                $uebernimmt = $this->adressauswahlen->nachfolger($offen->anzeige, $sichtung);
            }
            if (null !== $uebernimmt) {
                // Übernimmt der Treffer eines anderen freigegebenen Kontos: ab jetzt sein Weg und sein Tageslimit
                $originalanzeige = $this->uebernehmen($offen->anzeige, $originalanzeige, $uebernimmt, $am);
                if (null === $originalanzeige) {
                    continue;
                }
                $sichtung = $uebernimmt;
                $seit = $originalanzeige->auswahl->seit;
            }
            if (null !== $seit && $originalanzeige->auswahl->istFaelligAm($jetzt) && $this->adresseFaellig($sichtung->getJobsuchender(), $seit, $grenze)) {
                $this->bus->dispatch(new AdressauswahlErsatz((int) $offen->anzeige->getId(), $seit));
                ++$ersetzt;
            }
        }
        foreach ($this->adressauswahlen->imText($nur) as $offen) {
            $textlesung = $offen->textlesung;
            $sichtung = $offen->sichtung;
            $seit = $textlesung->auswahl->seit;
            $uebernimmt = $offen->verwaist ? $sichtung : null;
            if (null === $uebernimmt && null === $nur && null !== $seit && $seit->format('Y-m-d H:i:s') <= $grenze->format('Y-m-d H:i:s')
                && !$this->adresseFaellig($sichtung->getJobsuchender(), $seit, $grenze)) {
                $uebernimmt = $this->adressauswahlen->nachfolger($offen->anzeige, $sichtung, static fn (Sichtung $andere): bool => $textlesung->giltFuer($andere->getStellenansicht()->getBeschreibung()));
            }
            if (null !== $uebernimmt) {
                $textlesung = $this->textUebernehmen($offen->anzeige, $textlesung, $uebernimmt, $am);
                if (null === $textlesung) {
                    continue;
                }
                $sichtung = $uebernimmt;
                $seit = $textlesung->auswahl->seit;
            }
            if (null !== $seit && $textlesung->auswahl->istFaelligAm($jetzt) && $this->adresseFaellig($sichtung->getJobsuchender(), $seit, $grenze)) {
                $this->bus->dispatch(new TextlesungErsatz((int) $offen->anzeige->getId(), $seit));
                ++$ersetzt;
            }
        }
        if ($ersetzt > 0) {
            $this->logger->info('{anzahl} Aufträge aus dem Claude-Abo gehen über den API-Key.', ['anzahl' => $ersetzt]);
        }

        return $ersetzt;
    }

    /**
     * Wählt eine ausstehende Bewerbungsadresse über den API-Key (AdressauswahlErsatz): nur, wenn sie noch seit $seit
     * wartet. Der Call läuft außerhalb der Sperre; übernommen wird sein Ergebnis nur, wenn sie danach noch genauso wartet
     * (sonst kam inzwischen das Abo zuvor).
     */
    public function adressauswahlErsetzen(int $anzeigeId, \DateTimeImmutable $seit): void
    {
        $anzeige = $this->entityManager->find(Anzeige::class, $anzeigeId);
        $originalanzeige = null === $anzeige ? null : $this->originalanzeigen->lesen($anzeige);
        if (null === $anzeige || null === $originalanzeige || !self::wartetSeit($originalanzeige, $seit)) {
            return;
        }
        $sichtung = $this->entityManager->find(Sichtung::class, (int) $originalanzeige->auswahl->sichtungId);
        if (null === $sichtung) {
            return;
        }
        $auswahl = $this->adresswahl->waehlen($sichtung, $originalanzeige, ueberApiKey: true);
        $this->gesperrt($anzeige, function () use ($anzeige, $seit, $auswahl): void {
            $frisch = $this->originalanzeigen->lesen($anzeige);
            if (null !== $frisch && self::wartetSeit($frisch, $seit)) {
                $this->originalanzeigen->aktualisieren($anzeige, $frisch->mitAuswahl($auswahl));
                $this->entityManager->flush();
            }
        });
    }

    /**
     * Lässt die KI einen Anzeigentext über den API-Key lesen (TextlesungErsatz, #326): nur, wenn das Lesen noch seit
     * $seit wartet und die KI für den Treffer noch liest (OffeneAdressauswahlen::kannLesen(): er passt, sieht den
     * gelesenen Text, die Stelle ist ausgeschrieben), wie beim Ersatzlauf. Sonst bleibt die Lesung ohne Call offen, bis
     * ein Treffer sie übernimmt. Der Call läuft außerhalb der Sperre; übernommen wird
     * sein Ergebnis nur, wenn es danach noch genauso wartet.
     */
    public function textlesungErsetzen(int $anzeigeId, \DateTimeImmutable $seit): void
    {
        $anzeige = $this->entityManager->find(Anzeige::class, $anzeigeId);
        $textlesung = null === $anzeige ? null : $this->textlesungen->lesen($anzeige);
        if (null === $anzeige || null === $textlesung || !self::wartetSeit($textlesung->auswahl, $seit)) {
            return;
        }
        $sichtung = $this->entityManager->find(Sichtung::class, (int) $textlesung->auswahl->sichtungId);
        if (null === $sichtung || !$this->adressauswahlen->kannLesen($sichtung, $anzeige, $textlesung)) {
            return;
        }
        $auswahl = $this->textwahl->waehlen($sichtung, $textlesung->auswahl, ueberApiKey: true);
        $this->gesperrt($anzeige, function () use ($anzeige, $seit, $auswahl): void {
            $frisch = $this->textlesungen->lesen($anzeige);
            if (null !== $frisch && self::wartetSeit($frisch->auswahl, $seit)) {
                $this->textlesungen->speichern($anzeige, $frisch->mitAuswahl($auswahl));
                $this->entityManager->flush();
            }
        });
    }

    /**
     * Gibt das offene Lesen des Anzeigentexts an $neu (Treffer eines anderen Kontos), wie uebernehmen().
     */
    private function textUebernehmen(Anzeige $anzeige, Textlesung $bisher, Sichtung $neu, \DateTimeImmutable $am): ?Textlesung
    {
        return $this->gesperrt($anzeige, function () use ($anzeige, $bisher, $neu, $am): ?Textlesung {
            $frisch = $this->textlesungen->lesen($anzeige);
            if (null === $frisch || null === $bisher->auswahl->seit || !self::wartetSeit($frisch->auswahl, $bisher->auswahl->seit)
                || $frisch->auswahl->sichtungId !== $bisher->auswahl->sichtungId) {
                return null;
            }
            $uebernommen = $frisch->mitAuswahl(Adressauswahl::offen((int) $neu->getId(), $am));
            $this->textlesungen->speichern($anzeige, $uebernommen);
            $this->entityManager->flush();

            return $uebernommen;
        });
    }

    /**
     * Gibt die offene Auswahl an $neu (Treffer eines anderen Kontos), unter der Sperre und nur, wenn sie frisch gelesen
     * noch genauso für den bisherigen Treffer wartet; null = inzwischen geändert (etwa durch eine Rückgabe aus dem Abo).
     */
    private function uebernehmen(Anzeige $anzeige, Originalanzeige $bisher, Sichtung $neu, \DateTimeImmutable $am): ?Originalanzeige
    {
        return $this->gesperrt($anzeige, function () use ($anzeige, $bisher, $neu, $am): ?Originalanzeige {
            $frisch = $this->originalanzeigen->lesen($anzeige);
            if (null === $frisch || null === $bisher->auswahl->seit || !self::wartetSeit($frisch, $bisher->auswahl->seit)
                || $frisch->auswahl->sichtungId !== $bisher->auswahl->sichtungId) {
                return null;
            }
            $uebernommen = $frisch->mitAuswahl(Adressauswahl::offen((int) $neu->getId(), $am));
            $this->originalanzeigen->aktualisieren($anzeige, $uebernommen);
            $this->entityManager->flush();

            return $uebernommen;
        });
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
    private function gesperrt(Anschreiben|AutomatischeBewerbung|Anzeige $schritt, callable $tun): mixed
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

    /**
     * Die Auswahl der Bewerbungsadresse geht über den API-Key, wenn ein eigener gültiger Key da und das Tageslimit für
     * Anschreiben nicht erreicht ist: bei „API-Key“ sofort, bei „mit Ersatz“ nach 4 Stunden, bei „Claude-Abo“ nie.
     */
    private function adresseFaellig(Jobsuchender $jobsuchender, \DateTimeImmutable $seit, \DateTimeImmutable $grenze): bool
    {
        $ueber = $jobsuchender->wirksamAnschreibenUeber();
        if (AnschreibenUeber::Abo === $ueber
            || (AnschreibenUeber::AboMitErsatz === $ueber && $seit->format('Y-m-d H:i:s') > $grenze->format('Y-m-d H:i:s'))) {
            return false;
        }

        return $this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit()
            && $this->llm->restAnschreibenHeute($jobsuchender) > 0;
    }

    private static function wartetSeit(Originalanzeige|Adressauswahl $auswahl, \DateTimeImmutable $seit): bool
    {
        $auswahl = $auswahl instanceof Originalanzeige ? $auswahl->auswahl : $auswahl;

        return $auswahl->istOffen() && $auswahl->seit?->format('YmdHis') === $seit->format('YmdHis');
    }

    private static function idText(Anzeige $anzeige, Textlesung $textlesung): ?string
    {
        $seit = $textlesung->auswahl->istOffen() ? $textlesung->auswahl->seit : null;

        return null === $seit ? null : \sprintf('anzeigetext-%d-%s', (int) $anzeige->getId(), $seit->format('YmdHis'));
    }

    private static function idAdresse(Anzeige $anzeige, Originalanzeige $originalanzeige): ?string
    {
        $seit = $originalanzeige->auswahl->istOffen() ? $originalanzeige->auswahl->seit : null;

        return null === $seit ? null : \sprintf('adresse-%d-%s', (int) $anzeige->getId(), $seit->format('YmdHis'));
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

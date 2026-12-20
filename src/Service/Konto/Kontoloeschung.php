<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Message\LoeschmailSenden;
use App\Message\NeuesSichten;
use App\Repository\AbfrageAnzeigeRepository;
use App\Repository\AbfrageHerkunftRepository;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Repository\QuellenLaufRepository;
use App\Repository\SuchprofilRepository;
use App\Repository\VorschlagZumTrennenRepository;
use App\Security\SessionsEinesKontos;
use App\Service\Ba\BaAbfragen;
use App\Service\Ba\BaNormalisierung;
use App\Service\KiFreigabe\KiFreigaben;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * „Konto löschen“ mit Löschfrist (Konzept § 4.1, ADR 0007 E5, Glossar „Löschfrist“).
 *
 * Der Antrag (beantragen) beginnt die Löschfrist von 7 Tagen: Das Konto ruht, alle seine Sitzungen sind ungültig
 * und aus der Tabelle `sessions` entfernt, und eine Mail nennt den Löschtermin und den Link „Löschung abbrechen“. Der Link trägt ein zufälliges Token, von
 * dem nur der Hash gespeichert ist, gilt bis zum Löschtermin und einmal. Der Abruf des Links allein ändert nichts
 * (istAbbrechbar); abgebrochen wird erst mit dem Knopf auf seiner Seite (abbrechen), sonst höbe der Link-Scanner
 * eines Postfachs die Löschung auf. Ein täglicher Task löscht fällige Konten endgültig (faelligeLoeschen).
 *
 * Ohne eingerichteten Mailversand nimmt beantragen keinen Antrag an (Entscheidung des PO vom 12.12.2026): Der Link
 * käme nie an, und die Löschung ließe sich nicht mehr abbrechen.
 *
 * Wie beim Bestätigungslink entsteht das Token erst im Worker, unmittelbar vor dem Versand der Mail
 * (mailVerschicken): Die Message dorthin trägt nur die ID des Links.
 */
final readonly class Kontoloeschung
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private JobsuchenderRepository $jobsuchende,
        private KontoLinkRepository $links,
        private SuchprofilRepository $suchprofile,
        private QuellenLaufRepository $quellenLaeufe,
        private AbfrageAnzeigeRepository $abfrageAnzeigen,
        private AbfrageHerkunftRepository $herkunft,
        private Loeschmail $mail,
        private Mailversand $mailversand,
        private MessageBusInterface $bus,
        private UserPasswordHasherInterface $passwordHasher,
        private SessionsEinesKontos $sessions,
        private KiFreigaben $kiFreigaben,
        private VorschlagZumTrennenRepository $vorschlaegeZumTrennen,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Der letzte Admin kann sein Konto nicht löschen: ein Admin, neben dem kein anderer bestätigter Admin außerhalb
     * der Löschfrist bleibt.
     */
    public function istLetzterAdmin(Jobsuchender $jobsuchender): bool
    {
        return $jobsuchender->istAdmin() && !$this->jobsuchende->gibtEsAnderenAdmin($jobsuchender);
    }

    /**
     * Ohne eingerichteten Mailversand nimmt beantragen keinen Antrag an.
     */
    public function istMailversandEingerichtet(): bool
    {
        return $this->mailversand->istEingerichtet();
    }

    /**
     * Beantragt die Löschung des Kontos: Die Löschfrist beginnt jetzt, und der Worker schickt die Mail mit dem
     * Löschtermin und dem Link „Löschung abbrechen“.
     *
     * Alle Sitzungen des Kontos werden ungültig, wie beim Passwort-Reset: Das Passwort bleibt dasselbe, bekommt aber
     * einen neuen Hash, und jede Sitzung trägt einen Hash des alten (Jobsuchender::__serialize). Symfony meldet sie
     * bei der nächsten Anfrage ab. Das gilt auch dann noch, wenn die Löschung später abgebrochen wird.
     *
     * Die Sessions des Kontos verschwinden zudem sofort aus der Tabelle `sessions`: Sie enthalten den serialisierten
     * Jobsuchenden mit E-Mail und Wohnort und blieben sonst bis zum Ablauf ihrer Lebensdauer (14 Tage) stehen, also
     * über die endgültige Löschung hinaus (SessionsEinesKontos).
     *
     * @return bool false, wenn das Passwort nicht stimmt oder das Konto schon in der Löschfrist ist; nichts geändert
     *
     * @throws LetzterAdmin     wenn der letzte Admin sein Konto löschen will; nichts geändert
     * @throws MailversandFehlt wenn kein Mailversand eingerichtet ist und die Mail mit dem Link nie ankäme; nichts
     *                          geändert (Entscheidung des PO vom 12.12.2026)
     */
    public function beantragen(Jobsuchender $jobsuchender, #[\SensitiveParameter] string $passwort): bool
    {
        $id = $jobsuchender->getId() ?? throw new \LogicException('Nur ein gespeichertes Konto lässt sich löschen.');
        if (!$this->istMailversandEingerichtet()) {
            throw new MailversandFehlt();
        }

        // Das Ergebnis verlässt die Transaktion als Wert: Eine Ausnahme darin schlösse den EntityManager.
        $ergebnis = $this->entityManager->wrapInTransaction(function () use ($id, $passwort): string {
            $konto = $this->jobsuchende->findeUndSperreMitAdmins($id);
            if (null === $konto || !$konto->istBestaetigt() || $konto->istInLoeschfrist()) {
                return 'abgelehnt';
            }
            if ($this->istLetzterAdmin($konto)) {
                return 'letzter_admin';
            }
            if (!$this->passwordHasher->isPasswordValid($konto, $passwort)) {
                return 'abgelehnt';
            }

            $jetzt = $this->clock->now();
            $konto->loeschungBeantragen($jetzt);
            $konto->setPasswort($this->passwordHasher->hashPassword($konto, $passwort));
            $this->sessions->loeschen([$id]);

            $this->links->loeschen($konto, KontoLinkZweck::LoeschungAbbrechen);
            // Platzhalter: der Hash eines Tokens, das sofort verworfen wird. Bis der Worker das Token der Mail
            // erzeugt, lässt sich der Link deshalb mit nichts einlösen.
            $link = new KontoLink(
                $konto,
                KontoLinkZweck::LoeschungAbbrechen,
                KontoLink::hashFuer(self::neuesToken()),
                $jetzt,
                $konto->getLoeschtermin() ?? throw new \LogicException('Ein Konto in der Löschfrist hat einen Löschtermin.'),
            );
            $this->entityManager->persist($link);
            $this->entityManager->flush();

            $this->bus->dispatch(new LoeschmailSenden($link->getId() ?? throw new \LogicException('Der Link hat nach dem Speichern keine ID.')));

            return 'beantragt';
        });

        if ('letzter_admin' === $ergebnis) {
            throw new LetzterAdmin();
        }

        return 'beantragt' === $ergebnis;
    }

    /**
     * Läuft im Worker: erzeugt das Token des Links, speichert dessen Hash und verschickt die Mail mit dem Link.
     * Gilt der Link nicht mehr (Löschung abgebrochen, Löschtermin vorbei), geht keine Mail raus.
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
     * Ob das Token aus einem Link die Löschung jetzt abbrechen könnte. Prüft nur und ändert nichts: Das ist der
     * Abruf des Links aus der Mail, den auch der Link-Scanner eines Postfachs macht.
     */
    public function istAbbrechbar(string $token): bool
    {
        $link = $this->links->findeMitToken($token, KontoLinkZweck::LoeschungAbbrechen);

        return null !== $link && $this->giltNoch($link);
    }

    /**
     * Bricht die Löschung mit dem Token aus dem Link ab: Das Konto ist nicht mehr in der Löschfrist, der Link gilt
     * nicht mehr. Was in der Löschfrist nicht gesichtet wurde, holt ein neues Sichten im Worker nach; die Abfragen
     * des Kontos laufen mit dem nächsten Lauf wieder.
     *
     * @return bool false, wenn es den Link nicht gibt, er abgelaufen oder schon eingelöst ist
     */
    public function abbrechen(string $token): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($token): bool {
            $link = $this->links->findeMitToken($token, KontoLinkZweck::LoeschungAbbrechen);
            if (null === $link) {
                return false;
            }
            // Zwei gleichzeitige Anfragen lösen den Link nur einmal ein.
            $this->entityManager->lock($link, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($link);

            if (!$this->giltNoch($link)) {
                return false;
            }

            $konto = $link->getJobsuchender();
            $konto->loeschungAbbrechen();
            $link->einloesen($this->clock->now());
            $this->entityManager->flush();

            $this->bus->dispatch(new NeuesSichten($konto->getId() ?? throw new \LogicException('Das Konto hat eine ID.')));

            return true;
        });
    }

    /**
     * Löscht die Konten endgültig, deren Löschfrist abgelaufen ist (täglicher Task). Mit dem Konto verschwinden
     * Kandidatenprofil, Suchprofile, Sichtungen mit Verlauf und Bewertungen, API-Key, LLM-Verbrauch, seine
     * manuellen Anzeigen und alle Links (JobsuchenderRepository::loescheBeantragtBis), dazu seine Sessions in der
     * Tabelle `sessions`, falls seit dem Antrag doch eine entstanden ist (SessionsEinesKontos). Stellen und die
     * Anzeigen anderer Quellen bleiben.
     *
     * Dazu verschwinden die Suchdaten des Kontos (ADR 0007, „Suchdaten nach der Löschung“; vom PO am 11.12.2026
     * entschieden): die Einträge in `QuellenLauf` und `AbfrageAnzeige`, deren Abfrage nur aus Suchprofilen dieses
     * Kontos stammt. Aus seinen Suchprofilen stammt eine Abfrage, wenn sie heute aus einem davon hervorgeht (aktiv
     * oder inaktiv) oder ein früherer BA-Lauf sie für dieses Konto gemerkt hat (AbfrageHerkunft; auch aus geänderten
     * oder gelöschten Suchprofilen und nach geändertem Wohnort, #182). Abfragen, die auf eine dieser Arten auch von
     * einem verbleibenden Konto stammen, bleiben samt ihren Einträgen, ebenso Einträge, deren Abfrage von keinem
     * Konto bekannt ist.
     *
     * Vorschläge zum Trennen (#234): Die offenen des Kontos verschwinden, die entschiedenen bleiben ohne Bezug zu ihm.
     *
     * KI-Freigaben (ADR 0008): Die Freigabe des gelöschten Jobsuchenden verschwindet mit ihm. Die Freigaben eines
     * gelöschten Admins enden; ihre Jobsuchenden bekommen die Mail wie beim Ausschalten und können neu anfragen.
     *
     * Leert den EntityManager, wenn etwas gelöscht wurde; vorher geladene Entitäten sind danach nicht mehr verwaltet.
     *
     * @return int Zahl der gelöschten Konten
     */
    public function faelligeLoeschen(): int
    {
        $grenze = $this->clock->now()->modify(\sprintf('-%d days', Jobsuchender::LOESCHFRIST_TAGE));

        return \count($this->endgueltigLoeschen(
            fn (): array => $this->jobsuchende->idsBeantragtBis($grenze),
            fn (): array => $this->jobsuchende->loescheBeantragtBis($grenze),
        ));
    }

    /**
     * Löscht wartende Konten sofort endgültig, ohne Löschfrist (abgelehnt oder nach Ablauf der Zulassungsfrist, #198),
     * mit allem, was auch faelligeLoeschen() entfernt. Konten, die nicht mehr warten oder in der Löschfrist sind,
     * bleiben.
     *
     * Leert den EntityManager, wenn etwas gelöscht wurde; vorher geladene Entitäten sind danach nicht mehr verwaltet.
     *
     * @param list<int> $ids
     *
     * @return list<int> IDs der gelöschten Konten
     */
    public function wartendeLoeschen(array $ids): array
    {
        return $this->endgueltigLoeschen(
            // Nur Konten, die wirklich noch warten: Die Freigaben eines Admins, der nicht wartet, enden nicht.
            fn (): array => $this->jobsuchende->wartendeSperren($ids),
            fn (array $wartende): array => $this->jobsuchende->loescheWartende($wartende),
        );
    }

    /**
     * Gemeinsamer Ablauf der endgültigen Löschung (siehe faelligeLoeschen()) in einer Transaktion.
     *
     * @param \Closure(): list<int>          $faellige welche Konten gelöscht werden sollen (für die KI-Freigaben ihrer Admins)
     * @param \Closure(list<int>): list<int> $loeschen löscht die Konten (bekommt die von $faellige) und liefert die IDs
     *                                                 der gelöschten
     *
     * @return list<int> IDs der gelöschten Konten
     */
    private function endgueltigLoeschen(\Closure $faellige, \Closure $loeschen): array
    {
        $geloeschteIds = $this->entityManager->wrapInTransaction(function () use ($faellige, $loeschen): array {
            // Vor dem Löschen lesen: Mit dem Konto verschwinden seine Suchprofile und die gemerkte Herkunft seiner
            // Abfragen (ON DELETE CASCADE).
            $suchprofile = $this->suchprofile->alleMitJobsuchendem();
            $herkunft = $this->herkunft->schluesselJeKonto(BaNormalisierung::QUELLE);

            // Ebenfalls vorher: Die Freigaben fälliger Admins enden mit Mail, statt nur ihren Admin zu verlieren.
            $faelligeIds = $faellige();
            $this->kiFreigaben->beiLoeschungDerAdmins($faelligeIds, $faelligeIds);
            $this->entityManager->flush();

            // Offene Vorschläge zum Trennen verschwinden mit dem Konto; entschiedene bleiben ohne Bezug zum
            // Jobsuchenden (ON DELETE SET NULL, Konzept § 4.1, #234). Danach ließen sie sich nicht mehr zuordnen.
            $this->vorschlaegeZumTrennen->offeneLoeschenDer($faelligeIds);

            $geloeschteIds = $loeschen($faelligeIds);
            if ([] === $geloeschteIds) {
                return [];
            }
            $this->sessions->loeschen($geloeschteIds);

            $faelligeProfile = [];
            $bleibendeProfile = [];
            foreach ($suchprofile as $suchprofil) {
                if (\in_array($suchprofil->getJobsuchender()->getId(), $geloeschteIds, true)) {
                    $faelligeProfile[] = $suchprofil;
                } else {
                    $bleibendeProfile[] = $suchprofil;
                }
            }
            $herkunftFaellig = [];
            $herkunftBleibend = [];
            foreach ($herkunft as $eintrag) {
                if (\in_array($eintrag['jobsuchenderId'], $geloeschteIds, true)) {
                    $herkunftFaellig[] = $eintrag['schluessel'];
                } else {
                    $herkunftBleibend[] = $eintrag['schluessel'];
                }
            }

            $nurDerGeloeschten = array_values(array_diff(
                array_unique([...BaAbfragen::schluesselAuchInaktiver($faelligeProfile), ...$herkunftFaellig]),
                BaAbfragen::schluesselAuchInaktiver($bleibendeProfile),
                $herkunftBleibend,
            ));
            $this->quellenLaeufe->loescheDerAbfragen(BaNormalisierung::QUELLE, $nurDerGeloeschten);
            $this->abfrageAnzeigen->loescheDerAbfragen(BaNormalisierung::QUELLE, $nurDerGeloeschten);

            return $geloeschteIds;
        });

        if ([] !== $geloeschteIds) {
            $this->entityManager->clear();
        }

        return $geloeschteIds;
    }

    private function giltNoch(KontoLink $link): bool
    {
        return KontoLinkZweck::LoeschungAbbrechen === $link->getZweck()
            && $link->istGueltig($this->clock->now())
            && $link->getJobsuchender()->istInLoeschfrist();
    }

    /**
     * 32 zufällige Bytes, als base64url 43 Zeichen.
     */
    private static function neuesToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}

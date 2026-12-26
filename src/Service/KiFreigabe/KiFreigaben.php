<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeStand;
use App\Entity\KiFunktion;
use App\Repository\KiFreigabeAnfrageRepository;
use App\Repository\KiFreigabeRepository;
use App\Service\Konto\Mailversand;
use App\Service\Llm\LlmWegwahl;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * KI-Freigabe durch den Admin (ADR 0008, Entscheidungen des PO vom 14.12.2026 und 26.12.2026): Ein Admin gibt einem
 * Jobsuchenden in der Kontenliste seinen eigenen API-Key frei, je Funktion einzeln (KiFunktion, #287), mit einem
 * gemeinsamen Tageslimit für Bewerten und Vorausfüllen (vorbelegt mit LLM_TAGESLIMIT) und einem eigenen für Anschreiben
 * (vorbelegt mit 5, #288). Jede Funktion wirkt erst nach der Zustimmung des
 * Jobsuchenden zu genau dieser Funktion; eine später dazugeschaltete wartet auf eine neue Zustimmung, die übrigen
 * laufen weiter. Der Jobsuchende kann das Tageslimit nur senken und jede Funktion einzeln oder die ganze Freigabe
 * jederzeit beenden. Ein Admin ändert und beendet nur seine eigenen Freigaben.
 *
 * Mails: Erteilen und Ausschalten der ganzen Freigabe durch den Admin schicken dem Jobsuchenden eine Mail, ebenso das
 * Ende mit der endgültigen Löschung des Admins; ohne eingerichteten Mailversand geht keine raus, geschaltet wird
 * trotzdem. Einzelne Funktionen umschalten schickt keine Mail, ebenso wenig alles, was der Jobsuchende selbst tut.
 *
 * Anfragen (#197): Hat der Jobsuchende die Freigabe angefragt, gilt das als Zustimmung zu allen Funktionen, die der
 * Admin daraufhin erteilt und die der Hinweis beim Anfragen nannte; sie sind sofort zugestimmt, und die Mail kommt
 * ohne Zustimmungsschritt. Eine Anfrage von vor #288 nannte Anschreiben nicht: Anschreiben warten dann auf eine eigene
 * Zustimmung. Erteilt der Admin darauf nur Anschreiben, wirkt nichts sofort, und Meldung und Mail laufen wie ohne
 * Anfrage, mit dem Schritt zur Zustimmung. Mit dem Erteilen verschwindet die Anfrage, auch eine abgelehnte.
 */
final readonly class KiFreigaben
{
    public const string FUNKTION_BEENDET = 'funktion';
    public const string FREIGABE_BEENDET = 'freigabe';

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
     * Vorbelegung des Tageslimits für Anschreiben beim Freigeben (#288).
     */
    public function standardTageslimitAnschreiben(): int
    {
        return KiFreigabe::STANDARD_TAGESLIMIT_ANSCHREIBEN;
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

    /**
     * Zustand der ganzen Freigabe (ohne Funktion) oder einer Funktion.
     */
    public function stand(?KiFreigabe $freigabe, ?KiFunktion $funktion = null): KiFreigabeStand
    {
        return $this->wegwahl->stand($freigabe, $funktion);
    }

    /**
     * @return array<string, KiFreigabeStand> Wert der KiFunktion → Zustand
     */
    public function staende(?KiFreigabe $freigabe): array
    {
        return $this->wegwahl->staende($freigabe);
    }

    /**
     * Der Admin speichert die Funktionen und das Tageslimit der Freigabe für den Jobsuchenden: erteilt sie neu, ändert
     * Funktionen und Tageslimit seiner Freigabe oder beendet sie, wenn keine Funktion mehr angehakt ist. Ohne Funktion
     * und ohne offene Freigabe ändert sich nichts.
     *
     * @param list<KiFunktion> $funktionen            die angehakten Funktionen
     * @param int|null         $tageslimitAnschreiben Tageslimit für Anschreiben; null = beim Erteilen 5, sonst
     *                                                unverändert
     *
     * @throws FremdeKiFreigabe          wenn ein anderer Admin dem Jobsuchenden schon freigegeben hat; nichts geändert
     * @throws GleichzeitigeKiFreigabe   wenn ein anderer Admin im selben Moment freigegeben hat; nichts geändert, keine
     *                                   Mail. Der EntityManager ist danach geschlossen.
     * @throws \InvalidArgumentException wenn $admin kein Admin ist, beide dasselbe Konto sind oder ein Tageslimit
     *                                   negativ ist
     */
    public function schalten(Jobsuchender $admin, Jobsuchender $jobsuchender, array $funktionen, int $tageslimit, ?int $tageslimitAnschreiben = null): KiFreigabeSchaltung
    {
        if (!$admin->istAdmin()) {
            throw new \InvalidArgumentException('Nur ein Admin kann die KI freigeben.');
        }
        if ($admin->getId() === $jobsuchender->getId()) {
            throw new \InvalidArgumentException('Für das eigene Konto gibt es keine KI-Freigabe.');
        }
        if ($tageslimit < 0 || (null !== $tageslimitAnschreiben && $tageslimitAnschreiben < 0)) {
            throw new \InvalidArgumentException('Das Tageslimit ist eine ganze Zahl ab 0.');
        }

        $jetzt = $this->uhr->now();
        $zeile = $this->freigaben->vonJobsuchendem($jobsuchender);
        $offen = null !== $zeile && !$zeile->istBeendet() ? $zeile : null;
        if (null !== $offen && !$offen->istVon($admin)) {
            throw new FremdeKiFreigabe($offen);
        }

        $funktionen = array_values(array_filter(KiFunktion::cases(), static fn (KiFunktion $funktion): bool => \in_array($funktion, $funktionen, true)));
        if ([] === $funktionen) {
            if (null === $offen) {
                return new KiFreigabeSchaltung(KiFreigabeSchaltung::UNVERAENDERT, false);
            }
            $offen->beenden($jetzt);
            $this->entityManager->flush();

            return new KiFreigabeSchaltung(KiFreigabeSchaltung::AUSGESCHALTET, $this->mailSchicken(fn () => $this->mail->beendet($jobsuchender)));
        }

        if (null !== $offen) {
            $tageslimitVorher = $offen->getTageslimit();
            $tageslimitAnschreibenVorher = $offen->getTageslimitAnschreiben();
            $offen->tageslimitAendern($tageslimit);
            if (null !== $tageslimitAnschreiben) {
                $offen->tageslimitAnschreibenAendern($tageslimitAnschreiben);
            }
            [$dazu, $weg] = $offen->funktionenSetzen($funktionen, $jetzt);
            $this->entityManager->flush();

            return new KiFreigabeSchaltung(
                KiFreigabeSchaltung::GEAENDERT,
                false,
                funktionen: $funktionen,
                dazu: $dazu,
                weg: $weg,
                tageslimitGeaendert: $tageslimitVorher !== $tageslimit,
                tageslimitAnschreibenGeaendert: $tageslimitAnschreibenVorher !== $offen->getTageslimitAnschreiben(),
            );
        }

        $tageslimitAnschreiben ??= KiFreigabe::STANDARD_TAGESLIMIT_ANSCHREIBEN;
        if (null === $zeile) {
            $zeile = new KiFreigabe($jobsuchender, $admin, $tageslimit, $funktionen, $jetzt, $tageslimitAnschreiben);
            $this->entityManager->persist($zeile);
        } else {
            $zeile->neuErteilen($admin, $tageslimit, $funktionen, $jetzt, $tageslimitAnschreiben);
        }
        // Eine offene Anfrage gilt als Zustimmung (#197) zu den Funktionen, die ihr Hinweis nannte (#288); erledigt ist
        // mit dem Erteilen jede Anfrage
        $anfrage = $this->anfragen->vonJobsuchendem($jobsuchender);
        $angefragt = null !== $anfrage && $anfrage->istOffen()
            // Wirkt davon nichts sofort (nur Anschreiben auf eine Anfrage von vor #288), läuft alles wie ohne Anfrage
            && [] !== $zeile->zustimmen(array_values(array_filter($funktionen, static fn (KiFunktion $funktion): bool => KiFunktion::Anschreiben !== $funktion || $anfrage->nenntAnschreiben())), $jetzt);
        $wartend = $angefragt ? $zeile->wartendeFunktionen() : [];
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
            $this->mailSchicken(fn () => $this->mail->erteilt($jobsuchender, $tageslimit, $funktionen, $angefragt, $tageslimitAnschreiben, $wartend)),
            $angefragt,
            $funktionen,
            wartend: $wartend,
        );
    }

    /**
     * Der Jobsuchende stimmt nach dem Hinweis zur Datenweitergabe den Funktionen zu, die der Hinweis gezeigt hat; erst
     * danach laufen sie. Hat der Admin inzwischen eine weitere freigegeben, wartet diese weiter.
     *
     * @param list<KiFunktion> $gezeigt die Funktionen aus dem Hinweis
     *
     * @return list<KiFunktion>|null die Funktionen, denen er damit zugestimmt hat; null ohne offene Freigabe
     */
    public function zustimmen(Jobsuchender $jobsuchender, array $gezeigt): ?array
    {
        $freigabe = $this->offeneVon($jobsuchender);
        if (null === $freigabe) {
            return null;
        }
        $neu = $freigabe->zustimmen($gezeigt, $this->uhr->now());
        $this->entityManager->flush();

        return $neu;
    }

    /**
     * Der Jobsuchende nimmt eine Funktion aus der Freigabe (lehnt sie ab oder beendet sie), ohne Mail. War es die
     * letzte, endet die ganze Freigabe wie bei „Freigabe beenden“.
     *
     * @return self::FUNKTION_BEENDET|self::FREIGABE_BEENDET|null null, wenn die Funktion nicht freigegeben war oder es
     *                                                            keine offene Freigabe gibt
     */
    public function funktionBeendenDurchJobsuchenden(Jobsuchender $jobsuchender, KiFunktion $funktion): ?string
    {
        $freigabe = $this->offeneVon($jobsuchender);
        if (null === $freigabe || !$freigabe->hatFunktion($funktion)) {
            return null;
        }
        if ([$funktion] === $freigabe->funktionen()) {
            $this->entityManager->remove($freigabe);
            $this->entityManager->flush();

            return self::FREIGABE_BEENDET;
        }
        $freigabe->funktionEntfernen($funktion);
        $this->entityManager->flush();

        return self::FUNKTION_BEENDET;
    }

    /**
     * Der Jobsuchende beendet die ganze Freigabe selbst (auch vor der Zustimmung), ohne Mail. Danach kann der Admin neu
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
     * Der Jobsuchende senkt das Tageslimit für Anschreiben seiner Freigabe (#288); null = wieder das des Admins.
     *
     * @return bool false, wenn es keine offene Freigabe gibt
     *
     * @throws \InvalidArgumentException wenn der Wert über dem Tageslimit für Anschreiben des Admins liegt
     */
    public function tageslimitAnschreibenSenken(Jobsuchender $jobsuchender, ?int $tageslimit): bool
    {
        $freigabe = $this->offeneVon($jobsuchender);
        if (null === $freigabe) {
            return false;
        }
        $freigabe->tageslimitAnschreibenSenken($tageslimit);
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

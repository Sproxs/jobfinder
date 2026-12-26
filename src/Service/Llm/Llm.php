<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Repository\LlmVerbrauchRepository;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Der einzige Weg zu einem LLM-Call (Konzept § 4.6, ADR 0006, ADR 0008): wählt den API-Key und prüft das
 * Tageslimit des Jobsuchenden, für den der Call ist, schickt den Call mit dem gewählten Key an den Anbieter und
 * protokolliert jeden Call als LlmVerbrauch samt der Herkunft des Keys, auch wenn die Antwort unbrauchbar ist. Kam
 * keine Antwort (Netz- oder HTTP-Fehler), steht der Call mit 0 Tokens und dem eingestellten Modell im Protokoll.
 *
 * - **API-Key:** 1. der gültige eigene Key des Jobsuchenden, sonst 2. bei aktiver KI-Freigabe genau der Funktion des
 *   Calls (KiFunktion::fuerZweck(), #287; die Testanfrage über jede aktive Funktion) der gültige Key des
 *   freigebenden Admins, sonst findet kein Call statt (LlmFehler „nicht eingerichtet“ mit dem Hinweis aus LlmWeg,
 *   LlmWegwahl). Entschlüsselt wird erst unmittelbar vor dem Call. Meldet Anthropic 401/403, wird der benutzte Key
 *   als ungültig markiert (K5), beim Key des Admins also für ihn und alle seine Freigaben.
 * - **Löschfrist:** Für ein Konto in der Löschfrist findet kein Call statt (ADR 0007 E5), mit demselben Fehler wie
 *   ohne Key.
 * - **Tageslimit:** Beim eigenen Key zählen die Calls des Jobsuchenden im Kalendertag (Europe/Berlin) über alle
 *   Zwecke gegen seinen eigenen Wert aus den Einstellungen, sonst LLM_TAGESLIMIT (K3). Über die KI-Freigabe zählen
 *   seine Calls über den Key eines Admins gegen das eine Tageslimit der Freigabe (oder seinen kleineren Wert), für
 *   alle Funktionen zusammen. 0 heißt kein Call.
 * - **Anschreiben** (Konzept § 4.11): Calls für Anschreiben (LlmZweck::fuerAnschreiben()) laufen nur mit dem gültigen
 *   eigenen Key, nie über die KI-Freigabe, und zählen gegen ein eigenes Tageslimit (eigener Wert, sonst
 *   LLM_TAGESLIMIT_ANSCHREIBEN); für das Tageslimit oben zählen sie nicht, und umgekehrt.
 * - **Guthaben** (K5, #285): Meldet Anthropic aufgebrauchtes Guthaben, steht der Call als abgelehnt im Protokoll (zählt
 *   für kein Tageslimit), und über diesen Key gehen eine Stunde lang keine Calls fürs Bewerten (und die Testanfrage)
 *   mehr raus, auch über Mitternacht: beim Key eines Admins also auch für ihn und alle seine Freigaben. Was der
 *   Jobsuchende selbst anstößt (LlmZweck::fragtTrotzGuthabenpauseAn()), fragt trotzdem an. Ein gelungener Call über
 *   den Key hebt die Pause auf, eine erneute Ablehnung beginnt die Stunde neu. Die Pause steht nur im Cache
 *   `llm_guthaben.cache`, gilt nur für den Key, für den sie entstand (ein neu hinterlegter hat keine, auch in einem
 *   anderen Prozess mit eigenem Cache), und geht sie verloren, kostet das höchstens einen weiteren abgelehnten Call.
 */
final readonly class Llm
{
    /** So lange gehen nach einer Ablehnung wegen Guthaben über den Key keine Calls fürs Bewerten raus (#285) */
    public const int GUTHABEN_PAUSE_SEKUNDEN = 3600;

    public const string ANSCHREIBEN_NUR_EIGENER_KEY = 'Anschreiben brauchen einen gültigen eigenen API-Key; über die KI-Freigabe des Betreibers laufen sie nicht.';

    public function __construct(
        private LlmAnbieter $anbieter,
        private LlmVerbrauchRepository $verbrauch,
        private ApiKeyZugang $zugang,
        private LlmWegwahl $wegwahl,
        private CacheItemPoolInterface $llmGuthabenCache,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
        #[Autowire(env: 'int:LLM_TAGESLIMIT')]
        private int $standardTageslimit,
        #[Autowire(env: 'int:LLM_TAGESLIMIT_ANSCHREIBEN')]
        private int $standardTageslimitAnschreiben = 20,
        #[Autowire(env: 'LLM_MODELL_ANSCHREIBEN')]
        private string $modellAnschreiben = 'claude-sonnet-5-5',
    ) {
    }

    /**
     * Das Modell für Anschreiben (LLM_MODELL_ANSCHREIBEN), global wie LLM_MODELL.
     */
    public function modellAnschreiben(): string
    {
        return trim($this->modellAnschreiben);
    }

    /**
     * LLM_TAGESLIMIT_ANSCHREIBEN: gilt für jeden Jobsuchenden ohne eigenes Tageslimit für Anschreiben.
     */
    public function standardTageslimitAnschreiben(): int
    {
        return $this->standardTageslimitAnschreiben;
    }

    /**
     * Das Tageslimit für Anschreiben: eigener Wert aus den Einstellungen, sonst LLM_TAGESLIMIT_ANSCHREIBEN.
     */
    public function tageslimitAnschreiben(Jobsuchender $jobsuchender): int
    {
        return $jobsuchender->getTageslimitAnschreiben() ?? $this->standardTageslimitAnschreiben;
    }

    /**
     * Calls des Jobsuchenden für Anschreiben im heutigen Kalendertag (Europe/Berlin).
     */
    public function callsAnschreibenHeute(Jobsuchender $jobsuchender): int
    {
        return $this->verbrauch->anzahlSeit(Kalendertag::beginn($this->uhr->now()), $jobsuchender, nurZwecke: LlmZweck::fuerAnschreiben());
    }

    /**
     * Calls für Anschreiben, die heute noch gehen, bevor das Tageslimit für Anschreiben erreicht ist.
     */
    public function restAnschreibenHeute(Jobsuchender $jobsuchender): int
    {
        return max(0, $this->tageslimitAnschreiben($jobsuchender) - $this->callsAnschreibenHeute($jobsuchender));
    }

    /**
     * Ob für den Jobsuchenden Anschreiben möglich sind: nur mit gültigem eigenem Key (nicht über die KI-Freigabe).
     */
    public function istFuerAnschreibenEingerichtet(Jobsuchender $jobsuchender): bool
    {
        return $this->zugang->zustand($jobsuchender)->istBereit();
    }

    /**
     * Über welchen Key die Calls des Jobsuchenden für die Funktion gerade laufen, mit Hinweis, falls über keinen.
     *
     * @param KiFunktion|null $funktion null = jede aktive Funktion der KI-Freigabe (nur die Testanfrage)
     */
    public function zustand(Jobsuchender $jobsuchender, ?KiFunktion $funktion = KiFunktion::Bewerten): LlmWeg
    {
        return $this->wegwahl->weg($jobsuchender, $funktion);
    }

    /**
     * Ob für den Jobsuchenden Calls für die Funktion möglich sind: eigener gültiger Key oder aktive KI-Freigabe dieser
     * Funktion.
     */
    public function istEingerichtet(Jobsuchender $jobsuchender, ?KiFunktion $funktion = KiFunktion::Bewerten): bool
    {
        return $this->zustand($jobsuchender, $funktion)->istBereit();
    }

    public function modell(): string
    {
        return $this->anbieter->modell();
    }

    /**
     * LLM_TAGESLIMIT: gilt für jeden Jobsuchenden ohne eigenes Tageslimit.
     */
    public function standardTageslimit(): int
    {
        return $this->standardTageslimit;
    }

    /**
     * Das Tageslimit, das für die nächsten Calls des Jobsuchenden gilt: über die KI-Freigabe das der Freigabe (oder
     * sein kleinerer Wert), sonst sein eigener Wert aus den Einstellungen bzw. LLM_TAGESLIMIT.
     */
    public function tageslimit(Jobsuchender $jobsuchender, ?KiFunktion $funktion = KiFunktion::Bewerten): int
    {
        $weg = $this->zustand($jobsuchender, $funktion);

        return $weg->istUeberFreigabe() && null !== $weg->freigabe ? $weg->freigabe->wirksamesTageslimit() : $this->eigenesTageslimit($jobsuchender);
    }

    /**
     * Das Tageslimit für Calls mit dem eigenen Key: eigener Wert aus den Einstellungen, sonst LLM_TAGESLIMIT.
     */
    public function eigenesTageslimit(Jobsuchender $jobsuchender): int
    {
        return $jobsuchender->getTageslimit() ?? $this->standardTageslimit;
    }

    /**
     * Calls des Jobsuchenden im heutigen Kalendertag (Europe/Berlin), alle Keys und alle Zwecke außer Anschreiben
     * (die haben ihr eigenes Tageslimit).
     */
    public function callsHeute(Jobsuchender $jobsuchender): int
    {
        return $this->verbrauch->anzahlSeit(Kalendertag::beginn($this->uhr->now()), $jobsuchender, ohneZwecke: LlmZweck::fuerAnschreiben());
    }

    /**
     * Calls des Jobsuchenden im heutigen Kalendertag über den Key eines Admins (KI-Freigabe).
     */
    public function callsUeberAdminHeute(Jobsuchender $jobsuchender): int
    {
        return $this->verbrauch->anzahlSeit(Kalendertag::beginn($this->uhr->now()), $jobsuchender, LlmKeyHerkunft::Admin);
    }

    /**
     * Calls, die heute für den Jobsuchenden noch gehen, bevor das Tageslimit seines Wegs für die Funktion erreicht ist.
     */
    public function restHeute(Jobsuchender $jobsuchender, ?KiFunktion $funktion = KiFunktion::Bewerten): int
    {
        return $this->restHeuteAuf($jobsuchender, $this->zustand($jobsuchender, $funktion));
    }

    /**
     * Ob das Guthaben hinter dem Key, über den die Calls des Jobsuchenden laufen, als aufgebraucht gilt (Tagesmail,
     * #265, #285): Der letzte Call über diesen Key seit seinem Hinterlegen wurde wegen Guthaben abgelehnt. Steht in der
     * Datenbank, gilt also auch nach dem Ende der Pause und in jedem Prozess, bis ein Call über den Key gelingt.
     */
    public function guthabenAufgebraucht(Jobsuchender $jobsuchender, ?KiFunktion $funktion = KiFunktion::Bewerten): bool
    {
        $keyInhaber = $this->zustand($jobsuchender, $funktion)->keyInhaber ?? $jobsuchender;
        $hinterlegtAm = $keyInhaber->getApiKeyHinterlegtAm();

        return null !== $hinterlegtAm && $this->verbrauch->letzterCallUeberKeyWegenGuthabenAbgelehnt($keyInhaber, $hinterlegtAm);
    }

    private function restHeuteAuf(Jobsuchender $jobsuchender, LlmWeg $weg): int
    {
        if ($weg->istUeberFreigabe() && null !== $weg->freigabe) {
            return max(0, $weg->freigabe->wirksamesTageslimit() - $this->callsUeberAdminHeute($jobsuchender));
        }

        return max(0, $this->eigenesTageslimit($jobsuchender) - $this->callsHeute($jobsuchender));
    }

    /**
     * Ende der Pause des Keys nach aufgebrauchtem Guthaben; null, wenn er nicht pausiert.
     *
     * @param Jobsuchender $keyInhaber wessen Key (eigener des Jobsuchenden oder der eines Admins)
     */
    private function guthabenpauseBis(Jobsuchender $keyInhaber): ?\DateTimeImmutable
    {
        $eintrag = $this->llmGuthabenCache->getItem(self::guthabenSchluessel($keyInhaber));
        $bis = $eintrag->isHit() ? $eintrag->get() : null;
        if (!\is_int($bis) || $bis <= $this->uhr->now()->getTimestamp()) {
            return null;
        }

        return (new \DateTimeImmutable('@'.$bis))->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE));
    }

    /**
     * @throws LlmFehler            ohne gültigen API-Key, in der Löschfrist oder für ein wartendes Konto (Grund „nicht eingerichtet“, kein Call) oder wenn keine
     *                              brauchbare Antwort kam
     * @throws TageslimitErreicht   wenn heute schon so viele Calls stattfanden, wie das Tageslimit des Jobsuchenden
     *                              erlaubt; es findet kein Call statt
     * @throws GuthabenAufgebraucht wenn der Key nach aufgebrauchtem Guthaben pausiert (dann ohne Call, nur bei Zwecken
     *                              ohne LlmZweck::fragtTrotzGuthabenpauseAn()) oder Anthropic es mit diesem Call meldet
     */
    public function anfragen(LlmAnfrage $anfrage): LlmAntwort
    {
        $jobsuchender = $anfrage->jobsuchender;
        if ($jobsuchender->istInLoeschfrist()) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, 'Konto in der Löschfrist: Für dieses Konto finden keine LLM-Calls statt.');
        }
        if ($jobsuchender->istWartend()) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, 'Konto wartet auf die Zulassung: Für dieses Konto finden noch keine LLM-Calls statt.');
        }
        if ($anfrage->zweck->istFuerAnschreiben()) {
            return $this->anschreibenAnfragen($anfrage);
        }
        $weg = $this->zustand($jobsuchender, KiFunktion::fuerZweck($anfrage->zweck));
        $keyInhaber = $weg->keyInhaber;
        if (null === $keyInhaber) {
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, $weg->hinweis());
        }
        $ueberAdmin = $weg->istUeberFreigabe() ? $keyInhaber : null;
        $pauseBis = $anfrage->zweck->fragtTrotzGuthabenpauseAn() ? null : $this->guthabenpauseBis($keyInhaber);
        if (null !== $pauseBis) {
            throw new GuthabenAufgebraucht($pauseBis);
        }
        if ($this->restHeuteAuf($jobsuchender, $weg) <= 0) {
            throw new TageslimitErreicht($weg->istUeberFreigabe() && null !== $weg->freigabe ? $weg->freigabe->wirksamesTageslimit() : $this->eigenesTageslimit($jobsuchender));
        }

        return $this->senden($anfrage, $keyInhaber, $ueberAdmin);
    }

    /**
     * Anschreiben: nur mit dem gültigen eigenen Key, gegen das eigene Tageslimit für Anschreiben, auch während der
     * Pause nach aufgebrauchtem Guthaben (#285).
     */
    private function anschreibenAnfragen(LlmAnfrage $anfrage): LlmAntwort
    {
        $jobsuchender = $anfrage->jobsuchender;
        if (!$this->istFuerAnschreibenEingerichtet($jobsuchender)) {
            $eigenerKey = $this->zugang->zustand($jobsuchender);
            throw new LlmFehler(LlmFehlergrund::NichtEingerichtet, $this->wegwahl->weg($jobsuchender, null)->istUeberFreigabe() || '' === $eigenerKey->hinweis() ? self::ANSCHREIBEN_NUR_EIGENER_KEY : $eigenerKey->hinweis());
        }
        if ($this->restAnschreibenHeute($jobsuchender) <= 0) {
            throw new TageslimitErreicht($this->tageslimitAnschreiben($jobsuchender));
        }

        return $this->senden($anfrage, $jobsuchender, null);
    }

    /**
     * @param Jobsuchender      $keyInhaber wessen Key den Call bezahlt
     * @param Jobsuchender|null $ueberAdmin der Admin, wenn der Call über die KI-Freigabe läuft
     */
    private function senden(LlmAnfrage $anfrage, Jobsuchender $keyInhaber, ?Jobsuchender $ueberAdmin): LlmAntwort
    {
        $jobsuchender = $anfrage->jobsuchender;
        try {
            $antwort = $this->anbieter->anfragen($anfrage, $this->zugang->apiKey($keyInhaber));
        } catch (LlmFehler $fehler) {
            if (LlmFehlergrund::NichtEingerichtet !== $fehler->grund) {
                $this->protokollieren(
                    $anfrage,
                    $fehler->verbrauch ?? new Tokenverbrauch($anfrage->modell ?? $this->anbieter->modell(), 0, 0),
                    $ueberAdmin,
                    LlmFehlergrund::GuthabenAufgebraucht === $fehler->grund,
                );
            }
            $this->logger->warning('LLM-Call ({zweck}) für Jobsuchenden {jobsuchender} fehlgeschlagen: {fehler}', [
                'zweck' => $anfrage->zweck->value,
                'jobsuchender' => $jobsuchender->getId(),
                'ueber_admin' => $ueberAdmin?->getId(),
                'grund' => $fehler->grund->value,
                'fehler' => $fehler->getMessage(),
            ]);

            if (LlmFehlergrund::Zugang === $fehler->grund) {
                $this->zugang->alsUngueltigMarkieren($keyInhaber);
            }
            if (LlmFehlergrund::GuthabenAufgebraucht === $fehler->grund) {
                throw new GuthabenAufgebraucht($this->eineStundePausieren($keyInhaber));
            }

            throw $fehler;
        }

        $this->protokollieren($anfrage, $antwort->verbrauch, $ueberAdmin);
        // Ein gelungener Call zeigt: Das Guthaben ist (wieder) da (#285)
        $this->llmGuthabenCache->deleteItem(self::guthabenSchluessel($keyInhaber));

        return $antwort;
    }

    /**
     * @return \DateTimeImmutable Ende der Pause
     */
    private function eineStundePausieren(Jobsuchender $keyInhaber): \DateTimeImmutable
    {
        $bis = $this->uhr->now()->getTimestamp() + self::GUTHABEN_PAUSE_SEKUNDEN;
        $eintrag = $this->llmGuthabenCache->getItem(self::guthabenSchluessel($keyInhaber));
        // Der Wert nennt das Ende der Pause (Unix-Zeit, gegen die Uhr der Anwendung geprüft); die Ablaufzeit räumt den
        // Eintrag nur auf.
        $eintrag->set($bis)->expiresAfter(2 * self::GUTHABEN_PAUSE_SEKUNDEN);
        $this->llmGuthabenCache->save($eintrag);

        return (new \DateTimeImmutable('@'.$bis))->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE));
    }

    /**
     * Der Schlüssel enthält einen Fingerabdruck des gespeicherten (verschlüsselten) Keys: Ein neu hinterlegter Key hat
     * einen anderen und damit keine Pause, auch wenn ein anderer Prozess mit eigenem Cache die alte setzte (#285).
     */
    private static function guthabenSchluessel(Jobsuchender $keyInhaber): string
    {
        return 'guthaben_pause_'.($keyInhaber->getId() ?? 0).'_'.substr(hash('sha256', $keyInhaber->getApiKeyVerschluesselt() ?? ''), 0, 16);
    }

    private function protokollieren(LlmAnfrage $anfrage, Tokenverbrauch $verbrauch, ?Jobsuchender $ueberAdmin, bool $wegenGuthabenAbgelehnt = false): void
    {
        $this->verbrauch->protokollieren(new LlmVerbrauch(
            $anfrage->jobsuchender,
            $anfrage->zweck,
            $verbrauch->modell,
            $verbrauch->inputTokens,
            $verbrauch->outputTokens,
            $this->uhr->now(),
            $ueberAdmin,
            $wegenGuthabenAbgelehnt,
        ));
    }
}

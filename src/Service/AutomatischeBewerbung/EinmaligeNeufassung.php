<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Anschreiben;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Wartegrund;
use App\Repository\AnschreibenRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Schreibt Bewerbungen, deren Mailtext noch im alten, abgehackten Stil steht, einmal neu (Konzept § 4.12, „Vorbereiten
 * auf Knopfdruck“, #341; flüssige Sätze seit `prompts/bewerbung-mail.md` prompt_version 4, #340).
 *
 * - **Betroffen** (betroffen()): eine automatische Bewerbung eines freigegebenen Kontos, deren Mailtext die Vorbereitung
 *   selbst geschrieben hat (Prüfsumme passt, kein übernommener Text, nicht mit „Abschicken“ freigegeben) mit einer
 *   prompt_version unter PROMPT_VERSION (die der Vorbereitung, nicht einer späteren Überarbeitung; ist sie nach
 *   „Überarbeiten“ und „Rückgängig“ unbekannt, entscheidet der STICHTAG: alterGepruefterText()),
 *   die bereit ist, wartet (nicht wegen unklarem Versand) oder im Probelauf verschickt ist, und deren Treffer noch auf
 *   „Neu“ oder „Interessant“ steht. Eine laufende Vorbereitung kommt dran, sobald sie fertig ist.
 * - **Einmal:** Die Grenze ist fest; angestoßen wird über Bewerbungsvorbereitung::anstossen() wie mit „Erneut
 *   vorbereiten“, die KI schreibt also mit dem heutigen Prompt neu, und danach ist die Bewerbung nicht mehr betroffen.
 *   Scheitert das Neuschreiben, ist sie gescheitert und damit ebenfalls nicht mehr betroffen: nichts wird von selbst
 *   wiederholt. Zwei gleichzeitige Läufe schließt eine Zeilensperre auf der Bewerbung aus.
 * - **Weg und Limits** wie bei der Auswahl (Bewerbungsauswahl): Kann das Konto gerade nicht vorbereiten
 *   (Bewerbungsvorbereitung::kontoSperrgrund()) oder schreibt die KI gerade am Anschreiben, wird nichts angestoßen; ein
 *   späterer Lauf holt es nach. Das Tageslimit für Anschreiben hält die Vorbereitung nur an.
 * - **Bis dahin** verschickt AutomatischeBewerbungVersand einen alten Text nicht (alterGepruefterText()).
 *
 * Läuft stündlich mit AutomatischeBewerbungenFortsetzen. Ins Log kommen nur IDs und Zahlen.
 */
final readonly class EinmaligeNeufassung
{
    /** Mailtexte unter dieser prompt_version werden einmal neu geschrieben; spätere Änderungen am Prompt lösen nichts aus */
    public const int PROMPT_VERSION = 4;

    /**
     * Seit dem Deployment von #340 (01.01.2027, 13:08 UTC) schreibt die Vorbereitung mit Version 4; gewählt ist ein
     * etwas späterer Zeitpunkt, der sicher vor dem Deployment von #341 liegt. Eine Vorbereitung, die ab hier angestoßen
     * wurde (`angestossenAm`, auch beim Fortsetzen und bei der Neufassung gesetzt), hat ihren Text also mit Version 4
     * geschrieben. Eine davor angestoßene, deren Text nach „Überarbeiten“ und „Rückgängig“ keine Version mehr zeigt, wird
     * vorsichtshalber einmal neu geschrieben, auch wenn sie erst nach dem Deployment von #340 schrieb.
     */
    public const string STICHTAG = '2027-01-01T13:45:00+00:00';

    public const string HINWEIS = 'Der Jobfinder schreibt diese Bewerbung einmal im neuen, flüssigeren Stil neu und prüft sie, bevor sie rausgeht.';

    private const array ZUSTAENDE = [AutomatischeBewerbungZustand::Bereit, AutomatischeBewerbungZustand::Wartet, AutomatischeBewerbungZustand::ProbelaufVerschickt];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnschreibenRepository $anschreiben,
        private Bewerbungsvorbereitung $vorbereitung,
        private ApiKeyVerschluesselung $verschluesselung,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Ob der geprüfte Mailtext einer ist, den die Vorbereitung mit einem alten Prompt geschrieben hat, sofern das
     * Anschreiben noch diesen Text trägt (das prüft der Aufrufer über die Prüfsumme). Übernommene und mit „Abschicken“
     * freigegebene Texte zählen nicht.
     *
     * Die prompt_version am Anschreiben ist die des letzten KI-Schritts. Sie gehört nur dann zum Text der Vorbereitung,
     * wenn dieser Schritt kein „Überarbeiten“ war: Nur eine Überarbeitung hinterlässt eine vorige Fassung, ein Entwurf
     * der Vorbereitung verwirft sie. Gibt es eine vorige Fassung, hat der Jobsuchende den Text der Vorbereitung
     * überarbeitet und mit „Rückgängig“ zurückgeholt; mit welcher Version die Vorbereitung ihn schrieb, ist dann nicht
     * mehr bekannt. Er gilt vorsichtshalber als alt, wenn die Vorbereitung vor STICHTAG angestoßen wurde; danach
     * angestoßene schreiben immer mit Version 4, auch die Neufassung selbst.
     */
    public static function alterGepruefterText(AutomatischeBewerbung $bewerbung, ?Anschreiben $anschreiben): bool
    {
        $version = $anschreiben?->getPromptVersion();
        if (null === $version || $bewerbung->istMailtextUebernommen() || $bewerbung->istVonHandFreigegeben()) {
            return false;
        }

        return null === $anschreiben->getVorigeFassung()
            ? $version < self::PROMPT_VERSION
            : $bewerbung->getAngestossenAm() < self::stichtag();
    }

    /**
     * Ab hier angestoßene Vorbereitungen schreiben mit Version 4 (Regeln an STICHTAG); in der Zeitzone von PHP, in der
     * Doctrine die Zeitpunkte ohne Zeitzone speichert und liest.
     */
    public static function stichtag(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::STICHTAG)->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Ob die Bewerbung einmal neu geschrieben wird (Regeln oben).
     */
    public function betroffen(AutomatischeBewerbung $bewerbung): bool
    {
        $sichtung = $bewerbung->getSichtung();
        if (!\in_array($bewerbung->getZustand(), self::ZUSTAENDE, true)
            || \in_array(Wartegrund::VersandUnklar, $bewerbung->getGruende(), true)
            || !\in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true)
            || !$sichtung->getJobsuchender()->istAutomatischBewerbenFreigegeben()) {
            return false;
        }
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        if (!self::alterGepruefterText($bewerbung, $anschreiben) || null === $anschreiben?->getText()) {
            return false;
        }
        try {
            $text = Anschreibenverwaltung::normalisiert($this->verschluesselung->entschluesseln($anschreiben->getText()));
        } catch (ApiKeyNichtEntschluesselbar) {
            return false;
        }

        return '' !== $text && Bewerbungsvorbereitung::pruefsumme($text) === $bewerbung->getMailtextPruefsumme();
    }

    /**
     * Stößt alle betroffenen Bewerbungen an, deren Konto gerade vorbereiten kann.
     *
     * @return int so viele angestoßen
     */
    public function anstossen(): int
    {
        $angestossen = 0;
        /** @var array<int, ?string> $sperrgruende */
        $sperrgruende = [];
        foreach ($this->kandidaten() as $id) {
            $verbindung = $this->entityManager->getConnection();
            $this->entityManager->clear();
            $verbindung->beginTransaction();
            try {
                // Gesperrt und frisch gelesen: Ein gleichzeitiger Lauf sieht sie erst danach, dann schon angestoßen
                $bewerbung = $this->entityManager->find(AutomatischeBewerbung::class, $id, LockMode::PESSIMISTIC_WRITE);
                $jobsuchender = $bewerbung?->getSichtung()->getJobsuchender();
                if (null === $bewerbung || null === $jobsuchender || !$this->betroffen($bewerbung)) {
                    $verbindung->commit();
                    continue;
                }
                $kontoId = (int) $jobsuchender->getId();
                if (!\array_key_exists($kontoId, $sperrgruende)) {
                    $sperrgruende[$kontoId] = $this->vorbereitung->kontoSperrgrund($jobsuchender);
                }
                if (null !== $sperrgruende[$kontoId]
                    || true === $this->anschreiben->vonSichtung($bewerbung->getSichtung())?->entwurfLaeuft($this->uhr->now())) {
                    $verbindung->commit();
                    continue;
                }
                $this->vorbereitung->anstossen($bewerbung->getSichtung());
                $verbindung->commit();
                ++$angestossen;
                $this->logger->info('Automatische Bewerbung {bewerbung}: Mailtext im alten Stil, einmal neu angestoßen.', ['bewerbung' => $id]);
            } catch (\Throwable $e) {
                if ($verbindung->isTransactionActive()) {
                    $verbindung->rollBack();
                }
                $this->logger->error('Automatische Bewerbung {bewerbung}: einmalige Neufassung ließ sich nicht anstoßen ({fehler}); ein späterer Lauf versucht es erneut.', [
                    'bewerbung' => $id,
                    'fehler' => $e::class,
                ]);
            }
        }
        $this->entityManager->clear();
        if ($angestossen > 0) {
            $this->logger->info('{anzahl} automatische Bewerbungen einmalig neu angestoßen (Mailtext im alten Stil).', ['anzahl' => $angestossen]);
        }

        return $angestossen;
    }

    /**
     * IDs der Bewerbungen, die nach Zustand, Stand, Konto, prompt_version, voriger Fassung und Stichtag in Frage kommen, älteste zuerst; Prüfsumme
     * und Gründe prüft betroffen().
     *
     * @return list<int>
     */
    private function kandidaten(): array
    {
        /** @var list<array{id: int}> $zeilen */
        $zeilen = $this->entityManager->createQuery(
            'SELECT b.id FROM '.AutomatischeBewerbung::class.' b JOIN b.sichtung s JOIN s.jobsuchender j, '.Anschreiben::class.' a
             WHERE a.sichtung = s AND b.zustand IN (:zustaende) AND s.bewerbungsstand IN (:offen)
               AND j.automatischBewerbenFreigegebenAm IS NOT NULL
               AND b.mailtextUebernommen = false AND b.vonHandFreigegeben = false
               AND a.promptVersion IS NOT NULL
               AND ((a.vorigeFassung IS NULL AND a.promptVersion < :version) OR (a.vorigeFassung IS NOT NULL AND b.angestossenAm < :stichtag))
             ORDER BY b.id',
        )
            ->setParameter('zustaende', self::ZUSTAENDE)
            ->setParameter('offen', [Bewerbungsstand::Neu, Bewerbungsstand::Interessant])
            ->setParameter('version', self::PROMPT_VERSION)
            ->setParameter('stichtag', self::stichtag(), Types::DATETIME_IMMUTABLE)
            ->getArrayResult();

        return array_map(static fn (array $zeile): int => (int) $zeile['id'], $zeilen);
    }
}

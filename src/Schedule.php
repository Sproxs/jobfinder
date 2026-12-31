<?php

declare(strict_types=1);

namespace App;

use App\Entity\QuellenLaufArt;
use App\Message\AboAufgabeStarten;
use App\Message\AboAuftraegeErsetzen;
use App\Message\AlertPostfachLesen;
use App\Message\AnzeigenAusMailLaufzeitPruefen;
use App\Message\ArbeitnowLaufStarten;
use App\Message\ArbeitnowLaufzeitPruefen;
use App\Message\AutomatischBewerben;
use App\Message\AutomatischeBewerbungenFortsetzen;
use App\Message\BackupErstellen;
use App\Message\BaLaufStarten;
use App\Message\BewerbungenVerschicken;
use App\Message\BewertungenNachholen;
use App\Message\FaelligeKontenLoeschen;
use App\Message\FaelligeTagesmailsEinplanen;
use App\Message\Heartbeat;
use App\Message\OrteNachholen;
use App\Message\SessionsAufraeumen;
use App\Message\UnbestaetigteKontenLoeschen;
use App\Scheduler\Wochentermin;
use App\Service\Tagesmail\Tagesmailtermin;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Zeitplan der Anwendung. Der Container `scheduler` arbeitet ihn ab
 * (`messenger:consume scheduler_default`).
 *
 * Aufgaben werden per RedispatchMessage an den Transport async weitergereicht und vom Worker
 * verarbeitet, statt im Scheduler-Prozess zu laufen. So bekommen sie die Wiederholungen und den
 * Failure-Transport von async. Der Transport muss ausdrücklich genannt werden: Ohne Namen
 * verarbeitet der Scheduler die Message selbst, das Routing greift dann nicht.
 */
#[AsSchedule]
final readonly class Schedule implements ScheduleProviderInterface
{
    /** Transport, den der Container `worker` abarbeitet */
    private const string WORKER = 'async';

    /** Standard für BACKUP_ZEITPLAN: Sonntag nachts (Konzept § 4.9) */
    public const string BACKUP_ZEITPLAN = 'sunday 03:00';

    /** Standard für BA_LAUF_INTERVALL: regulärer BA-Lauf alle 3–4 Stunden (Konzept § 4.3) */
    public const string BA_LAUF_INTERVALL = '4 hours';

    /**
     * Beginn des Takts der regulären BA-Läufe in der Zeitzone von PHP: Mit 4 Stunden laufen sie um 00:30, 04:30, 08:30 …
     * (in der Sommerzeit eine Stunde später), mit Abstand zu Voll-Abgleich und Backup zur vollen Stunde.
     */
    public const string BA_LAUF_TAKTBEGINN = '2026-01-01 00:30';

    /** Arbeitnow läuft 2× täglich (Konzept § 4.3) */
    public const string ARBEITNOW_LAUF_INTERVALL = '12 hours';

    /**
     * Beginn des Takts der Arbeitnow-Läufe in der Zeitzone von PHP: 07:15 und 19:15 Uhr, mit Abstand zu den BA-Läufen
     * (:30), zum Voll-Abgleich und zum Backup.
     */
    public const string ARBEITNOW_LAUF_TAKTBEGINN = '2026-01-01 07:15';

    /**
     * Das Alert-Postfach liest der Scheduler alle 30 Minuten (Konzept § 4.3, #250); dabei löscht er auch abgelaufene
     * nicht erkannte Mails. Ohne eingerichtetes Postfach liest der Lauf nichts.
     */
    public const string ALERT_POSTFACH_INTERVALL = '30 minutes';

    /** Die Laufzeit der Arbeitnow-Anzeigen prüft der Scheduler einmal am Tag (Konzept § 4.3, #232) */
    public const string ARBEITNOW_LAUFZEIT_PRUEFEN_INTERVALL = '1 day';

    /** Die Laufzeit der Anzeigen aus Mails prüft der Scheduler einmal am Tag (Konzept § 4.3 „Laufzeit“, #254) */
    public const string ANZEIGEN_AUS_MAIL_LAUFZEIT_PRUEFEN_INTERVALL = '1 day';

    /** Orte ohne Koordinaten holt der Scheduler einmal am Tag nach (Konzept § 3, § 4.5, #245) */
    public const string ORTE_NACHHOLEN_INTERVALL = '1 day';

    /** Standard für BA_VOLL_ABGLEICH_ZEITPLAN: wöchentlich (Konzept § 4.3), einen Tag vor dem Backup */
    public const string BA_VOLL_ABGLEICH_ZEITPLAN = 'saturday 03:00';

    /** Fehlende Bewertungen holt der Scheduler einmal pro Stunde nach (Konzept § 3) */
    public const string BEWERTUNGEN_NACHHOLEN_INTERVALL = '1 hour';

    /** Vom Tageslimit angehaltene Vorbereitungen automatischer Bewerbungen prüft der Scheduler stündlich (Konzept § 4.12, #302) */
    public const string AUTOMATISCHE_BEWERBUNGEN_FORTSETZEN_INTERVALL = '1 hour';

    /**
     * KI-Schritte, die auf das Claude-Abo warten, prüft der Scheduler alle 15 Minuten (#306): Bei „Claude-Abo mit API-Key
     * als Ersatz“ gehen sie nach 4 Stunden ohne Antwort über den API-Key, also höchstens 15 Minuten danach.
     */
    public const string ABO_AUFTRAEGE_ERSETZEN_INTERVALL = '15 minutes';

    /**
     * Konten mit Start-Token prüft der Scheduler jede Minute (#322): Wartet noch etwas auf das Claude-Abo, startet er die
     * geplante Aufgabe erneut, sobald die Startregel es zulässt (AboStartregel). Ohne Start-Token geschieht nichts.
     */
    public const string ABO_AUFGABE_STARTEN_INTERVALL = '1 minute';

    /**
     * Automatisch bewerben (Konzept § 4.12, #304): alle 15 Minuten Treffer auswählen und vorbereiten lassen,
     * Originalanzeigen abrufen und Bewerbungen mit nachgetragener Adresse wieder versandfertig machen (#325). Verschickt
     * wird seit #333 jede Minute (BEWERBUNGEN_VERSCHICKEN_INTERVALL).
     */
    public const string AUTOMATISCH_BEWERBEN_INTERVALL = '15 minutes';

    /**
     * Bewerbungen verschicken (Konzept § 4.12, #333): Jede Minute prüft der Worker, welche versandfertige Bewerbung jetzt
     * dran ist; sie gehen einzeln mit 3 bis 12 Minuten Abstand raus, morgens ab einem zufälligen Beginn zwischen 7:01 und
     * 7:15 Uhr, also nicht mehr nur zur Viertelstunde.
     */
    public const string BEWERBUNGEN_VERSCHICKEN_INTERVALL = '1 minute';

    /** Abgelaufene Sessions löscht der Scheduler einmal pro Stunde (Konzept § 4.10) */
    public const string SESSIONS_AUFRAEUMEN_INTERVALL = '1 hour';

    /** Nie bestätigte Konten löscht der Scheduler einmal am Tag (Konzept § 4.1) */
    public const string UNBESTAETIGTE_KONTEN_LOESCHEN_INTERVALL = '1 day';

    /** Konten, deren Löschfrist abgelaufen ist, löscht der Scheduler einmal am Tag endgültig (Konzept § 4.1) */
    public const string FAELLIGE_KONTEN_LOESCHEN_INTERVALL = '1 day';

    /**
     * Fällige Tagesmails prüft der Scheduler stündlich zur vollen Stunde (Konzept § 4.8, #260), in Sekunden: So bleibt
     * der Abstand auch bei der Umstellung auf Sommer- und Winterzeit genau eine Stunde.
     */
    public const int TAGESMAIL_INTERVALL = 3600;

    /** Beginn des Takts der Tagesmail, eine volle Stunde in Europe/Berlin */
    public const string TAGESMAIL_TAKTBEGINN = '2026-01-01 00:00';

    /** So viele Minuten liegen Voll-Abgleich und Backup mindestens auseinander */
    public const int MINUTEN_ZWISCHEN_VOLL_ABGLEICH_UND_BACKUP = 60;

    private Wochentermin $backup;
    private Wochentermin $baVollAbgleich;

    public function __construct(
        private CacheInterface $cache,
        /* Wochentag (englisch) und Uhrzeit des Backups in der Zeitzone von PHP, z. B. `sunday 03:00` */
        #[Autowire(env: 'BACKUP_ZEITPLAN')]
        string $backupZeitplan = self::BACKUP_ZEITPLAN,
        /** Abstand zwischen zwei regulären BA-Läufen wie für Symfonys `RecurringMessage::every()`, z. B. `4 hours` */
        #[Autowire(env: 'BA_LAUF_INTERVALL')]
        private string $baLaufIntervall = self::BA_LAUF_INTERVALL,
        /* Wochentag (englisch) und Uhrzeit des BA-Voll-Abgleichs in der Zeitzone von PHP, z. B. `saturday 03:00` */
        #[Autowire(env: 'BA_VOLL_ABGLEICH_ZEITPLAN')]
        string $baVollAbgleichZeitplan = self::BA_VOLL_ABGLEICH_ZEITPLAN,
    ) {
        $this->backup = new Wochentermin($backupZeitplan);
        $this->baVollAbgleich = new Wochentermin($baVollAbgleichZeitplan);

        // Der Voll-Abgleich schreibt viel; ein Dump mitten hinein wäre langsam und hielte einen halben Abgleich fest.
        if ($this->baVollAbgleich->abstandInMinuten($this->backup) < self::MINUTEN_ZWISCHEN_VOLL_ABGLEICH_UND_BACKUP) {
            throw new \InvalidArgumentException(\sprintf('BA_VOLL_ABGLEICH_ZEITPLAN („%s“) muss mindestens eine Stunde vor oder nach BACKUP_ZEITPLAN („%s“) liegen.', $baVollAbgleichZeitplan, $backupZeitplan));
        }
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            // Merkt sich den letzten Lauf, damit nach einem Neustart nichts doppelt oder gar nicht läuft;
            // verpasste Läufe werden nur einmal nachgeholt.
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(RecurringMessage::every('5 minutes', new RedispatchMessage(new Heartbeat(), self::WORKER)))
            ->add(RecurringMessage::trigger($this->backup, new RedispatchMessage(new BackupErstellen(), self::WORKER)))
            ->add(RecurringMessage::trigger(self::baLaufTrigger($this->baLaufIntervall), new RedispatchMessage(new BaLaufStarten(), self::WORKER)))
            ->add(RecurringMessage::trigger($this->baVollAbgleich, new RedispatchMessage(new BaLaufStarten(QuellenLaufArt::VollAbgleich), self::WORKER)))
            ->add(RecurringMessage::trigger(
                new PeriodicalTrigger(self::ARBEITNOW_LAUF_INTERVALL, new \DateTimeImmutable(self::ARBEITNOW_LAUF_TAKTBEGINN)),
                new RedispatchMessage(new ArbeitnowLaufStarten(), self::WORKER),
            ))
            ->add(RecurringMessage::every(self::ALERT_POSTFACH_INTERVALL, new RedispatchMessage(new AlertPostfachLesen(), self::WORKER)))
            ->add(RecurringMessage::every(self::ARBEITNOW_LAUFZEIT_PRUEFEN_INTERVALL, new RedispatchMessage(new ArbeitnowLaufzeitPruefen(), self::WORKER)))
            ->add(RecurringMessage::every(self::ANZEIGEN_AUS_MAIL_LAUFZEIT_PRUEFEN_INTERVALL, new RedispatchMessage(new AnzeigenAusMailLaufzeitPruefen(), self::WORKER)))
            ->add(RecurringMessage::every(self::ORTE_NACHHOLEN_INTERVALL, new RedispatchMessage(new OrteNachholen(), self::WORKER)))
            ->add(RecurringMessage::every(self::BEWERTUNGEN_NACHHOLEN_INTERVALL, new RedispatchMessage(new BewertungenNachholen(), self::WORKER)))
            ->add(RecurringMessage::every(self::AUTOMATISCHE_BEWERBUNGEN_FORTSETZEN_INTERVALL, new RedispatchMessage(new AutomatischeBewerbungenFortsetzen(), self::WORKER)))
            ->add(RecurringMessage::every(self::ABO_AUFTRAEGE_ERSETZEN_INTERVALL, new RedispatchMessage(new AboAuftraegeErsetzen(), self::WORKER)))
            ->add(RecurringMessage::every(self::ABO_AUFGABE_STARTEN_INTERVALL, new RedispatchMessage(new AboAufgabeStarten(), self::WORKER)))
            ->add(RecurringMessage::every(self::AUTOMATISCH_BEWERBEN_INTERVALL, new RedispatchMessage(new AutomatischBewerben(), self::WORKER)))
            ->add(RecurringMessage::every(self::BEWERBUNGEN_VERSCHICKEN_INTERVALL, new RedispatchMessage(new BewerbungenVerschicken(), self::WORKER)))
            ->add(RecurringMessage::every(self::SESSIONS_AUFRAEUMEN_INTERVALL, new RedispatchMessage(new SessionsAufraeumen(), self::WORKER)))
            ->add(RecurringMessage::every(self::UNBESTAETIGTE_KONTEN_LOESCHEN_INTERVALL, new RedispatchMessage(new UnbestaetigteKontenLoeschen(), self::WORKER)))
            ->add(RecurringMessage::every(self::FAELLIGE_KONTEN_LOESCHEN_INTERVALL, new RedispatchMessage(new FaelligeKontenLoeschen(), self::WORKER)))
            ->add(RecurringMessage::trigger(
                new PeriodicalTrigger(self::TAGESMAIL_INTERVALL, new \DateTimeImmutable(self::TAGESMAIL_TAKTBEGINN, new \DateTimeZone(Tagesmailtermin::ZEITZONE))),
                new RedispatchMessage(new FaelligeTagesmailsEinplanen(), self::WORKER),
            ))
        ;
    }

    /**
     * Takt der regulären BA-Läufe: ab BA_LAUF_TAKTBEGINN alle $intervall, unabhängig davon, wann der Scheduler startet
     * oder ob jemand `app:ba:lauf` aufruft. So rechnet auch „Erste Schritte“ den nächsten Lauf aus
     * (NaechsterRegulaererLauf).
     *
     * @param string $intervall wie für `RecurringMessage::every()`: Sekunden (`14400`), ISO 8601 (`PT4H`) oder Text
     *                          (`4 hours`)
     *
     * @throws \InvalidArgumentException wenn sich das Intervall nicht lesen lässt oder nicht positiv ist
     */
    public static function baLaufTrigger(string $intervall): PeriodicalTrigger
    {
        return new PeriodicalTrigger($intervall, new \DateTimeImmutable(self::BA_LAUF_TAKTBEGINN));
    }
}

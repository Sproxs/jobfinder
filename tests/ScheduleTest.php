<?php

declare(strict_types=1);

namespace App\Tests;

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
use App\Repository\EinstellungRepository;
use App\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\StatefulTriggerInterface;

final class ScheduleTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    public function testHeartbeatLaeuftAlle5Minuten(): void
    {
        $heartbeat = self::heartbeat();

        $trigger = $heartbeat->getTrigger();
        self::assertSame('every 5 minutes', (string) $trigger);

        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(300, $zweiter->getTimestamp() - $erster->getTimestamp());
    }

    /**
     * Der Scheduler verarbeitet den Heartbeat nicht selbst, sondern reicht ihn an den Worker weiter.
     * Nachgestellt wird, was der Consumer von scheduler_default mit der fälligen Message macht.
     */
    public function testSchedulerReichtDenHeartbeatAnDenWorkerWeiter(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $kontext = new MessageContext('default', self::heartbeat()->getId(), self::heartbeat()->getTrigger(), new \DateTimeImmutable());

        foreach (self::heartbeat()->getMessages($kontext) as $message) {
            $container->get(MessageBusInterface::class)->dispatch(new Envelope($message, [new ReceivedStamp('scheduler_default')]));
        }

        self::assertNull($container->get(EinstellungRepository::class)->wert(Heartbeat::EINSTELLUNG), 'nicht im Scheduler verarbeitet');

        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());
        self::assertInstanceOf(Heartbeat::class, [...$async->all()][0]->getMessage());
    }

    public function testBackupLaeuftStandardmaessigSonntagNachts(): void
    {
        $trigger = self::nachricht(BackupErstellen::class)->getTrigger();

        // In der Zeitzone von PHP (im Container Europe/Berlin); 25.11.2026 ist ein Mittwoch
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        self::assertSame('2026-11-29 03:00 Sun', $erster->format('Y-m-d H:i D'));
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame('2026-12-06 03:00', $zweiter->format('Y-m-d H:i'));
    }

    public function testBackupZeitplanIstEinstellbar(): void
    {
        $trigger = self::nachricht(BackupErstellen::class, new Schedule(new ArrayAdapter(), 'wednesday 22:30'))->getTrigger();

        $naechster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));

        self::assertNotNull($naechster);
        self::assertSame('2026-11-25 22:30', $naechster->format('Y-m-d H:i'));
    }

    public function testDerContainerNimmtDenBackupZeitplanAusDerUmgebung(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get(Schedule::class);

        self::assertSame('wöchentlich, '.Schedule::BACKUP_ZEITPLAN, (string) self::nachricht(BackupErstellen::class, $schedule)->getTrigger());
    }

    public function testSchedulerReichtDasBackupAnDenWorkerWeiter(): void
    {
        $backup = self::nachricht(BackupErstellen::class);
        $kontext = new MessageContext('default', $backup->getId(), $backup->getTrigger(), new \DateTimeImmutable());

        $messages = [...$backup->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(BackupErstellen::class, $messages[0]->envelope);
    }

    public function testRegulaererBaLaufLaeuftStandardmaessigAlle4Stunden(): void
    {
        $trigger = self::nachricht(BaLaufStarten::class)->getTrigger();

        self::assertSame('every 4 hours', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(4 * 3600, $zweiter->getTimestamp() - $erster->getTimestamp());
    }

    public function testDasIntervallDesBaLaufsIstEinstellbar(): void
    {
        $trigger = self::nachricht(BaLaufStarten::class, new Schedule(new ArrayAdapter(), Schedule::BACKUP_ZEITPLAN, '3 hours'))->getTrigger();

        self::assertSame('every 3 hours', (string) $trigger);
    }

    public function testDerContainerNimmtDasIntervallDesBaLaufsAusDerUmgebung(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get(Schedule::class);

        self::assertSame('every 4 hours', (string) self::nachricht(BaLaufStarten::class, $schedule)->getTrigger());
    }

    /**
     * Der Takt hängt nicht davon ab, wann der Scheduler startet: ab 00:30 Uhr (Zeitzone von PHP) alle 4 Stunden.
     * So lässt sich der nächste Lauf auch außerhalb des Schedulers ausrechnen (Erste Schritte, #142).
     */
    public function testDerRegulaereBaLaufHatEinenFestenTakt(): void
    {
        foreach (['2026-12-11 09:47:13', '2026-12-11 10:00:00', '2026-11-30 17:05:00'] as $schedulerstart) {
            $trigger = self::nachricht(BaLaufStarten::class)->getTrigger();
            self::assertInstanceOf(StatefulTriggerInterface::class, $trigger);
            // So übergibt der Scheduler beim (Neu-)Start seinen Startzeitpunkt
            $trigger->continue(new \DateTimeImmutable($schedulerstart));

            self::assertEquals(new \DateTimeImmutable('2026-12-11 12:30:00'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-11 10:00:00')), $schedulerstart);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function vierStunden(): iterable
    {
        yield 'Text' => ['4 hours'];
        yield 'ISO 8601' => ['PT4H'];
        yield 'Sekunden' => ['14400'];
    }

    /**
     * BA_LAUF_INTERVALL nimmt alles, was Symfonys PeriodicalTrigger nimmt.
     */
    #[DataProvider('vierStunden')]
    public function testDasIntervallDesBaLaufsInJederSchreibweise(string $intervall): void
    {
        $trigger = self::nachricht(BaLaufStarten::class, new Schedule(new ArrayAdapter(), Schedule::BACKUP_ZEITPLAN, $intervall))->getTrigger();

        self::assertEquals(new \DateTimeImmutable('2026-12-11 12:30:00'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-11 10:00:00')));
    }

    public function testDerRegulaereLaufIstKeinVollAbgleich(): void
    {
        self::assertSame(QuellenLaufArt::Regulaer, self::baLaufStarten(self::nachricht(BaLaufStarten::class))->art);
    }

    public function testVollAbgleichLaeuftStandardmaessigSamstagNachts(): void
    {
        $trigger = self::vollAbgleich()->getTrigger();

        // 25.11.2026 ist ein Mittwoch
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        self::assertSame('2026-11-28 03:00 Sat', $erster->format('Y-m-d H:i D'));
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame('2026-12-05 03:00', $zweiter->format('Y-m-d H:i'));
    }

    public function testDerVollAbgleichZeitplanIstEinstellbar(): void
    {
        $schedule = new Schedule(new ArrayAdapter(), Schedule::BACKUP_ZEITPLAN, Schedule::BA_LAUF_INTERVALL, 'wednesday 22:30');

        $naechster = self::vollAbgleich($schedule)->getTrigger()->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));

        self::assertNotNull($naechster);
        self::assertSame('2026-11-25 22:30', $naechster->format('Y-m-d H:i'));
    }

    public function testDerContainerNimmtDenVollAbgleichZeitplanAusDerUmgebung(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get(Schedule::class);

        self::assertSame('wöchentlich, '.Schedule::BA_VOLL_ABGLEICH_ZEITPLAN, (string) self::vollAbgleich($schedule)->getTrigger());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function zuNahAmBackup(): iterable
    {
        yield 'zeitgleich' => ['sunday 03:00', 'sunday 03:00'];
        yield 'kurz danach' => ['sunday 03:00', 'sunday 03:30'];
        yield 'kurz davor' => ['sunday 03:00', 'sunday 02:01'];
        yield 'über Mitternacht' => ['sunday 00:10', 'saturday 23:30'];
    }

    #[DataProvider('zuNahAmBackup')]
    public function testDerVollAbgleichLaeuftNichtZeitgleichMitDemBackup(string $backup, string $vollAbgleich): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('mindestens eine Stunde');

        new Schedule(new ArrayAdapter(), $backup, Schedule::BA_LAUF_INTERVALL, $vollAbgleich);
    }

    public function testEineStundeAbstandZumBackupReicht(): void
    {
        $schedule = new Schedule(new ArrayAdapter(), 'sunday 03:00', Schedule::BA_LAUF_INTERVALL, 'sunday 04:00');

        self::assertSame('wöchentlich, sunday 04:00', (string) self::vollAbgleich($schedule)->getTrigger());
    }

    public function testSchedulerReichtDenVollAbgleichAnDenWorkerWeiter(): void
    {
        $vollAbgleich = self::vollAbgleich();
        $kontext = new MessageContext('default', $vollAbgleich->getId(), $vollAbgleich->getTrigger(), new \DateTimeImmutable());

        $messages = [...$vollAbgleich->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(BaLaufStarten::class, $messages[0]->envelope);
        self::assertSame(QuellenLaufArt::VollAbgleich, $messages[0]->envelope->art);
    }

    public function testSchedulerReichtDenBaLaufAnDenWorkerWeiter(): void
    {
        $lauf = self::nachricht(BaLaufStarten::class);
        $kontext = new MessageContext('default', $lauf->getId(), $lauf->getTrigger(), new \DateTimeImmutable());

        $messages = [...$lauf->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(BaLaufStarten::class, $messages[0]->envelope);
    }

    /**
     * Arbeitnow läuft 2× täglich in festem Takt (Konzept § 4.3, #231): 07:15 und 19:15 Uhr in der Zeitzone von PHP, mit
     * Abstand zu den BA-Läufen (:30), zum Voll-Abgleich und zum Backup.
     */
    public function testArbeitnowLaeuftZweimalTaeglich(): void
    {
        foreach (['2026-12-11 09:47:13', '2026-12-11 20:00:00', '2026-11-30 17:05:00'] as $schedulerstart) {
            $trigger = self::nachricht(ArbeitnowLaufStarten::class)->getTrigger();
            self::assertInstanceOf(StatefulTriggerInterface::class, $trigger);
            $trigger->continue(new \DateTimeImmutable($schedulerstart));

            $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-11 10:00:00'));
            self::assertEquals(new \DateTimeImmutable('2026-12-11 19:15:00'), $erster, $schedulerstart);
            self::assertNotNull($erster);
            self::assertEquals(new \DateTimeImmutable('2026-12-12 07:15:00'), $trigger->getNextRunDate($erster), $schedulerstart);
        }
    }

    public function testSchedulerReichtDenArbeitnowLaufAnDenWorkerWeiter(): void
    {
        $lauf = self::nachricht(ArbeitnowLaufStarten::class);
        $kontext = new MessageContext('default', $lauf->getId(), $lauf->getTrigger(), new \DateTimeImmutable());

        $messages = [...$lauf->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(ArbeitnowLaufStarten::class, $messages[0]->envelope);
    }

    /** Die Laufzeit der Arbeitnow-Anzeigen prüft ein täglicher Task, ohne Arbeitnow abzufragen (Konzept § 4.3, #232). */
    public function testDieLaufzeitDerArbeitnowAnzeigenWirdTaeglichGeprueft(): void
    {
        $pruefen = self::nachricht(ArbeitnowLaufzeitPruefen::class);
        $trigger = $pruefen->getTrigger();

        self::assertSame('every 1 day', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-20 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(24 * 3600, $zweiter->getTimestamp() - $erster->getTimestamp());

        $kontext = new MessageContext('default', $pruefen->getId(), $trigger, new \DateTimeImmutable());
        $messages = [...$pruefen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(ArbeitnowLaufzeitPruefen::class, $messages[0]->envelope);
    }

    /** Die Laufzeit der Anzeigen aus Mails prüft ein täglicher Task (Konzept § 4.3 „Laufzeit“, #254). */
    public function testDieLaufzeitDerAnzeigenAusMailsWirdTaeglichGeprueft(): void
    {
        $pruefen = self::nachricht(AnzeigenAusMailLaufzeitPruefen::class);
        $trigger = $pruefen->getTrigger();

        self::assertSame('every 1 day', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-20 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(24 * 3600, $zweiter->getTimestamp() - $erster->getTimestamp());

        $kontext = new MessageContext('default', $pruefen->getId(), $trigger, new \DateTimeImmutable());
        $messages = [...$pruefen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(AnzeigenAusMailLaufzeitPruefen::class, $messages[0]->envelope);
    }

    /** Das Alert-Postfach liest der Worker alle 30 Minuten (Konzept § 4.3, #250). */
    public function testDasAlertPostfachWirdAlle30MinutenGelesen(): void
    {
        $lesen = self::nachricht(AlertPostfachLesen::class);
        $trigger = $lesen->getTrigger();

        self::assertSame('every 30 minutes', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-25 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(30 * 60, $zweiter->getTimestamp() - $erster->getTimestamp());

        $kontext = new MessageContext('default', $lesen->getId(), $trigger, new \DateTimeImmutable());
        $messages = [...$lesen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(AlertPostfachLesen::class, $messages[0]->envelope);
    }

    /** Orte ohne Koordinaten holt ein täglicher Task im Worker nach (Konzept § 3, § 4.5, #245). */
    public function testOrteOhneKoordinatenWerdenTaeglichNachgeholt(): void
    {
        $nachholen = self::nachricht(OrteNachholen::class);
        $trigger = $nachholen->getTrigger();

        self::assertSame('every 1 day', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-22 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(24 * 3600, $zweiter->getTimestamp() - $erster->getTimestamp());

        $kontext = new MessageContext('default', $nachholen->getId(), $trigger, new \DateTimeImmutable());
        $messages = [...$nachholen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(OrteNachholen::class, $messages[0]->envelope);
    }

    public function testFehlendeBewertungenWerdenStuendlichNachgeholt(): void
    {
        $trigger = self::nachricht(BewertungenNachholen::class)->getTrigger();

        self::assertSame('every 1 hour', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-10 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(3600, $zweiter->getTimestamp() - $erster->getTimestamp());
    }

    public function testSchedulerReichtDasNachholenDerBewertungenAnDenWorkerWeiter(): void
    {
        $nachholen = self::nachricht(BewertungenNachholen::class);
        $kontext = new MessageContext('default', $nachholen->getId(), $nachholen->getTrigger(), new \DateTimeImmutable());

        $messages = [...$nachholen->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(BewertungenNachholen::class, $messages[0]->envelope);
    }

    /**
     * Vom Tageslimit angehaltene Vorbereitungen automatischer Bewerbungen gehen am nächsten Tag weiter (#302); geprüft
     * wird stündlich.
     */
    public function testAngehalteneAutomatischeBewerbungenWerdenStuendlichFortgesetzt(): void
    {
        $fortsetzen = self::nachricht(AutomatischeBewerbungenFortsetzen::class);
        self::assertSame('every 1 hour', (string) $fortsetzen->getTrigger());

        $kontext = new MessageContext('default', $fortsetzen->getId(), $fortsetzen->getTrigger(), new \DateTimeImmutable());
        $messages = [...$fortsetzen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(AutomatischeBewerbungenFortsetzen::class, $messages[0]->envelope);
    }

    /**
     * Automatisch bewerben (#304): Alle 15 Minuten wählt der Worker passende Treffer aus, stößt ihre Vorbereitung an und
     * ruft Originalanzeigen ab; verschickt wird seit #333 jede Minute (unten).
     */
    public function testAutomatischBewerbenLaeuftAlleViertelstunde(): void
    {
        $bewerben = self::nachricht(AutomatischBewerben::class);
        self::assertSame('every 15 minutes', (string) $bewerben->getTrigger());

        $kontext = new MessageContext('default', $bewerben->getId(), $bewerben->getTrigger(), new \DateTimeImmutable());
        $messages = [...$bewerben->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(AutomatischBewerben::class, $messages[0]->envelope);
    }

    /**
     * Bewerbungen verschicken (#333): Eine eigene Message prüft jede Minute, was dran ist, damit die Mails einzeln mit
     * Abstand und nicht nur zur Viertelstunde rausgehen. Auswahl und Abruf bleiben beim Takt von 15 Minuten (oben).
     */
    public function testBewerbungenWerdenJedeMinuteVerschickt(): void
    {
        $verschicken = self::nachricht(BewerbungenVerschicken::class);
        self::assertSame('every 1 minute', (string) $verschicken->getTrigger());

        $kontext = new MessageContext('default', $verschicken->getId(), $verschicken->getTrigger(), new \DateTimeImmutable());
        $messages = [...$verschicken->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(BewerbungenVerschicken::class, $messages[0]->envelope);
        self::assertSame('every 15 minutes', (string) self::nachricht(AutomatischBewerben::class)->getTrigger(), 'Auswahl und Abruf bleiben bei 15 Minuten');
    }

    /**
     * KI-Schritte, die auf das Claude-Abo warten, prüft der Scheduler alle 15 Minuten und reicht das an den Worker weiter
     * (#306): Der Ersatz über den API-Key kommt so höchstens 15 Minuten nach den 4 Stunden.
     */
    public function testAboAuftraegeWerdenAlleViertelstundeAufErsatzGeprueft(): void
    {
        $ersetzen = self::nachricht(AboAuftraegeErsetzen::class);
        self::assertSame('every 15 minutes', (string) $ersetzen->getTrigger());

        $kontext = new MessageContext('default', $ersetzen->getId(), $ersetzen->getTrigger(), new \DateTimeImmutable());
        $messages = [...$ersetzen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(AboAuftraegeErsetzen::class, $messages[0]->envelope);
    }

    /**
     * Die geplante Aufgabe im Claude-Abo startet der Worker erneut, sobald die Startregel es zulässt; dafür prüft der
     * Scheduler jede Minute alle Konten mit Start-Token (#322).
     */
    public function testAboAufgabeWirdJedeMinuteAufEinenStartGeprueft(): void
    {
        $starten = self::nachricht(AboAufgabeStarten::class);
        self::assertSame('every 1 minute', (string) $starten->getTrigger());

        $kontext = new MessageContext('default', $starten->getId(), $starten->getTrigger(), new \DateTimeImmutable());
        $messages = [...$starten->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(AboAufgabeStarten::class, $messages[0]->envelope);
        self::assertNull($messages[0]->envelope->jobsuchenderId, 'alle Konten');
    }

    /**
     * Abgelaufene Sessions löscht ein stündlicher Task, unabhängig davon, ob jemand die App aufruft (#141).
     */
    public function testAbgelaufeneSessionsWerdenStuendlichAufgeraeumt(): void
    {
        $trigger = self::nachricht(SessionsAufraeumen::class)->getTrigger();

        self::assertSame('every 1 hour', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-11 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(3600, $zweiter->getTimestamp() - $erster->getTimestamp());
    }

    public function testSchedulerReichtDasAufraeumenDerSessionsAnDenWorkerWeiter(): void
    {
        $aufraeumen = self::nachricht(SessionsAufraeumen::class);
        $kontext = new MessageContext('default', $aufraeumen->getId(), $aufraeumen->getTrigger(), new \DateTimeImmutable());

        $messages = [...$aufraeumen->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(SessionsAufraeumen::class, $messages[0]->envelope);
    }

    /** Nie bestätigte Konten löscht ein täglicher Task (Konzept § 4.1, #137). */
    public function testNieBestaetigteKontenWerdenTaeglichGeloescht(): void
    {
        $loeschen = self::nachricht(UnbestaetigteKontenLoeschen::class);
        $trigger = $loeschen->getTrigger();

        self::assertSame('every 1 day', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-12 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(24 * 3600, $zweiter->getTimestamp() - $erster->getTimestamp());

        $kontext = new MessageContext('default', $loeschen->getId(), $trigger, new \DateTimeImmutable());
        $messages = [...$loeschen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(UnbestaetigteKontenLoeschen::class, $messages[0]->envelope);
    }

    /** Konten, deren Löschfrist abgelaufen ist, löscht ein täglicher Task endgültig (Konzept § 4.1, #139). */
    public function testFaelligeKontenWerdenTaeglichEndgueltigGeloescht(): void
    {
        $loeschen = self::nachricht(FaelligeKontenLoeschen::class);
        $trigger = $loeschen->getTrigger();

        self::assertSame('every 1 day', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-12 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(24 * 3600, $zweiter->getTimestamp() - $erster->getTimestamp());

        $kontext = new MessageContext('default', $loeschen->getId(), $trigger, new \DateTimeImmutable());
        $messages = [...$loeschen->getMessages($kontext)];
        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(FaelligeKontenLoeschen::class, $messages[0]->envelope);
    }

    private static function vollAbgleich(?Schedule $schedule = null): RecurringMessage
    {
        return self::nachricht(BaLaufStarten::class, $schedule, QuellenLaufArt::VollAbgleich);
    }

    private static function baLaufStarten(RecurringMessage $nachricht): BaLaufStarten
    {
        $kontext = new MessageContext('default', $nachricht->getId(), $nachricht->getTrigger(), new \DateTimeImmutable());
        foreach ($nachricht->getMessages($kontext) as $message) {
            $inhalt = $message instanceof RedispatchMessage ? $message->envelope : $message;
            if ($inhalt instanceof BaLaufStarten) {
                return $inhalt;
            }
        }

        self::fail('Keine BaLaufStarten');
    }

    private static function heartbeat(): RecurringMessage
    {
        return self::nachricht(Heartbeat::class);
    }

    /**
     * Die Tagesmail prüft der Scheduler stündlich zur vollen Stunde in Europe/Berlin (Konzept § 4.8, #260), auch über
     * die Umstellung auf Sommer- und Winterzeit, gleich wann der Scheduler startet.
     */
    public function testTagesmailWirdStuendlichZurVollenStundeGeprueft(): void
    {
        $berlin = new \DateTimeZone('Europe/Berlin');
        foreach (['2026-12-25 06:47:13', '2027-03-27 12:00:01', '2027-10-30 23:59:59'] as $schedulerstart) {
            $trigger = self::nachricht(FaelligeTagesmailsEinplanen::class)->getTrigger();
            self::assertInstanceOf(StatefulTriggerInterface::class, $trigger);
            $trigger->continue(new \DateTimeImmutable($schedulerstart, $berlin));

            $lauf = $trigger->getNextRunDate(new \DateTimeImmutable($schedulerstart, $berlin));
            self::assertNotNull($lauf);
            self::assertSame('00:00', $lauf->setTimezone($berlin)->format('i:s'), $schedulerstart);
            self::assertSame(3600 - ((new \DateTimeImmutable($schedulerstart, $berlin))->getTimestamp() % 3600), $lauf->getTimestamp() - (new \DateTimeImmutable($schedulerstart, $berlin))->getTimestamp(), $schedulerstart);
        }

        // Über beide Umstellungen hinweg: jede Stunde genau eine Prüfung, immer zur vollen Stunde in Berlin
        foreach (['2027-03-28 00:00:00' => ['01:00', '03:00', '04:00', '05:00', '06:00', '07:00'], '2027-10-31 00:00:00' => ['01:00', '02:00', '02:00', '03:00', '04:00', '05:00', '06:00', '07:00']] as $start => $erwartet) {
            $trigger = self::nachricht(FaelligeTagesmailsEinplanen::class)->getTrigger();
            self::assertInstanceOf(StatefulTriggerInterface::class, $trigger);
            $lauf = new \DateTimeImmutable($start, $berlin);
            $trigger->continue($lauf);
            $uhrzeiten = [];
            foreach ($erwartet as $_) {
                $naechster = $trigger->getNextRunDate($lauf);
                self::assertNotNull($naechster);
                self::assertSame(3600, $naechster->getTimestamp() - $lauf->getTimestamp());
                $uhrzeiten[] = $naechster->setTimezone($berlin)->format('H:i');
                $lauf = $naechster;
            }
            self::assertSame($erwartet, $uhrzeiten, $start);
        }
    }

    public function testSchedulerReichtDiePruefungDerTagesmailAnDenWorkerWeiter(): void
    {
        $pruefen = self::nachricht(FaelligeTagesmailsEinplanen::class);
        $kontext = new MessageContext('default', $pruefen->getId(), $pruefen->getTrigger(), new \DateTimeImmutable());

        $messages = [...$pruefen->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(FaelligeTagesmailsEinplanen::class, $messages[0]->envelope);
    }

    /**
     * Die eine wiederkehrende Nachricht mit einer Message dieser Klasse; bei BaLaufStarten die mit der
     * angegebenen Art (Standard: regulär).
     *
     * @param class-string $klasse
     */
    private static function nachricht(string $klasse, ?Schedule $schedule = null, QuellenLaufArt $art = QuellenLaufArt::Regulaer): RecurringMessage
    {
        $nachrichten = ($schedule ?? new Schedule(new ArrayAdapter()))->getSchedule()->getRecurringMessages();

        $treffer = array_values(array_filter($nachrichten, static function (RecurringMessage $nachricht) use ($klasse, $art): bool {
            $kontext = new MessageContext('default', $nachricht->getId(), $nachricht->getTrigger(), new \DateTimeImmutable());
            foreach ($nachricht->getMessages($kontext) as $message) {
                $inhalt = $message instanceof RedispatchMessage ? $message->envelope : $message;
                if ($inhalt instanceof $klasse && (!$inhalt instanceof BaLaufStarten || $inhalt->art === $art)) {
                    return true;
                }
            }

            return false;
        }));
        self::assertCount(1, $treffer);

        return $treffer[0];
    }
}

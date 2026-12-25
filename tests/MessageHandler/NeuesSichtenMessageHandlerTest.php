<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\NeuesSichten;
use App\Message\TrefferBewerten;
use App\MessageHandler\NeuesSichtenMessageHandler;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Sichtung\Sichten;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Suchprofil\SuchprofilBearbeitung;
use App\Service\Trefferliste\Trefferfilter;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Worker;

final class NeuesSichtenMessageHandlerTest extends KernelTestCase
{
    use AsyncNachrichten;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testSichtetAusgeschriebeneStellenUndTrefferAbInteressantNachDenRegelnBeimNeuenSichten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $annasProfil = $this->suchprofilAnlegen($anna, ['PHP']);
        $this->suchprofilAnlegen($bert, ['PHP']);
        $ausgeschrieben = $this->stelleAnlegen('PHP-Entwickler');
        $weg = $this->stelleAnlegen('PHP-Entwickler Interessant');
        $this->sichten()->alleSichten($anna);
        $this->sichten()->alleSichten($bert);
        $this->sichtungVon($anna, $weg)->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable());
        $this->em()->find(Stelle::class, $weg->getId())?->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable());
        $this->em()->flush();
        $bertVorher = $this->sichtungVon($bert, $ausgeschrieben)->getGesichtetAm();

        // Das einzige Suchprofil wird deaktiviert: Anna hat kein aktives Suchprofil mehr.
        $this->bearbeitung()->umschalten($this->suchprofil($annasProfil));
        $this->handler()(new NeuesSichten((int) $anna->getId()));

        // Treffer bei „Neu“ fällt zur bloßen Sichtung zurück, Stand und Verlauf bleiben
        $neu = $this->sichtungVon($anna, $ausgeschrieben);
        self::assertFalse($neu->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $neu->getBewerbungsstand());
        self::assertCount(1, $neu->getVerlauf());
        // Treffer ab „Interessant“ bleibt Treffer, auch wenn die Stelle nicht mehr ausgeschrieben ist
        $interessant = $this->sichtungVon($anna, $weg);
        self::assertTrue($interessant->istTreffer());
        self::assertFalse($interessant->erfuelltSuchprofile());
        // Andere Jobsuchende bleiben unberührt
        $bertNachher = $this->sichtungVon($bert, $ausgeschrieben);
        self::assertTrue($bertNachher->istTreffer());
        self::assertEquals($bertVorher, $bertNachher->getGesichtetAm());
        self::assertCount(2, $this->em()->getRepository(Sichtung::class)->findBy(['jobsuchender' => $bert->getId()]));
        self::assertTrue($this->sichtungVon($bert, $weg)->istTreffer());
    }

    public function testNeueStellenBekommenBeimNeuenSichtenEineSichtung(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');

        $this->handler()(new NeuesSichten((int) $anna->getId()));

        self::assertTrue($this->sichtungVon($anna, $stelle)->istTreffer());
    }

    public function testNeueTrefferGehenZumBewertenAnDenWorker(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $this->stelleAnlegen('Java-Entwickler');

        $this->handler()(new NeuesSichten((int) $anna->getId()));

        self::assertSame(
            [$this->sichtungVon($anna, $php)->getId()],
            array_map(static fn (TrefferBewerten $nachricht): int => $nachricht->sichtungId, $this->asyncNachrichten(TrefferBewerten::class)),
        );
    }

    public function testGeloeschterJobsuchenderWirdUebersprungen(): void
    {
        $this->stelleAnlegen('PHP-Entwickler');

        $this->handler()(new NeuesSichten(4711));

        self::assertSame(0, $this->em()->getRepository(Sichtung::class)->count([]));
    }

    /**
     * Ein wartendes Konto (#198) wird übersprungen, bevor gesichtet wird; das Log nennt den Grund. Ohne diesen Zweig
     * entstünde zwar ebenfalls keine Sichtung (Sichten ruht), das Log meldete aber ein leeres Sichten.
     */
    public function testWartendesKontoWirdMitGrundImLogUebersprungen(): void
    {
        $wartend = $this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false);
        $this->suchprofilAnlegen($wartend, ['PHP']);
        $this->stelleAnlegen('PHP-Entwickler');
        $logger = new BufferingLogger();
        $handler = new NeuesSichtenMessageHandler($this->em(), $this->sichten(), $logger);

        $handler(new NeuesSichten((int) $wartend->getId()));

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        self::assertSame('Neues Sichten übersprungen: Das Konto von Jobsuchendem {id} wartet auf die Zulassung.', $logs[0][1]);
        self::assertSame(0, $this->em()->getRepository(Sichtung::class)->count([]));
    }

    public function testMehrereAenderungenKurzHintereinanderErgebenInJederReihenfolgeDenEndstand(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $java = $this->stelleAnlegen('Java-Entwickler');
        $go = $this->stelleAnlegen('Go-Entwickler');

        // Drei Änderungen kurz hintereinander, bevor der Worker etwas verarbeitet
        $profil = $this->bearbeitung()->anlegen($anna, self::angaben(['PHP']));
        $this->bearbeitung()->aendern($this->suchprofil($profil), self::angaben(['Java']));
        $this->bearbeitung()->anlegen($anna, self::angaben(['Go'], 'Go'));

        $nachrichten = $this->asyncNachrichten(NeuesSichten::class);
        self::assertCount(3, $nachrichten);

        // Schon die erste verarbeitete Message (gleich welche) ergibt den Endstand, die übrigen ändern nichts mehr.
        foreach (array_reverse($nachrichten) as $nachricht) {
            $this->handler()($nachricht);
            $this->em()->clear();

            self::assertFalse($this->sichtungVon($anna, $php)->istTreffer());
            self::assertTrue($this->sichtungVon($anna, $java)->istTreffer());
            self::assertTrue($this->sichtungVon($anna, $go)->istTreffer());
        }
        self::assertCount(3, $this->em()->getRepository(Sichtung::class)->findAll());
        self::assertCount(1, $this->sichtungVon($anna, $java)->getVerlauf());
    }

    public function testEineFruehVerarbeiteteMessageWirdVonDerLetztenAenderungUeberholt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $java = $this->stelleAnlegen('Java-Entwickler');

        // Die Message der ersten Änderung läuft, bevor die zweite gespeichert ist …
        $profil = $this->bearbeitung()->anlegen($anna, self::angaben(['PHP']));
        $this->handler()(new NeuesSichten((int) $anna->getId()));
        self::assertTrue($this->sichtungVon($anna, $php)->istTreffer());

        // … die Message der zweiten danach.
        $this->bearbeitung()->aendern($this->suchprofil($profil), self::angaben(['Java']));
        $this->handler()(new NeuesSichten((int) $anna->getId()));
        $this->em()->clear();

        self::assertFalse($this->sichtungVon($anna, $php)->istTreffer());
        self::assertTrue($this->sichtungVon($anna, $java)->istTreffer());
    }

    /**
     * #268, Kriterium 4: Das Häkchen „Treffer in die Tagesmail“ ändert weder Sichten noch Trefferliste noch Bewertung.
     * Speichern stößt zwar ein neues Sichten an, dessen Ergebnis bleibt aber gleich, und kein Treffer wird neu bewertet.
     */
    public function testDasHaekchenTrefferInDieTagesmailAendertTrefferlisteUndBewertungNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $profil = $this->bearbeitung()->anlegen($anna, self::angaben(['PHP']));
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $this->stelleAnlegen('Java-Entwickler');
        $this->handler()(new NeuesSichten((int) $anna->getId()));
        $antwort = Bewertungsantwort::pruefen(['score' => 80, 'begruendung' => 'Passt.', 'pro' => ['PHP'], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
        $this->em()->persist(new Bewertung($this->sichtungVon($anna, $php), $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable()));
        $this->em()->flush();
        $vorher = $this->trefferUndBewertungen($anna);
        self::assertSame([[(int) $php->getId(), [(int) $profil->getId()], [80]]], $vorher);
        $bewertenVorher = \count($this->asyncNachrichten(TrefferBewerten::class));

        foreach ([false, true] as $inTagesmail) {
            $angaben = self::angaben(['PHP']);
            $angaben->inTagesmail = $inTagesmail;
            $this->bearbeitung()->aendern($this->suchprofil($profil), $angaben);
            self::assertSame($inTagesmail, $this->suchprofil($profil)->istInTagesmail());
            $this->handler()(new NeuesSichten((int) $anna->getId()));
            $this->em()->clear();

            self::assertSame($vorher, $this->trefferUndBewertungen($anna), 'Häkchen '.($inTagesmail ? 'an' : 'aus'));
        }
        self::assertCount($bewertenVorher, $this->asyncNachrichten(TrefferBewerten::class), 'nichts wird neu bewertet');
    }

    public function testDieMessageLaeuftUeberDenWorker(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $this->bearbeitung()->anlegen($anna, self::angaben(['PHP']));

        // Frischer Kernel wie nach einem Neustart des Workers (siehe BaLaufPipelineTest)
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = self::getContainer();
        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());

        $dispatcher = $container->get('event_dispatcher');
        $anhalten = static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        };
        $dispatcher->addListener(WorkerRunningEvent::class, $anhalten);
        try {
            (new Worker(['async' => $async], $container->get(MessageBusInterface::class), $dispatcher))->run(['sleep' => 0]);
        } finally {
            $dispatcher->removeListener(WorkerRunningEvent::class, $anhalten);
        }

        self::assertSame(0, $async->getMessageCount());
        self::assertTrue($this->sichtungVon($anna, $stelle)->istTreffer());
    }

    /**
     * Die Trefferliste des Jobsuchenden (alle Stände) als Stelle, bestandene Suchprofile und Scores aller Bewertungen.
     *
     * @return list<array{int, list<int>, list<int>}>
     */
    private function trefferUndBewertungen(Jobsuchender $jobsuchender): array
    {
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $jobsuchender);
        [$treffer] = self::getContainer()->get(SichtungRepository::class)->trefferliste($jobsuchender, new Trefferfilter(stand: null), 50, 0);

        return array_map(fn (Sichtung $sichtung): array => [
            (int) $sichtung->getStelle()->getId(),
            $sichtung->getBestandeneSuchprofile(),
            array_map(static fn (Bewertung $bewertung): int => $bewertung->getScore(), $this->em()->getRepository(Bewertung::class)->findBy(['sichtung' => $sichtung->getId()])),
        ], $treffer);
    }

    private function handler(): NeuesSichtenMessageHandler
    {
        return self::getContainer()->get(NeuesSichtenMessageHandler::class);
    }

    private function sichten(): Sichten
    {
        return self::getContainer()->get(Sichten::class);
    }

    private function bearbeitung(): SuchprofilBearbeitung
    {
        return self::getContainer()->get(SuchprofilBearbeitung::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function sichtungVon(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $sichtung = self::getContainer()->get(SichtungRepository::class)->findOneBy(['jobsuchender' => $jobsuchender->getId(), 'stelle' => $stelle->getId()]);
        self::assertInstanceOf(Sichtung::class, $sichtung);

        return $sichtung;
    }

    private function suchprofil(Suchprofil $suchprofil): Suchprofil
    {
        $geladen = $this->em()->find(Suchprofil::class, $suchprofil->getId());
        self::assertInstanceOf(Suchprofil::class, $geladen);

        return $geladen;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords): Suchprofil
    {
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable());
        $suchprofil->aendern(self::angaben($keywords), new \DateTimeImmutable());
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }

    /**
     * @param list<string> $keywords
     */
    private static function angaben(array $keywords, string $name = 'PHP'): SuchprofilAngaben
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 30;

        return $angaben;
    }

    private function stelleAnlegen(string $titel): Stelle
    {
        $stelle = new Stelle('Beispiel GmbH', $titel, new \DateTimeImmutable());
        $this->em()->persist($stelle);
        $this->em()->flush();

        return $stelle;
    }
}

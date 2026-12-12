<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\QuellenLaufArt;
use App\Entity\Suchprofil;
use App\Message\BaAnzeigenZuordnen;
use App\Message\StellenSichten;
use App\MessageHandler\BaAnzeigenZuordnenMessageHandler;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Service\Ba\BaAbfragen;
use App\Service\Ba\BaJobsuche;
use App\Service\Ba\BaLauf;
use App\Service\Ba\BaVollAbgleichAbschluss;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Tests\BaFixturesAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Schritt 3 eines BA-Laufs im Worker: Scheitert der Abschluss des Voll-Abgleichs, darf die Folge-Message
 * StellenSichten nicht verloren gehen. Der Lauf ist dann schon beendet, eine erneut zugestellte Message
 * ordnet nichts mehr zu und könnte die Stellen nicht noch einmal zum Sichten schicken (#159).
 */
final class BaAnzeigenZuordnenMessageHandlerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testScheitertDerAbschlussLiegtStellenSichtenTrotzdemImTransport(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-28 03:00:00'));
        self::bootKernel();
        $container = self::getContainer();
        $container->set(BaJobsuche::class, BaFixturesAttrappe::jobsuche());
        $this->suchprofilAnlegen();
        $baLauf = $container->get(BaLauf::class);
        [$auftrag] = $baLauf->starten(QuellenLaufArt::VollAbgleich);
        $nachricht = $baLauf->suchen($auftrag);
        self::assertInstanceOf(BaAnzeigenZuordnen::class, $nachricht);
        self::assertSame([], $this->imTransport());

        try {
            $this->handler($this->scheiternderAbschluss())($nachricht);
            self::fail('Der Abschluss hätte scheitern müssen.');
        } catch (\RuntimeException $fehler) {
            self::assertSame('Datenbank nicht erreichbar', $fehler->getMessage());
        }

        $lauf = $container->get(QuellenLaufRepository::class)->find($nachricht->quellenLaufId);
        self::assertNotNull($lauf);
        self::assertTrue($lauf->istBeendet());
        $wartend = $this->imTransport();
        self::assertCount(1, $wartend);
        self::assertInstanceOf(StellenSichten::class, $wartend[0]);
        self::assertCount(\count(BaFixturesAttrappe::MIT_DETAILS), $wartend[0]->stellenIds);

        // Der Worker stellt die gescheiterte Message erneut zu: Der Abschluss wird nachgeholt, gesichtet wird
        // nicht doppelt.
        $this->handler($container->get(BaVollAbgleichAbschluss::class))($nachricht);

        self::assertCount(1, $this->imTransport());
    }

    private function handler(BaVollAbgleichAbschluss $abschluss): BaAnzeigenZuordnenMessageHandler
    {
        $container = self::getContainer();

        return new BaAnzeigenZuordnenMessageHandler($container->get(BaLauf::class), $abschluss, $container->get(MessageBusInterface::class));
    }

    /**
     * Abschluss, dem beim Laden der Läufe des Voll-Abgleichs die Datenbank wegbricht.
     */
    private function scheiternderAbschluss(): BaVollAbgleichAbschluss
    {
        $container = self::getContainer();
        $laeufe = new class($container->get(ManagerRegistry::class)) extends QuellenLaufRepository {
            public function desVollAbgleichs(string $quelle, \DateTimeImmutable $gestartet): array
            {
                throw new \RuntimeException('Datenbank nicht erreichbar');
            }
        };

        return new BaVollAbgleichAbschluss(
            $container->get(BaAbfragen::class),
            $laeufe,
            $container->get(AnzeigeRepository::class),
            $container->get(VerschwundeneAnzeigen::class),
            $container->get(ClockInterface::class),
        );
    }

    /**
     * @return list<object> die Messages, die im Transport async auf den Worker warten
     */
    private function imTransport(): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $messages = [];
        foreach ($async->all() as $envelope) {
            $messages[] = $envelope->getMessage();
        }

        return $messages;
    }

    private function suchprofilAnlegen(): void
    {
        $am = new \DateTimeImmutable('2026-11-20 10:00:00');
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $jobsuchender->setWohnort('München', 48.137, 11.575);
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->keywords = ['PHP'];
        $angaben->umkreisKm = 25;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }
}

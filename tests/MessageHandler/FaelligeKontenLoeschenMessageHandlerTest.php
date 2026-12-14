<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Jobsuchender;
use App\Message\FaelligeKontenLoeschen;
use App\Repository\JobsuchenderRepository;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Der tägliche Task löscht Konten endgültig, sobald 7 Tage seit dem Löschantrag um sind (#139, Konzept § 4.1).
 * Was mit dem Konto verschwindet und was bleibt, prüft KontoloeschungTest.
 */
final class FaelligeKontenLoeschenMessageHandlerTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private function konto(string $email, ?string $loeschungBeantragtAm): void
    {
        $jobsuchender = new Jobsuchender($email, new \DateTimeImmutable('2026-11-01 10:00:00'));
        $jobsuchender->setPasswort('hash');
        $jobsuchender->bestaetigen(new \DateTimeImmutable('2026-11-01 10:05:00'));
        $jobsuchender->zulassen(new \DateTimeImmutable('2026-11-01 10:05:00'));
        if (null !== $loeschungBeantragtAm) {
            $jobsuchender->loeschungBeantragen(new \DateTimeImmutable($loeschungBeantragtAm));
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($jobsuchender);
        $em->flush();
    }

    private function loeschen(): void
    {
        // ReceivedStamp: so, als käme die Message im Worker aus dem Transport, damit sie direkt verarbeitet wird
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new FaelligeKontenLoeschen(), [new ReceivedStamp('async')]);
    }

    /**
     * @return list<string>
     */
    private function adressen(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $adressen = array_map(
            static fn (Jobsuchender $jobsuchender): string => $jobsuchender->getEmail(),
            self::getContainer()->get(JobsuchenderRepository::class)->findAll(),
        );
        sort($adressen);

        return $adressen;
    }

    public function testLoeschtNurKontenDerenLoeschfristAbgelaufenIst(): void
    {
        self::mockTime('2026-12-20 12:00:00');
        $this->konto('ohne-antrag@example.org', null);
        $this->konto('faellig@example.org', '2026-12-13 12:00:00');
        $this->konto('lange-faellig@example.org', '2026-12-01 08:00:00');
        $this->konto('noch-in-der-frist@example.org', '2026-12-13 12:00:01');

        $this->loeschen();

        self::assertSame(['noch-in-der-frist@example.org', 'ohne-antrag@example.org'], $this->adressen());

        self::mockTime('2026-12-20 12:00:01');
        $this->loeschen();

        self::assertSame(['ohne-antrag@example.org'], $this->adressen());
    }

    public function testOhneFaelligeKontenPassiertNichts(): void
    {
        self::mockTime('2026-12-20 12:00:00');
        $this->konto('ohne-antrag@example.org', null);

        $this->loeschen();

        self::assertSame(['ohne-antrag@example.org'], $this->adressen());
    }
}

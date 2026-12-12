<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Jobsuchender;
use App\Entity\KontoLink;
use App\Entity\KontoLinkZweck;
use App\Message\UnbestaetigteKontenLoeschen;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Ein nie bestätigtes Konto wird erst gelöscht, wenn 7 Tage seit der Registrierung um sind und kein
 * Bestätigungslink mehr gültig ist (Konzept § 4.1, vom PO am 11.12.2026 entschieden); die Adresse ist danach
 * wieder frei.
 */
final class UnbestaetigteKontenLoeschenMessageHandlerTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private int $nummer = 0;

    private function konto(string $email, string $registriertAm, ?string $bestaetigtAm = null): Jobsuchender
    {
        $jobsuchender = new Jobsuchender($email, new \DateTimeImmutable($registriertAm));
        if (null !== $bestaetigtAm) {
            $jobsuchender->setPasswort('hash');
            $jobsuchender->bestaetigen(new \DateTimeImmutable($bestaetigtAm));
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($jobsuchender);
        $em->flush();

        return $jobsuchender;
    }

    private function link(Jobsuchender $jobsuchender, string $erstelltAm): void
    {
        $erstellt = new \DateTimeImmutable($erstelltAm);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new KontoLink($jobsuchender, KontoLinkZweck::Bestaetigen, KontoLink::hashFuer('token-'.++$this->nummer), $erstellt, $erstellt->modify('+48 hours'), 'hash'));
        $em->flush();
    }

    private function loeschen(): void
    {
        // ReceivedStamp: so, als käme die Message im Worker aus dem Transport, damit sie direkt verarbeitet wird
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new UnbestaetigteKontenLoeschen(), [new ReceivedStamp('async')]);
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

    public function testLoeschtNieBestaetigteKontenNach7TagenOhneGueltigenLink(): void
    {
        self::mockTime('2026-12-20 12:00:00');
        $this->konto('bestaetigt-alt@example.org', '2026-11-01 10:00:00', '2026-11-01 10:05:00');
        $this->link($this->konto('faellig@example.org', '2026-12-13 12:00:00'), '2026-12-13 12:00:00');
        $this->konto('faellig-ohne-link@example.org', '2026-12-01 10:00:00');
        $this->link($this->konto('zu-jung@example.org', '2026-12-14 12:00:00'), '2026-12-14 12:00:00');
        // An Tag 6 erneut registriert: Der Link gilt noch, das Konto bleibt bis zu dessen Ablauf.
        $spaeterLink = $this->konto('link-gilt-noch@example.org', '2026-12-12 10:00:00');
        $this->link($spaeterLink, '2026-12-18 12:00:01');

        $this->loeschen();

        self::assertSame(['bestaetigt-alt@example.org', 'link-gilt-noch@example.org', 'zu-jung@example.org'], $this->adressen());
        self::assertSame(2, self::getContainer()->get(KontoLinkRepository::class)->count(), 'Links gelöschter Konten sind mit weg');

        // Sobald der letzte Link abgelaufen ist, verschwindet auch dieses Konto.
        self::mockTime('2026-12-20 12:00:01');
        $this->loeschen();

        self::assertSame(['bestaetigt-alt@example.org', 'zu-jung@example.org'], $this->adressen());
    }

    public function testBestaetigteKontenBleibenAuchMitAltemLink(): void
    {
        self::mockTime('2026-12-20 12:00:00');
        $bestaetigt = $this->konto('bestaetigt@example.org', '2026-12-01 10:00:00', '2026-12-01 11:00:00');
        $this->link($bestaetigt, '2026-12-01 10:00:00');

        $this->loeschen();

        self::assertSame(['bestaetigt@example.org'], $this->adressen());
    }
}

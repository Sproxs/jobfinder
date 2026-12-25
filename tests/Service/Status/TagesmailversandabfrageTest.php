<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Entity\Jobsuchender;
use App\Service\Status\Tagesmailversandabfrage;
use App\Service\Tagesmail\Probemail;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Versand der Tagesmails auf der Statusseite (Konzept § 4.8, #269): Konten mit Tagesmail, heute verschickt, heute
 * gescheitert. „Heute“ ist der Kalendertag in Europe/Berlin, egal in welcher Zeitzone PHP läuft.
 */
final class TagesmailversandabfrageTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private string $zeitzoneVorher;

    protected function setUp(): void
    {
        $this->zeitzoneVorher = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->zeitzoneVorher);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function zeitzonen(): iterable
    {
        yield 'PHP in Europe/Berlin (Container, Server)' => ['Europe/Berlin'];
        yield 'PHP in UTC (CI)' => ['UTC'];
    }

    #[DataProvider('zeitzonen')]
    public function testZaehltAlleKontenMitEingeschalteterTagesmailAuchUnbestaetigteWartendeUndInDerLoeschfristNurAusgeschalteteNicht(string $zeitzone): void
    {
        $this->jetzt($zeitzone, '2026-12-25 10:00:00');
        $this->konto('anna@example.org');
        $this->konto('bernd@example.org');
        $this->konto('aus@example.org', eingeschaltet: false);
        $this->konto('wartend@example.org', zugelassen: false);
        $loeschfrist = $this->konto('loeschfrist@example.org');
        $loeschfrist->loeschungBeantragen(new \DateTimeImmutable('2026-12-24 10:00:00'));
        $unbestaetigt = new Jobsuchender('unbestaetigt@example.org', new \DateTimeImmutable('2026-12-24 10:00:00'));
        $unbestaetigt->tagesmailEinschalten(new \DateTimeImmutable('2026-12-24 10:00:00'));
        $this->em()->persist($unbestaetigt);
        $this->em()->flush();

        $zahlen = $this->abfrage()->abfragen();

        self::assertSame(5, $zahlen->mitTagesmail, 'Anna, Bernd, wartend, Löschfrist, unbestätigt');
        self::assertSame(0, $zahlen->heuteVerschickt);
        self::assertSame(0, $zahlen->heuteGescheitert);
    }

    #[DataProvider('zeitzonen')]
    public function testHeuteVerschicktZaehltMailsSeitMitternachtInBerlinAuchDieLetzteVorDemEnde(string $zeitzone): void
    {
        $this->jetzt($zeitzone, '2026-12-25 10:00:00');
        $this->verschickt($this->konto('heute@example.org'), '2026-12-25 07:00:00');
        $this->verschickt($this->konto('kurz-nach-mitternacht@example.org'), '2026-12-25 00:00:30');
        $this->verschickt($this->konto('gestern-spaet@example.org'), '2026-12-24 23:59:30');
        // Die letzte Mail nach 60 Tagen ohne Nutzung (#266) schaltet die Tagesmail aus; verschickt ist sie trotzdem.
        $letzte = $this->konto('letzte@example.org');
        $this->verschickt($letzte, '2026-12-25 08:00:00');
        $letzte->tagesmailWegenNichtnutzungBeenden();
        // Ein Durchlauf ohne Neues schickt nichts
        $ohneMail = $this->konto('ohne-mail@example.org');
        $ohneMail->tagesmailGeprueft($this->berlin('2026-12-25 07:00:00'), false);
        $this->em()->flush();

        $zahlen = $this->abfrage()->abfragen();

        self::assertSame(4, $zahlen->mitTagesmail);
        self::assertSame(3, $zahlen->heuteVerschickt);
        self::assertSame(0, $zahlen->heuteGescheitert);
    }

    #[DataProvider('zeitzonen')]
    public function testGescheitertZaehltNurBisDieMailAmSelbenTagDochNochRausgeht(string $zeitzone): void
    {
        $this->jetzt($zeitzone, '2026-12-25 12:00:00');
        $this->gescheitert($this->konto('heute@example.org'), '2026-12-25 07:00:10');
        $this->gescheitert($this->konto('gestern@example.org'), '2026-12-24 23:59:30');
        $spaeter = $this->konto('spaeter-doch@example.org');
        $this->gescheitert($spaeter, '2026-12-25 07:00:10');
        $this->verschickt($spaeter, '2026-12-25 09:30:00');
        // Gestern verschickt, heute gescheitert: heute gescheitert
        $gestern = $this->konto('gestern-verschickt@example.org');
        $this->verschickt($gestern, '2026-12-24 07:00:00');
        $this->gescheitert($gestern, '2026-12-25 07:00:10');

        $zahlen = $this->abfrage()->abfragen();

        self::assertSame(4, $zahlen->mitTagesmail);
        self::assertSame(1, $zahlen->heuteVerschickt);
        self::assertSame(2, $zahlen->heuteGescheitert);
    }

    public function testEineProbemailZaehltNicht(): void
    {
        $this->jetzt('Europe/Berlin', '2026-12-25 10:00:00');
        $anna = $this->konto('anna@example.org');

        self::getContainer()->get(Probemail::class)->senden($anna);
        $this->em()->clear();

        self::assertCount(1, self::getMailerMessages(), 'die Probemail ging raus');
        $zahlen = $this->abfrage()->abfragen();
        self::assertSame(1, $zahlen->mitTagesmail);
        self::assertSame(0, $zahlen->heuteVerschickt);
        self::assertSame(0, $zahlen->heuteGescheitert);
    }

    private function jetzt(string $zeitzone, string $berlinerZeit): void
    {
        date_default_timezone_set($zeitzone);
        self::mockTime($this->berlin($berlinerZeit));
    }

    /**
     * Ein Zeitpunkt in Berliner Zeit, umgerechnet in die Zeitzone von PHP, wie Doctrine ihn speichert.
     */
    private function berlin(string $zeit): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private function konto(string $email, bool $eingeschaltet = true, bool $zugelassen = true): Jobsuchender
    {
        $konto = $this->jobsuchendenAnlegen($email, zugelassen: $zugelassen);
        if ($eingeschaltet) {
            $konto->tagesmailEinschalten($this->berlin('2026-12-20 10:00:00'));
            $this->em()->flush();
        }

        return $konto;
    }

    private function verschickt(Jobsuchender $konto, string $berlinerZeit): void
    {
        $konto->tagesmailGeprueft($this->berlin($berlinerZeit), true);
        $this->em()->flush();
    }

    private function gescheitert(Jobsuchender $konto, string $berlinerZeit): void
    {
        $konto->tagesmailGescheitert($this->berlin($berlinerZeit));
        $this->em()->flush();
    }

    private function abfrage(): Tagesmailversandabfrage
    {
        return self::getContainer()->get(Tagesmailversandabfrage::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

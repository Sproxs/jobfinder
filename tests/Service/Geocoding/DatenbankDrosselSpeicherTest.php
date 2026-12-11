<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Service\Geocoding\DatenbankDrosselSpeicher;
use App\Service\Geocoding\DrosselSpeicher;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DatenbankDrosselSpeicherTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private const float JETZT = 1795435200.25; // 23.11.2026 12:00:00,25 UTC

    private function speicher(): DatenbankDrosselSpeicher
    {
        return self::getContainer()->get(DatenbankDrosselSpeicher::class);
    }

    public function testErsteReservierungIstSofortFrei(): void
    {
        self::assertSame(self::JETZT, $this->speicher()->reserviere(self::JETZT, 1.0, self::JETZT + 5.0));
    }

    public function testFolgendeReservierungenLiegenJeEineSekundeAuseinander(): void
    {
        $speicher = $this->speicher();

        $erste = $speicher->reserviere(self::JETZT, 1.0, self::JETZT + 5.0);
        $zweite = $speicher->reserviere(self::JETZT, 1.0, self::JETZT + 5.0);
        $dritte = $speicher->reserviere(self::JETZT + 0.5, 1.0, self::JETZT + 5.5);

        self::assertNotNull($erste);
        self::assertNotNull($zweite);
        self::assertNotNull($dritte);
        self::assertEqualsWithDelta(self::JETZT + 1.0, $zweite, 0.000001);
        self::assertEqualsWithDelta(self::JETZT + 2.0, $dritte, 0.000001);
    }

    public function testNachDemAbstandIstSofortWiederFrei(): void
    {
        $speicher = $this->speicher();

        $speicher->reserviere(self::JETZT, 1.0, self::JETZT + 5.0);
        $spaeter = $speicher->reserviere(self::JETZT + 3.0, 1.0, self::JETZT + 8.0);

        self::assertNotNull($spaeter);
        self::assertEqualsWithDelta(self::JETZT + 3.0, $spaeter, 0.000001);
    }

    public function testZuSpaeteFreigabeWirdNichtReserviert(): void
    {
        $speicher = $this->speicher();
        $speicher->reserviere(self::JETZT, 1.0, self::JETZT);

        self::assertNull($speicher->reserviere(self::JETZT, 1.0, self::JETZT + 0.5));

        // Die abgelehnte Anfrage hat nichts reserviert
        $naechste = $speicher->reserviere(self::JETZT, 1.0, self::JETZT + 5.0);
        self::assertNotNull($naechste);
        self::assertEqualsWithDelta(self::JETZT + 1.0, $naechste, 0.000001);
    }

    public function testZweiVerbindungenTeilenSichDieFreigaben(): void
    {
        // Zweite, eigene Datenbankverbindung wie in einem anderen Prozess (z. B. worker)
        $parameter = self::getContainer()->get(Connection::class)->getParams();
        $host = $parameter['host'] ?? null;
        $port = $parameter['port'] ?? null;
        $user = $parameter['user'] ?? null;
        $passwort = $parameter['password'] ?? null;
        $datenbank = $parameter['dbname'] ?? null;
        self::assertIsString($host);
        self::assertIsInt($port);
        self::assertIsString($user);
        self::assertIsString($passwort);
        self::assertIsString($datenbank);
        $andererProzess = new DatenbankDrosselSpeicher(DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $host,
            'port' => $port,
            'user' => $user,
            'password' => $passwort,
            'dbname' => $datenbank,
        ]));

        $erste = $this->speicher()->reserviere(self::JETZT, 1.0, self::JETZT + 5.0);
        $zweite = $andererProzess->reserviere(self::JETZT, 1.0, self::JETZT + 5.0);

        self::assertSame(self::JETZT, $erste);
        self::assertNotNull($zweite);
        self::assertEqualsWithDelta(self::JETZT + 1.0, $zweite, 0.000001);
    }

    public function testDieDrosselImContainerNutztDieDatenbank(): void
    {
        self::assertInstanceOf(DatenbankDrosselSpeicher::class, self::getContainer()->get(DrosselSpeicher::class));
    }
}

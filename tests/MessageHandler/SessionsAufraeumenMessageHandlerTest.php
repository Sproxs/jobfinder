<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Message\SessionsAufraeumen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Der stündliche Task löscht abgelaufene Sessions (#141), auch wenn niemand die App aufruft und die
 * Garbage Collection von PHP deshalb nie läuft.
 */
final class SessionsAufraeumenMessageHandlerTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    public function testLoeschtNurAbgelaufeneSessions(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $verbindung = $container->get(Connection::class);
        $verbindung->executeStatement('DELETE FROM sessions');
        $jetzt = self::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00', new \DateTimeZone('Europe/Berlin')))->now()->getTimestamp();

        // sess_lifetime ist beim PdoSessionHandler der Ablaufzeitpunkt (Unix-Zeit)
        foreach (['abgelaufen' => $jetzt - 1, 'laeuft-gerade-ab' => $jetzt, 'aktiv' => $jetzt + 14 * 24 * 3600] as $id => $ablauf) {
            $verbindung->executeStatement(
                "INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (:id, '', :ablauf, :zeit)",
                ['id' => $id, 'ablauf' => $ablauf, 'zeit' => $jetzt - 3600],
            );
        }

        // ReceivedStamp: so, als käme die Message im Worker aus dem Transport, damit sie direkt verarbeitet wird
        $container->get(MessageBusInterface::class)->dispatch(new SessionsAufraeumen(), [new ReceivedStamp('async')]);

        // Wie PdoSessionHandler::read: abgelaufen ist eine Session erst, wenn sess_lifetime vor jetzt liegt
        self::assertSame(['aktiv', 'laeuft-gerade-ab'], $verbindung->fetchFirstColumn('SELECT sess_id FROM sessions ORDER BY sess_id'));
    }

    /**
     * Sitzungen ohne Anmeldung laufen nach 24 Minuten ab (Entscheidung des PO vom 11.12.2026); der nächste
     * stündliche Lauf löscht sie, während eine gleich alte angemeldete Session bleibt.
     */
    public function testLoeschtSitzungenOhneAnmeldungFrueher(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $verbindung = $container->get(Connection::class);
        $verbindung->executeStatement('DELETE FROM sessions');
        $jetzt = self::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00', new \DateTimeZone('Europe/Berlin')))->now()->getTimestamp();
        $letzteAnfrage = $jetzt - 3600;

        $lebensdauer = [
            'angemeldet' => $container->getParameter('jobfinder.session_lebensdauer_angemeldet'),
            'ohne-anmeldung' => $container->getParameter('jobfinder.session_lebensdauer_ohne_anmeldung'),
        ];
        self::assertSame(['angemeldet' => 14 * 24 * 3600, 'ohne-anmeldung' => 24 * 60], $lebensdauer);
        foreach ($lebensdauer as $id => $sekunden) {
            $verbindung->executeStatement(
                "INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (:id, '', :ablauf, :zeit)",
                ['id' => $id, 'ablauf' => $letzteAnfrage + $sekunden, 'zeit' => $letzteAnfrage],
            );
        }

        $container->get(MessageBusInterface::class)->dispatch(new SessionsAufraeumen(), [new ReceivedStamp('async')]);

        self::assertSame(['angemeldet'], $verbindung->fetchFirstColumn('SELECT sess_id FROM sessions ORDER BY sess_id'));
    }
}

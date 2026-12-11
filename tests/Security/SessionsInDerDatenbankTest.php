<?php

declare(strict_types=1);

namespace App\Tests\Security;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Sessions liegen in PostgreSQL (Tabelle `sessions`), damit eine Anmeldung einen Neustart von `app`
 * übersteht (#141). In der Test-Umgebung nutzen die Web-Tests weiter den Mock-Speicher; hier wird
 * der Handler selbst gegen die Test-Datenbank geprüft.
 */
final class SessionsInDerDatenbankTest extends KernelTestCase
{
    private const int VIERZEHN_TAGE = 14 * 24 * 3600;

    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->executeStatement('DELETE FROM sessions');
    }

    public function testDieTabelleKommtAusDerMigration(): void
    {
        $spalten = $this->verbindung->fetchAllKeyValue(
            "SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'sessions' ORDER BY column_name",
        );

        self::assertSame([
            'sess_data' => 'bytea',
            'sess_id' => 'character varying',
            'sess_lifetime' => 'integer',
            'sess_time' => 'integer',
        ], $spalten);
    }

    public function testDerSessionHandlerSchreibtInDieDatenbank(): void
    {
        $handler = $this->handler();

        $handler->open('', 'PHPSESSID');
        self::assertSame('', $handler->read('sitzung-1'));
        $handler->write('sitzung-1', 'angemeldet|b:1;');
        $handler->close();

        $zeile = $this->verbindung->fetchAssociative("SELECT sess_lifetime, sess_time FROM sessions WHERE sess_id = 'sitzung-1'");
        self::assertIsArray($zeile);
        self::assertEqualsWithDelta(time(), $zeile['sess_time'], 5);
        // sess_lifetime ist der Ablaufzeitpunkt: 14 Tage nach dem Schreiben
        self::assertEqualsWithDelta(time() + self::VIERZEHN_TAGE, $zeile['sess_lifetime'], 5);

        // Ein neuer Handler (wie nach einem Neustart von app) liest dieselbe Session.
        self::ensureKernelShutdown();
        $handler = $this->handler();
        $handler->open('', 'PHPSESSID');
        self::assertSame('angemeldet|b:1;', $handler->read('sitzung-1'));
        $handler->close();
    }

    public function testDieSessionLebtVierzehnTageOhneAnfrage(): void
    {
        $optionen = self::getContainer()->getParameter('session.storage.options');

        self::assertSame(self::VIERZEHN_TAGE, $optionen['gc_maxlifetime']);
        // Das Cookie gilt bis zum Schließen des Browsers („angemeldet bleiben“ ist nicht im Umfang).
        self::assertSame(0, $optionen['cookie_lifetime']);
    }

    public function testAbgelaufeneSessionsWerdenAufgeraeumt(): void
    {
        $optionen = self::getContainer()->getParameter('session.storage.options');
        // PHP ruft gc() bei gc_probability/gc_divisor der Session-Starts auf.
        self::assertGreaterThan(0, $optionen['gc_probability']);
        self::assertGreaterThan(0, $optionen['gc_divisor']);

        $jetzt = time();
        $this->session('abgelaufen', ablauf: $jetzt - 60);
        $this->session('aktiv', ablauf: $jetzt + self::VIERZEHN_TAGE);

        $handler = $this->handler();
        $handler->open('', 'PHPSESSID');
        $handler->read('aktiv');
        $handler->gc(self::VIERZEHN_TAGE);
        $handler->close();

        self::assertSame(['aktiv'], $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions ORDER BY sess_id'));
    }

    /**
     * Abmelden löscht die Session sofort aus der Datenbank, nicht erst nach 14 Tagen (Datenschutzerklärung,
     * Speicherdauer). Die Web-Tests nutzen den Mock-Speicher, deshalb hier mit dem echten Session-Speicher von PHP
     * und dem Handler aus der Konfiguration; abgemeldet wird über die Logout-Listener der Firewall `main`. Eigener
     * Prozess, weil PHP eine Session nur startet, solange noch keine Ausgabe gesendet wurde.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAbmeldenLoeschtDieSessionSofort(): void
    {
        $handler = $this->handler();

        $session = self::nativeSession($handler);
        $session->set('angemeldet', true);
        $session->save();
        $id = $session->getId();
        self::assertSame([$id], $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions'));

        // Nächste Anfrage mit demselben Cookie: Abmelden
        $session = self::nativeSession($handler);
        $session->setId($id);
        $session->start();
        $anfrage = Request::create('/abmelden');
        $anfrage->setSession($session);
        self::getContainer()->get('request_stack')->push($anfrage);
        $firewall = self::getContainer()->get('security.event_dispatcher.main');
        self::assertInstanceOf(EventDispatcherInterface::class, $firewall);
        $firewall->dispatch(new LogoutEvent($anfrage, null));

        self::assertNotContains($id, $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions'));
        $session->save();
        self::assertNotContains($id, $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions'));
        self::assertFalse($session->has('angemeldet'));
    }

    private static function nativeSession(PdoSessionHandler $handler): Session
    {
        return new Session(new NativeSessionStorage(['use_cookies' => false, 'cache_limiter' => ''], $handler));
    }

    private function handler(): PdoSessionHandler
    {
        $handler = self::getContainer()->get('session.handler');
        self::assertInstanceOf(PdoSessionHandler::class, $handler);

        return $handler;
    }

    /**
     * `sess_lifetime` enthält beim PdoSessionHandler den Ablaufzeitpunkt (Unix-Zeit), nicht die Dauer.
     */
    private function session(string $id, int $ablauf): void
    {
        $this->verbindung->executeStatement(
            "INSERT INTO sessions (sess_id, sess_data, sess_lifetime, sess_time) VALUES (:id, '', :ablauf, :zeit)",
            ['id' => $id, 'ablauf' => $ablauf, 'zeit' => time()],
        );
    }
}

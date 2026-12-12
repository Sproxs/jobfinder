<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Service\Konto\Kontoloeschung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Sessions liegen in PostgreSQL (Tabelle `sessions`), damit eine Anmeldung einen Neustart von `app`
 * übersteht (#141). In der Test-Umgebung nutzen die Web-Tests weiter den Mock-Speicher; hier wird
 * der Handler selbst gegen die Test-Datenbank geprüft.
 *
 * Lebensdauer (Entscheidung des PO vom 11.12.2026): 14 Tage nach erfolgreicher Anmeldung, Sitzungen ohne Anmeldung
 * (auch nach einem gescheiterten Anmeldeversuch) höchstens 24 Minuten.
 */
final class SessionsInDerDatenbankTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const int VIERZEHN_TAGE = 14 * 24 * 3600;
    private const int VIERUNDZWANZIG_MINUTEN = 24 * 60;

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
        // sess_lifetime ist der Ablaufzeitpunkt. Ohne angemeldete Session (hier gar keine) gelten 24 Minuten.
        self::assertEqualsWithDelta(time() + self::VIERUNDZWANZIG_MINUTEN, $zeile['sess_lifetime'], 5);

        // Ein neuer Handler (wie nach einem Neustart von app) liest dieselbe Session.
        self::ensureKernelShutdown();
        $handler = $this->handler();
        $handler->open('', 'PHPSESSID');
        self::assertSame('angemeldet|b:1;', $handler->read('sitzung-1'));
        $handler->close();
    }

    public function testDasCookieGiltBisZumSchliessenDesBrowsers(): void
    {
        $optionen = self::getContainer()->getParameter('session.storage.options');

        // „Angemeldet bleiben“ ist nicht im Umfang.
        self::assertSame(0, $optionen['cookie_lifetime']);
    }

    /**
     * Ein Aufruf ohne Anmeldung (etwa von einem Bot) und ein gescheiterter Anmeldeversuch, auch mit einer fremden
     * E-Mail-Adresse, legen eine Session an, die nach 24 Minuten abläuft, nicht nach 14 Tagen.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSitzungOhneAnmeldungLebtHoechstensVierundzwanzigMinuten(): void
    {
        [$antwort, $id] = $this->anfrage(Request::create('/'));
        self::assertWeiterleitung('/anmelden', $antwort);
        $sitzung = $this->sitzung($id);
        self::assertStringContainsString('_security.main.target_path', $sitzung['daten']);
        self::assertEqualsWithDelta(time() + self::VIERUNDZWANZIG_MINUTEN, $sitzung['ablauf'], 5);

        [$antwort, $id] = $this->anfrage(self::anmeldung('fremd@example.org', 'ein-falsches-passwort'), $id);
        self::assertWeiterleitung('/anmelden', $antwort);
        $sitzung = $this->sitzung($id);
        self::assertStringContainsString('fremd@example.org', $sitzung['daten']);
        self::assertEqualsWithDelta(time() + self::VIERUNDZWANZIG_MINUTEN, $sitzung['ablauf'], 5);

        self::assertSame([$id], $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions'));
    }

    /**
     * Erst die erfolgreiche Anmeldung macht aus der kurzen Session eine mit 14 Tagen; jede weitere Anfrage
     * verlängert sie wieder auf 14 Tage.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNachDerAnmeldungLebtDieSitzungVierzehnTage(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        [, $ohneAnmeldung] = $this->anfrage(Request::create('/'));
        self::assertEqualsWithDelta(time() + self::VIERUNDZWANZIG_MINUTEN, $this->sitzung($ohneAnmeldung)['ablauf'], 5);

        [$antwort, $angemeldet] = $this->anfrage(self::anmeldung('nutzer@example.org', self::TEST_PASSWORT), $ohneAnmeldung);
        self::assertWeiterleitung('/', $antwort);
        // Neue Session-ID nach der Anmeldung, die alte ist gelöscht
        self::assertNotSame($ohneAnmeldung, $angemeldet);
        self::assertSame([$angemeldet], $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions'));
        self::assertStringContainsString('_security_main', $this->sitzung($angemeldet)['daten']);
        self::assertEqualsWithDelta(time() + self::VIERZEHN_TAGE, $this->sitzung($angemeldet)['ablauf'], 5);

        // Die nächste Anfrage mit demselben Cookie ist angemeldet und hält die 14 Tage.
        $this->verbindung->executeStatement('UPDATE sessions SET sess_lifetime = :ablauf', ['ablauf' => time() + 60]);
        [$antwort, $id] = $this->anfrage(Request::create('/'), $angemeldet);
        self::assertSame(200, $antwort->getStatusCode());
        self::assertSame($angemeldet, $id);
        self::assertEqualsWithDelta(time() + self::VIERZEHN_TAGE, $this->sitzung($angemeldet)['ablauf'], 5);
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

    /**
     * Der Löschantrag entfernt alle Sessions des Kontos aus der Tabelle, auch die auf anderen Geräten (#139): Sie
     * enthalten den serialisierten Jobsuchenden samt E-Mail und blieben sonst bis zu 14 Tage stehen, also über die
     * endgültige Löschung hinaus. Die Sessions anderer Konten bleiben, auch die eines Kontos, dessen ID mit der ID
     * des gelöschten beginnt (1 und 11).
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDerLoeschantragEntferntDieSessionsDesKontos(): void
    {
        [$anna, $andere] = $this->kontenAnlegen();
        $annasSessions = [$this->anmelden('anna@example.org'), $this->anmelden('anna@example.org')];
        $andereSession = $this->anmelden($andere->getEmail());
        foreach ($annasSessions as $id) {
            self::assertStringContainsString('anna@example.org', $this->sitzung($id)['daten']);
        }

        self::assertTrue(self::getContainer()->get(Kontoloeschung::class)->beantragen($anna, self::TEST_PASSWORT));

        self::assertSame([$andereSession], $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions'));
    }

    /**
     * Entsteht in der Löschfrist doch eine Session des Kontos, verschwindet sie spätestens mit der endgültigen
     * Löschung (#139).
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDieEndgueltigeLoeschungEntferntDieSessionsDesKontos(): void
    {
        [, $andere] = $this->kontenAnlegen();
        $annasSession = $this->anmelden('anna@example.org');
        $andereSession = $this->anmelden($andere->getEmail());
        self::assertStringContainsString('anna@example.org', $this->sitzung($annasSession)['daten']);
        $this->verbindung->executeStatement(
            "UPDATE jobsuchender SET loeschung_beantragt_am = NOW() - INTERVAL '8 days' WHERE email = 'anna@example.org'",
        );

        self::assertSame(1, self::getContainer()->get(Kontoloeschung::class)->faelligeLoeschen());

        self::assertSame([$andereSession], $this->verbindung->fetchFirstColumn('SELECT sess_id FROM sessions'));
    }

    /**
     * Anna bekommt die ID 1, das zurückgegebene andere Konto die ID 11.
     *
     * @return array{\App\Entity\Jobsuchender, \App\Entity\Jobsuchender}
     */
    private function kontenAnlegen(): array
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $andere = $anna;
        for ($nr = 2; $nr <= 11; ++$nr) {
            $andere = $this->jobsuchendenAnlegen(\sprintf('konto%d@example.org', $nr));
        }
        self::assertSame(1, $anna->getId());
        self::assertSame(11, $andere->getId());

        return [$anna, $andere];
    }

    /**
     * Anmelden in einer neuen Session (eigene Session-ID, wie ein weiteres Gerät).
     *
     * @return string Session-ID nach der Anmeldung
     */
    private function anmelden(string $email): string
    {
        [$antwort, $id] = $this->anfrage(self::anmeldung($email, self::TEST_PASSWORT), bin2hex(random_bytes(16)));
        self::assertWeiterleitung('/', $antwort);
        self::assertStringContainsString('_security_main', $this->sitzung($id)['daten']);

        return $id;
    }

    /**
     * Schickt eine Anfrage durch den Kernel, mit dem echten Session-Speicher von PHP und dem konfigurierten Handler
     * statt des Mock-Speichers der Web-Tests. Mit `$sessionId` kommt das Session-Cookie einer früheren Anfrage mit.
     *
     * @return array{Response, string} Antwort und Session-ID danach
     */
    private function anfrage(Request $anfrage, ?string $sessionId = null): array
    {
        $kernel = self::$booted && null !== self::$kernel ? self::$kernel : self::bootKernel();
        $session = self::nativeSession($this->handler());
        if (null !== $sessionId) {
            $session->setId($sessionId);
            $anfrage->cookies->set($session->getName(), $sessionId);
        }
        $anfrage->setSession($session);

        $antwort = $kernel->handle($anfrage);
        self::assertInstanceOf(TerminableInterface::class, $kernel);
        $kernel->terminate($anfrage, $antwort);

        return [$antwort, $session->getId()];
    }

    private static function assertWeiterleitung(string $pfad, Response $antwort): void
    {
        self::assertTrue($antwort->isRedirection(), 'Keine Weiterleitung, Status '.$antwort->getStatusCode());
        self::assertSame($pfad, parse_url((string) $antwort->headers->get('Location'), \PHP_URL_PATH));
    }

    /**
     * Anmeldeformular absenden; das CSRF-Token ist zustandslos und gilt mit passendem Origin.
     */
    private static function anmeldung(string $email, string $passwort): Request
    {
        $anfrage = Request::create('/anmelden', 'POST', ['email' => $email, 'passwort' => $passwort, '_csrf_token' => 'csrf-token']);
        $anfrage->headers->set('Origin', 'http://localhost');

        return $anfrage;
    }

    /**
     * @return array{daten: string, ablauf: int}
     */
    private function sitzung(string $id): array
    {
        $zeile = $this->verbindung->fetchAssociative('SELECT sess_data, sess_lifetime FROM sessions WHERE sess_id = :id', ['id' => $id]);
        self::assertIsArray($zeile, 'Keine Session '.$id.' in der Tabelle sessions');
        $daten = $zeile['sess_data'];
        $daten = \is_resource($daten) ? stream_get_contents($daten) : $daten;
        self::assertIsString($daten);
        self::assertIsInt($zeile['sess_lifetime']);

        return ['daten' => $daten, 'ablauf' => $zeile['sess_lifetime']];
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

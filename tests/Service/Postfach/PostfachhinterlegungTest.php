<?php

declare(strict_types=1);

namespace App\Tests\Service\Postfach;

use App\Entity\Jobsuchender;
use App\Repository\PostfachRepository;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Postfach\PostfachFehlergrund;
use App\Service\Postfach\Postfachhinterlegung;
use App\Service\Postfach\PostfachNichtGespeichert;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\NamensaufloesungAttrappe;
use App\Tests\PostfachpruefungAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Eigenes Postfach hinterlegen, ersetzen und löschen (Konzept § 4.12, #301): gespeichert erst nach erfolgreicher
 * Testmail, das App-Passwort nur verschlüsselt und in keinem Log, nur öffentliche Server.
 */
final class PostfachhinterlegungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const string PASSWORT = 'abcdwxyzefghstuv';
    private const string SERVER_SCHLUESSEL = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';
    private const string OEFFENTLICH = '142.250.27.108';

    private PostfachpruefungAttrappe $pruefung;
    private NamensaufloesungAttrappe $aufloesung;
    private MockClock $uhr;
    private BufferingLogger $logger;
    private Jobsuchender $jobsuchender;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->pruefung = new PostfachpruefungAttrappe();
        $this->aufloesung = new NamensaufloesungAttrappe(['smtp.gmail.com' => self::OEFFENTLICH, 'smtp.example.org' => '93.184.215.14']);
        $this->uhr = new MockClock(new \DateTimeImmutable('2026-12-28 18:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->logger = new BufferingLogger();
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
    }

    protected function tearDown(): void
    {
        $this->logger->cleanLogs();
        parent::tearDown();
    }

    public function testSpeichertErstNachErfolgreicherTestmailUndDasPasswortNurVerschluesselt(): void
    {
        $postfach = $this->hinterlegung()->hinterlegen($this->jobsuchender, 'anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');

        self::assertSame([['adresse' => 'anna@gmail.com', 'server' => 'smtp.gmail.com', 'port' => 465, 'passwort' => self::PASSWORT, 'ip' => self::OEFFENTLICH]], $this->pruefung->testmails);
        self::assertSame('2026-12-28 18:00', $postfach->getGeprueftAm()->format('Y-m-d H:i'));

        $zeile = $this->zeile();
        self::assertIsArray($zeile);
        self::assertSame(['anna@gmail.com', 'smtp.gmail.com', 465], [$zeile['adresse'], $zeile['server'], $zeile['port']]);
        self::assertIsString($zeile['passwort_verschluesselt']);
        self::assertStringNotContainsString(self::PASSWORT, $zeile['passwort_verschluesselt']);
        self::assertSame(self::PASSWORT, (new ApiKeyVerschluesselung(self::SERVER_SCHLUESSEL))->entschluesseln($zeile['passwort_verschluesselt']));
    }

    public function testScheitertDieTestmailWirdNichtsGespeichert(): void
    {
        $this->pruefung->scheitertMit = PostfachFehlergrund::AnmeldungAbgelehnt;

        $fehler = $this->fehler('anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');

        self::assertStringContainsString('Anmeldung abgelehnt', $fehler->getMessage());
        self::assertFalse($this->zeile());
    }

    public function testEinGescheiterterErsatzLaesstDasGespeichertePostfachUnveraendert(): void
    {
        $this->hinterlegung()->hinterlegen($this->jobsuchender, 'anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');
        $vorher = $this->zeile();

        $this->pruefung->scheitertMit = PostfachFehlergrund::NichtErreichbar;
        $this->fehler('anna@example.org', 'anderes-passwort', 'smtp.example.org', '587');

        self::assertSame($vorher, $this->zeile());
    }

    public function testEinErfolgreicherErsatzErsetztDasPostfach(): void
    {
        $this->hinterlegung()->hinterlegen($this->jobsuchender, 'anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');
        $this->uhr->sleep(60);

        $this->hinterlegung()->hinterlegen($this->jobsuchender, 'anna@example.org', 'anderes-passwort', 'smtp.example.org', '587');

        self::assertSame(1, self::getContainer()->get(PostfachRepository::class)->count([]));
        $zeile = $this->zeile();
        self::assertIsArray($zeile);
        self::assertSame(['anna@example.org', 'smtp.example.org', 587], [$zeile['adresse'], $zeile['server'], $zeile['port']]);
        self::assertSame('2026-12-28 18:01:00', $zeile['geprueft_am']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nichtOeffentlicheAdressen(): iterable
    {
        yield 'Loopback' => ['127.0.0.1'];
        yield 'privates Netz 10' => ['10.1.2.3'];
        yield 'privates Netz 172' => ['172.18.0.5'];
        yield 'privates Netz 192' => ['192.168.1.1'];
        yield 'Link-local (Metadaten der Cloud)' => ['169.254.169.254'];
        yield 'Carrier-grade NAT' => ['100.64.0.1'];
        yield 'unbestimmt' => ['0.0.0.0'];
        yield 'Multicast' => ['224.0.0.1'];
        yield 'IPv6-Loopback' => ['::1'];
        yield 'IPv6 Unique Local' => ['fd00::25'];
        yield 'IPv6 Link-local' => ['fe80::1'];
        yield 'IPv4 in IPv6' => ['::ffff:127.0.0.1'];
    }

    #[DataProvider('nichtOeffentlicheAdressen')]
    public function testNurOeffentlicheServerKeineInternenAdressen(string $ip): void
    {
        $this->aufloesung = new NamensaufloesungAttrappe(['mail.intern.example' => $ip]);

        $fehler = $this->fehler('anna@example.org', self::PASSWORT, 'mail.intern.example', '587');

        self::assertStringContainsString('nicht im öffentlichen Internet', $fehler->getMessage());
        self::assertSame([], $this->pruefung->testmails, 'zu einem internen Server entsteht keine Verbindung');
        self::assertFalse($this->zeile());
    }

    public function testEinUnbekannterServerWirdNichtAngesprochen(): void
    {
        $fehler = $this->fehler('anna@example.org', self::PASSWORT, 'smtp.unbekannt.example', '587');

        self::assertStringContainsString('Den Server gibt es nicht', $fehler->getMessage());
        self::assertSame([], $this->pruefung->testmails);
    }

    public function testEinUnverschluesselterPortWirdNichtAngesprochen(): void
    {
        $fehler = $this->fehler('anna@example.org', self::PASSWORT, 'smtp.example.org', '25');

        self::assertStringContainsString('Der Port ist 465', $fehler->getMessage());
        self::assertSame([], $this->pruefung->testmails);
        self::assertSame([], $this->aufloesung->aufrufe);
    }

    public function testDasPasswortStehtInKeinemLogUndInKeinerMeldung(): void
    {
        $this->hinterlegung()->hinterlegen($this->jobsuchender, 'anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');
        foreach (PostfachFehlergrund::cases() as $grund) {
            $this->pruefung->scheitertMit = $grund;
            $fehler = $this->fehler('anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');
            self::assertStringNotContainsString(self::PASSWORT, $fehler->getMessage());
        }
        $this->aufloesung = new NamensaufloesungAttrappe(['smtp.gmail.com' => '10.0.0.1']);
        $this->fehler('anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');

        $logs = $this->logger->cleanLogs();
        self::assertNotEmpty($logs);
        $alles = json_encode($logs, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString(self::PASSWORT, $alles);
        self::assertStringNotContainsString(base64_encode(self::PASSWORT), $alles);
        self::assertStringNotContainsString('anna@gmail.com', $alles, 'auch die Adresse steht nicht im Log');
    }

    public function testBeiGmailZaehlenDieLeerzeichenDesAppPasswortsNicht(): void
    {
        $this->hinterlegung()->hinterlegen($this->jobsuchender, 'anna@gmail.com', 'abcd wxyz efgh stuv', 'smtp.gmail.com', '465');

        self::assertSame(self::PASSWORT, $this->pruefung->testmails[0]['passwort']);
    }

    public function testOhnePasswortOderMitSteuerzeichenWirdNichtsGeprueft(): void
    {
        self::assertStringContainsString('App-Passwort eingeben', $this->fehler('anna@example.org', '', 'smtp.example.org', '587')->getMessage());
        self::assertStringContainsString('Zeichen', $this->fehler('anna@example.org', "abc\r\nAUTH", 'smtp.example.org', '587')->getMessage());
        self::assertSame([], $this->pruefung->testmails);
    }

    public function testOhneServerSchluesselLaesstSichKeinPostfachSpeichern(): void
    {
        $fehler = $this->fehler('anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465', '');

        self::assertStringContainsString('LLM_KEY_SCHLUESSEL', $fehler->getMessage());
        self::assertSame([], $this->pruefung->testmails);
    }

    public function testHoechstensFuenfTestmailsProStunde(): void
    {
        $hinterlegung = $this->hinterlegung();
        $this->pruefung->scheitertMit = PostfachFehlergrund::AnmeldungAbgelehnt;
        for ($i = 0; $i < Postfachhinterlegung::PRUEFUNGEN_PRO_STUNDE; ++$i) {
            try {
                $hinterlegung->hinterlegen($this->jobsuchender, 'anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');
            } catch (PostfachNichtGespeichert) {
            }
        }

        try {
            $hinterlegung->hinterlegen($this->jobsuchender, 'anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');
            self::fail('Die sechste Testmail in der Stunde darf nicht rausgehen.');
        } catch (PostfachNichtGespeichert $e) {
            self::assertStringContainsString('Höchstens 5 Testmails pro Stunde', $e->getMessage());
        }
        self::assertCount(Postfachhinterlegung::PRUEFUNGEN_PRO_STUNDE, $this->pruefung->testmails);
    }

    public function testLoeschenEntferntDenZugang(): void
    {
        $this->hinterlegung()->hinterlegen($this->jobsuchender, 'anna@gmail.com', self::PASSWORT, 'smtp.gmail.com', '465');

        self::assertTrue($this->hinterlegung()->loeschen($this->jobsuchender));

        self::assertFalse($this->zeile());
        self::assertFalse($this->hinterlegung()->loeschen($this->jobsuchender));
    }

    private function hinterlegung(string $serverSchluessel = self::SERVER_SCHLUESSEL): Postfachhinterlegung
    {
        $container = self::getContainer();

        return new Postfachhinterlegung(
            new ApiKeyVerschluesselung($serverSchluessel),
            $this->pruefung,
            $this->aufloesung,
            $container->get(PostfachRepository::class),
            $container->get(EntityManagerInterface::class),
            new RateLimiterFactory(['id' => 'postfach_pruefung', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'], new InMemoryStorage()),
            $this->uhr,
            $this->logger,
        );
    }

    private function fehler(string $adresse, string $passwort, string $server, string $port, string $serverSchluessel = self::SERVER_SCHLUESSEL): PostfachNichtGespeichert
    {
        try {
            $this->hinterlegung($serverSchluessel)->hinterlegen($this->jobsuchender, $adresse, $passwort, $server, $port);
        } catch (PostfachNichtGespeichert $e) {
            return $e;
        }
        self::fail('Das Postfach hätte nicht gespeichert werden dürfen.');
    }

    /**
     * @return array<string, mixed>|false
     */
    private function zeile(): array|false
    {
        return $this->db()->fetchAssociative('SELECT adresse, passwort_verschluesselt, server, port, geprueft_am FROM postfach WHERE jobsuchender_id = ?', [$this->jobsuchender->getId()]);
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

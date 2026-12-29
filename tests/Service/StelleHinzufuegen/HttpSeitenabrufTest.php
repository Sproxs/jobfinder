<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Service\StelleHinzufuegen\HttpSeitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\NamensaufloesungAttrappe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Abgesicherter Abruf einer fremden Seite für „Stelle per URL“ (Konzept § 4.3 „Manuell“, F7 in #86): nur http/https,
 * nie an private, lokale oder Link-local-Adressen (auch nicht nach DNS-Auflösung oder Weiterleitung), höchstens 2 MB
 * und 10 s, die Namensauflösung eingeschlossen. Ohne Netz: Der HTTP-Client ist ein MockHttpClient hinter dem echten
 * Schutz von Symfony, die Namen löst eine NamensaufloesungAttrappe auf. Der Schutz von Symfony bekommt hier keine
 * eigene DNS-Tabelle: Käme die Adresse nicht vom Abruf selbst (Option „resolve“), fände er die Beispiel-Hosts nicht.
 */
final class HttpSeitenabrufTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/manuell/';

    /** Öffentliche Adressen für die Hosts der Tests; intern.firma.example zeigt ins interne Netz */
    private const array DNS = [
        'www.firma.example' => '93.184.215.14',
        'jobs.firma.example' => '93.184.215.15',
        'intern.firma.example' => '10.0.0.7',
        'metadaten.firma.example' => '169.254.169.254',
        'v6-intern.firma.example' => 'fd00::7',
        'v6.firma.example' => '2606:2800:21f:cb07:6820:80da:af6b:8b2c',
        'www.xn--mller-kva.example' => '93.184.215.16',
        '2130706433' => '127.0.0.1',
        'localhost' => '127.0.0.1',
    ];

    private const string URL = 'https://www.firma.example/jobs/4711';

    private int $anfragen = 0;

    private NamensaufloesungAttrappe $namen;

    private LoggerInterface $logger;

    /** @var \ArrayObject<int, array{meldung: string, kontext: array<mixed>}> */
    private \ArrayObject $log;

    protected function setUp(): void
    {
        $this->log = new \ArrayObject();
        $this->logger = new class($this->log) extends AbstractLogger {
            /**
             * @param \ArrayObject<int, array{meldung: string, kontext: array<mixed>}> $log
             */
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->log->append(['meldung' => (string) $message, 'kontext' => $context]);
            }
        };
        $this->namen = new NamensaufloesungAttrappe(self::DNS);
    }

    public function testHoltDieSeitePerGetMitBegrenzterZeit(): void
    {
        $antwort = self::html((string) file_get_contents(self::FIXTURES.'karriereseite.html'));
        $client = $this->client($antwort);

        $seite = $this->abruf($client)->abrufen(self::URL);

        self::assertSame(1, $this->anfragen);
        self::assertSame('GET', $antwort->getRequestMethod());
        self::assertSame(self::URL, $antwort->getRequestUrl());
        $optionen = $antwort->getRequestOptions();
        self::assertIsFloat($optionen['timeout']);
        self::assertGreaterThan(9.0, $optionen['timeout']);
        self::assertLessThanOrEqual(10.0, $optionen['timeout']);
        self::assertIsFloat($optionen['max_duration']);
        self::assertLessThanOrEqual(10.0, $optionen['max_duration']);
        self::assertSame(0, $optionen['max_redirects'], 'Weiterleitungen folgt der Abruf selbst');
        self::assertIsArray($optionen['headers']);
        self::assertContains('Accept-Language: de-DE,de;q=0.9,en;q=0.5', $optionen['headers']);
        self::assertSame('text/html', $seite->inhaltstyp);
        self::assertSame('utf-8', $seite->zeichensatz);
        self::assertStringStartsWith("# PHP-Entwickler (m/w/d) Symfony\n\n- Beispiel Software GmbH", $seite->text());
    }

    public function testZeichensatzAusDemHeader(): void
    {
        $client = $this->client(self::html((string) file_get_contents(self::FIXTURES.'jobboerse-latin1.html'), 'text/html; charset=ISO-8859-1'));

        $seite = $this->abruf($client)->abrufen('http://jobs.firma.example/stelle?id=42');

        self::assertSame('iso-8859-1', $seite->zeichensatz);
        self::assertStringContainsString('Musterhandel Süd GmbH & Co. KG', $seite->text());
    }

    public function testEinfacherTextIstErlaubt(): void
    {
        $client = $this->client(self::html("Koch gesucht\r\n\r\nAb sofort.", 'text/plain'));

        self::assertSame("Koch gesucht\n\nAb sofort.", $this->abruf($client)->abrufen(self::URL)->text());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keinHttp(): iterable
    {
        yield 'ftp' => ['ftp://www.firma.example/stelle.txt'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'gopher' => ['gopher://www.firma.example:70/_GET'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,<h1>Stelle</h1>'];
        yield 'ohne Schema' => ['www.firma.example/jobs/4711'];
        yield 'protokollrelativ' => ['//www.firma.example/jobs/4711'];
        yield 'ohne Host' => ['https:///jobs/4711'];
        yield 'mit Leerzeichen' => ['https://www.firma.example/jobs/47 11'];
        yield 'leer' => [''];
        yield 'zu lang' => ['https://www.firma.example/'.str_repeat('a', 2000)];
    }

    #[DataProvider('keinHttp')]
    public function testNurHttpUndHttps(string $url): void
    {
        $client = $this->client(self::html('<p>nie abgerufen</p>'));

        $this->fehlschlag($client, $url, 'Bitte gib einen vollständigen Link mit http:// oder https:// an.');
        self::assertSame(0, $this->anfragen);
    }

    public function testHttpUndHttpsInGrossbuchstaben(): void
    {
        $client = $this->client([self::html('<p>eins</p>'), self::html('<p>zwei</p>')]);

        self::assertSame('eins', $this->abruf($client)->abrufen('HTTPS://www.firma.example/a')->text());
        self::assertSame('zwei', $this->abruf($client)->abrufen('Http://www.firma.example/b')->text());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function interneAdressen(): iterable
    {
        yield 'Loopback' => ['http://127.0.0.1/'];
        yield 'Loopback mit Port' => ['http://127.1.2.3:8080/admin'];
        yield '10.0.0.0/8' => ['http://10.0.0.1/'];
        yield '172.16.0.0/12' => ['http://172.16.5.4/'];
        yield '192.168.0.0/16' => ['http://192.168.178.1/'];
        yield 'Link-local (Cloud-Metadaten)' => ['http://169.254.169.254/latest/meta-data/'];
        yield '0.0.0.0' => ['http://0.0.0.0/'];
        yield 'Carrier-grade NAT' => ['http://100.64.0.1/'];
        yield 'IPv6 Loopback' => ['http://[::1]/'];
        yield 'IPv6 Link-local' => ['http://[fe80::1]/'];
        yield 'IPv6 Unique Local' => ['https://[fd00::1]/'];
        yield 'IPv4 in IPv6' => ['http://[::ffff:127.0.0.1]/'];
        yield 'Name, der auf 10.0.0.7 zeigt' => ['https://intern.firma.example/'];
        yield 'Name, der auf 169.254.169.254 zeigt' => ['http://metadaten.firma.example/'];
        yield 'Name, der auf fd00::7 zeigt' => ['http://v6-intern.firma.example/'];
        yield 'localhost' => ['http://localhost:8000/'];
        yield 'IPv4 als Zahl' => ['http://2130706433/'];
        yield 'Name, den es nicht gibt' => ['https://gibt-es-nicht.firma.example/'];
    }

    #[DataProvider('interneAdressen')]
    public function testNieAnPrivateLokaleOderLinkLocalAdressen(string $url): void
    {
        $client = $this->client(self::html('<p>intern</p>'));

        $this->fehlschlag($client, $url, 'Diese Adresse ruft der Jobfinder nicht ab');
        self::assertSame(0, $this->anfragen, 'keine Anfrage ins interne Netz');
    }

    public function testLoestDenNamenSelbstMitZeitlimitAufUndVerbindetSichMitGenauDieserAdresse(): void
    {
        $antwort = self::html('<p>Stelle</p>');

        $this->abruf($this->client($antwort))->abrufen('https://www.firma.example:8443/jobs/4711');

        self::assertCount(1, $this->namen->aufrufe);
        self::assertSame('www.firma.example', $this->namen->aufrufe[0]['host']);
        self::assertGreaterThan(9.0, $this->namen->aufrufe[0]['sekunden']);
        self::assertLessThanOrEqual(10.0, $this->namen->aufrufe[0]['sekunden']);
        self::assertSame(['www.firma.example' => '93.184.215.14'], $antwort->getRequestOptions()['resolve']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function schreibweisen(): iterable
    {
        yield 'Großbuchstaben' => ['https://WWW.Firma.Example/jobs', 'www.firma.example', '93.184.215.14'];
        yield 'Umlaut-Domain' => ['https://www.müller.example/jobs', 'www.xn--mller-kva.example', '93.184.215.16'];
        yield 'nur IPv6' => ['https://v6.firma.example/jobs', 'v6.firma.example', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'];
    }

    #[DataProvider('schreibweisen')]
    public function testLoestDenNamenSoAufWieDerClientIhnSchreibt(string $url, string $host, string $ip): void
    {
        $antwort = self::html('<p>Stelle</p>');

        self::assertSame('Stelle', $this->abruf($this->client($antwort))->abrufen($url)->text());

        self::assertSame($host, $this->namen->aufrufe[0]['host']);
        self::assertSame([$host => $ip], $antwort->getRequestOptions()['resolve']);
    }

    public function testIpAdressenBrauchenKeineNamensaufloesung(): void
    {
        $client = $this->client([self::html('<p>eins</p>'), self::html('<p>zwei</p>')]);

        self::assertSame('eins', $this->abruf($client)->abrufen('http://93.184.215.14/jobs')->text());
        self::assertSame('zwei', $this->abruf($client)->abrufen('http://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]/jobs')->text());
        self::assertSame([], $this->namen->aufrufe);
    }

    public function testDieNamensaufloesungZaehltZuDenZehnSekunden(): void
    {
        $this->namen = new NamensaufloesungAttrappe(self::DNS, dauer: 0.4);
        $ziel = self::html('<h1>Stelle</h1>');
        $client = $this->client([self::weiterleitung('https://jobs.firma.example/stelle/4711'), $ziel]);

        $this->abruf($client)->abrufen(self::URL);

        self::assertCount(2, $this->namen->aufrufe, 'auch der Name der Weiterleitung wird mit Zeitlimit aufgelöst');
        self::assertSame('jobs.firma.example', $this->namen->aufrufe[1]['host']);
        self::assertLessThanOrEqual(9.6, $this->namen->aufrufe[1]['sekunden'], 'für die zweite Auflösung bleibt nur der Rest');
        self::assertLessThanOrEqual(9.2, $ziel->getRequestOptions()['timeout'], 'beide Auflösungen gehen von der Zeit der Anfrage ab');
        self::assertLessThanOrEqual(9.2, $ziel->getRequestOptions()['max_duration']);
    }

    public function testDauertDieNamensaufloesungZuLangeWirdNichtsAbgerufen(): void
    {
        $this->namen = new NamensaufloesungAttrappe(self::DNS, zuLangsam: ['www.firma.example']);
        $client = $this->client(self::html('<p>nie abgerufen</p>'));

        $this->fehlschlag($client, self::URL, 'Die Seite hat nicht innerhalb von 10 Sekunden geantwortet.');
        self::assertSame(0, $this->anfragen);
    }

    public function testDauertDieNamensaufloesungDerWeiterleitungZuLangeBrichtDerAbrufAb(): void
    {
        $this->namen = new NamensaufloesungAttrappe(self::DNS, zuLangsam: ['jobs.firma.example']);
        $client = $this->client([self::weiterleitung('https://jobs.firma.example/stelle/4711'), self::html('<p>nie abgerufen</p>')]);

        $this->fehlschlag($client, self::URL, 'Die Seite hat nicht innerhalb von 10 Sekunden geantwortet.');
        self::assertSame(1, $this->anfragen);
    }

    public function testVerbindetSichDerClientDochMitEinerPrivatenAdresseBrichtDerAbrufAb(): void
    {
        // Etwa wenn sich die DNS-Antwort zwischen Prüfung und Verbindung ändert
        $client = $this->client(new MockResponse('<p>intern</p>', ['primary_ip' => '10.0.0.7', 'response_headers' => ['Content-Type: text/html']]));

        $this->fehlschlag($client, self::URL, 'Diese Adresse ruft der Jobfinder nicht ab');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function interneWeiterleitungen(): iterable
    {
        yield 'IP im internen Netz' => ['http://192.168.0.10/'];
        yield 'Cloud-Metadaten' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'Name, der ins interne Netz zeigt' => ['https://intern.firma.example/stelle'];
        yield 'localhost' => ['http://localhost/'];
        yield 'anderes Schema' => ['file:///etc/passwd'];
    }

    #[DataProvider('interneWeiterleitungen')]
    public function testAuchNichtNachWeiterleitung(string $ziel): void
    {
        $client = $this->client([
            self::weiterleitung($ziel),
            self::html('<p>intern</p>'),
        ]);

        $this->fehlschlag($client, self::URL, 'Diese Adresse ruft der Jobfinder nicht ab');
        self::assertSame(1, $this->anfragen, 'die Weiterleitung wird nicht abgerufen');
    }

    public function testFolgtWeiterleitungenAufOeffentlicheAdressenMitDerRestzeit(): void
    {
        $ziel = self::html('<h1>Stelle</h1>');
        $client = $this->client([
            self::weiterleitung('https://jobs.firma.example/stelle/4711', 301),
            $ziel,
        ]);

        $seite = $this->abruf($client)->abrufen('http://www.firma.example/s/4711');

        self::assertSame('# Stelle', $seite->text());
        self::assertSame(2, $this->anfragen);
        self::assertSame('https://jobs.firma.example/stelle/4711', $ziel->getRequestUrl());
        self::assertLessThanOrEqual(10.0, $ziel->getRequestOptions()['max_duration']);
        self::assertLessThan(10.0, $ziel->getRequestOptions()['timeout'], 'die Zeit gilt für alle Weiterleitungen zusammen');
    }

    public function testPrueftJedesZielVorDerAnfrage(): void
    {
        // Für den Abruf der Originalanzeige (#300): gesperrte Hosts und robots.txt gelten auch nach Weiterleitungen.
        $client = $this->client([
            self::weiterleitung('https://jobs.firma.example/stelle/4711', 301),
            self::html('<h1>Stelle</h1>'),
        ]);
        $geprueft = [];

        $this->abruf($client)->abrufen('http://www.firma.example/s/4711', static function (string $url) use (&$geprueft): bool {
            $geprueft[] = $url;

            return true;
        });

        self::assertSame(['http://www.firma.example/s/4711', 'https://jobs.firma.example/stelle/4711'], $geprueft);
    }

    public function testDiePruefungDesZielsZaehltNichtZuDenZehnSekunden(): void
    {
        // Beim Abruf der Originalanzeige (#300) wartet die Prüfung auf die Drossel, auch vor dem Ziel einer Weiterleitung.
        $ziel = self::html('<h1>Stelle</h1>');
        $client = $this->client([self::weiterleitung('https://jobs.firma.example/stelle/4711'), $ziel]);

        $this->abruf($client)->abrufen(self::URL, static function (string $url): bool {
            if ('https://jobs.firma.example/stelle/4711' === $url) {
                usleep(500_000);
            }

            return true;
        });

        self::assertGreaterThan(9.5, $ziel->getRequestOptions()['timeout']);
        self::assertGreaterThan(9.5, $ziel->getRequestOptions()['max_duration']);
    }

    public function testEinAbgelehntesZielWirdNichtAngefragt(): void
    {
        $client = $this->client([self::weiterleitung('https://jobs.firma.example/stelle/4711', 301), self::html('<h1>Stelle</h1>')]);

        try {
            $this->abruf($client)->abrufen(self::URL, static fn (string $url): bool => self::URL === $url);
            self::fail('Der Abruf hätte scheitern müssen.');
        } catch (SeitenabrufFehlgeschlagen $e) {
            self::assertSame(SeitenabrufFehlgeschlagen::zielAbgelehnt()->getMessage(), $e->getMessage());
        }
        self::assertSame(1, $this->anfragen);

        $client = $this->client(self::html('<h1>Stelle</h1>'));
        try {
            $this->abruf($client)->abrufen(self::URL, static fn (): bool => false);
            self::fail('Der Abruf hätte scheitern müssen.');
        } catch (SeitenabrufFehlgeschlagen) {
        }
        self::assertSame(0, $this->anfragen);
    }

    public function testHoechstensFuenfWeiterleitungen(): void
    {
        $client = $this->client(array_map(static fn (): MockResponse => self::weiterleitung('https://jobs.firma.example/weiter'), range(1, 6)));

        $this->fehlschlag($client, self::URL, 'Die Seite leitet zu oft weiter.');
        self::assertSame(6, $this->anfragen);
    }

    public function testZeitueberschreitung(): void
    {
        // Ein leerer Teil simuliert im MockHttpClient eine Zeitüberschreitung
        $client = $this->client(new MockResponse((static function (): \Generator {
            yield '<p>Anfang';
            yield '';
        })(), ['response_headers' => ['Content-Type: text/html']]));

        $this->fehlschlag($client, self::URL, 'Die Seite hat nicht innerhalb von 10 Sekunden geantwortet.');
    }

    public function testHoechstensZweiMegabyteLautHeader(): void
    {
        $groesse = 2 * 1024 * 1024 + 1;
        $client = $this->client(new MockResponse(str_repeat('x', $groesse), ['response_headers' => ['Content-Type: text/html', 'Content-Length: '.$groesse]]));

        $this->fehlschlag($client, self::URL, 'Die Seite ist größer als 2 MB.');
    }

    public function testHoechstensZweiMegabyteBeimLesen(): void
    {
        $teil = str_repeat('<p>Stelle</p>', 1024);
        $teile = (static function () use ($teil): \Generator {
            for ($i = 0; $i < 200; ++$i) {
                yield $teil;
            }
        })();
        $client = $this->client(new MockResponse($teile, ['response_headers' => ['Content-Type: text/html']]));

        $this->fehlschlag($client, self::URL, 'Die Seite ist größer als 2 MB.');
    }

    public function testGenauZweiMegabyteSindErlaubt(): void
    {
        $html = '<p>Stelle</p>'.str_repeat(' ', 2 * 1024 * 1024 - 13);
        self::assertSame(2 * 1024 * 1024, \strlen($html));

        self::assertSame('Stelle', $this->abruf($this->client(self::html($html)))->abrufen(self::URL)->text());
    }

    public function testHttpFehler(): void
    {
        $client = $this->client([
            new MockResponse('<h1>Nicht gefunden</h1>', ['http_code' => 404]),
            new MockResponse('', ['http_code' => 503]),
        ]);

        $this->fehlschlag($client, self::URL, 'Die Seite antwortet mit HTTP 404.');
        $this->fehlschlag($client, self::URL, 'Die Seite antwortet mit HTTP 503.');
    }

    public function testHttpFehlerNenntDenStatus(): void
    {
        // Die robots.txt (#300) unterscheidet 4xx (alles erlaubt) von 5xx (nichts erlaubt).
        try {
            $this->abruf($this->client(new MockResponse('', ['http_code' => 404])))->abrufen(self::URL);
            self::fail('Der Abruf hätte scheitern müssen.');
        } catch (SeitenabrufFehlgeschlagen $e) {
            self::assertSame(404, $e->status);
        }
        self::assertNull(SeitenabrufFehlgeschlagen::nichtErreichbar()->status);
    }

    public function testKeineWebseite(): void
    {
        $client = $this->client(new MockResponse('%PDF-1.7', ['response_headers' => ['Content-Type: application/pdf']]));

        $this->fehlschlag($client, self::URL, 'Unter dem Link liegt keine Webseite, sondern eine Datei vom Typ „application/pdf“.');
    }

    public function testVerbindungsfehler(): void
    {
        $client = $this->client(new MockResponse('', ['error' => 'Could not resolve host: www.firma.example']));

        $this->fehlschlag($client, self::URL, 'Die Seite ließ sich nicht abrufen.');
    }

    /**
     * Im Pfad und im Query-String eines Links können personenbezogene Angaben oder Tokens stehen (Tracking-Tokens, die
     * Mailadresse aus einem Job-Alert): Ins Log kommt nur der Host, und als Fehler die Meldung für den Jobsuchenden,
     * nicht die des Clients (die nennt die ganze URL).
     */
    public function testImLogStehtVomLinkNurDerHost(): void
    {
        $url = 'https://erika:passwort@www.firma.example:8443/bewerber/erika-mustermann/t0k3n?token=geheim123&mail=erika%40firma.example#bewerben';
        $client = $this->client([
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('', ['error' => 'Could not resolve host for "'.$url.'"']),
        ]);

        $this->fehlschlag($client, $url, 'Die Seite antwortet mit HTTP 404.');
        $this->fehlschlag($client, $url, 'Die Seite ließ sich nicht abrufen.');

        $log = $this->log->getArrayCopy();
        self::assertCount(2, $log);
        foreach ($log as $eintrag) {
            self::assertSame(['host', 'fehler'], array_keys($eintrag['kontext']));
            self::assertSame('www.firma.example', $eintrag['kontext']['host']);
        }
        self::assertSame('Die Seite antwortet mit HTTP 404.', $log[0]['kontext']['fehler']);
        self::assertSame('Die Seite ließ sich nicht abrufen. Ist der Link richtig?', $log[1]['kontext']['fehler']);
        $alles = json_encode($log, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        foreach (['bewerber', 'mustermann', 't0k3n', 'geheim123', 'erika', 'passwort', 'bewerben', '8443', 'https'] as $teil) {
            self::assertStringNotContainsString($teil, $alles);
        }
    }

    /**
     * Der User-Agent geht an beliebige fremde Server: Er nennt nur den Namen der Anwendung, kein Konto, kein Repo und
     * keine Kontaktadresse des Betreibers.
     */
    public function testDerUserAgentNenntWederKontoNochRepo(): void
    {
        $antwort = self::html('<h1>Stelle</h1>');

        $this->abruf($this->client($antwort))->abrufen(self::URL);

        $header = $antwort->getRequestOptions()['headers'];
        self::assertIsArray($header);
        self::assertContains('User-Agent: Mozilla/5.0 (compatible; Jobfinder/0.1)', $header);
    }

    public function testEinGelungenerAbrufSchreibtNichtsInsLog(): void
    {
        $this->abruf($this->client(self::html('<h1>Stelle</h1>')))->abrufen(self::URL.'?token=geheim123');

        self::assertSame([], $this->log->getArrayCopy());
    }

    /**
     * Der Abruf über den echten Schutz von Symfony. Die Anfragen zählt der Test selbst, weil withOptions() den
     * MockHttpClient klont und dessen Zähler dann nicht mehr steigt.
     */
    private function abruf(MockHttpClient $client): HttpSeitenabruf
    {
        return new HttpSeitenabruf(new NoPrivateNetworkHttpClient($client), $this->namen, $this->logger);
    }

    /**
     * @param list<MockResponse>|MockResponse $antworten
     */
    private function client(array|MockResponse $antworten): MockHttpClient
    {
        $antworten = \is_array($antworten) ? $antworten : [$antworten];
        $this->anfragen = 0;

        return new MockHttpClient(function () use (&$antworten): MockResponse {
            ++$this->anfragen;
            $antwort = array_shift($antworten);
            self::assertNotNull($antwort, 'mehr Anfragen als Antworten');

            return $antwort;
        });
    }

    /**
     * @param non-empty-string $meldung
     */
    private function fehlschlag(MockHttpClient $client, string $url, string $meldung): void
    {
        try {
            $this->abruf($client)->abrufen($url);
            self::fail('Der Abruf hätte scheitern müssen.');
        } catch (SeitenabrufFehlgeschlagen $e) {
            self::assertStringStartsWith($meldung, $e->getMessage());
        }
    }

    private static function html(string $inhalt, string $typ = 'text/html; charset=utf-8'): MockResponse
    {
        return new MockResponse($inhalt, ['response_headers' => ['Content-Type: '.$typ]]);
    }

    private static function weiterleitung(string $ziel, int $status = 302): MockResponse
    {
        return new MockResponse('', ['http_code' => $status, 'redirect_url' => $ziel, 'response_headers' => ['Location: '.$ziel]]);
    }
}

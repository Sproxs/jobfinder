<?php

declare(strict_types=1);

namespace App\Tests\Service\Postfach;

use App\Service\Postfach\BewerbungsadresseAbgelehnt;
use App\Service\Postfach\BewerbungsmailGescheitert;
use App\Service\Postfach\PostfachAngaben;
use App\Service\Postfach\PostfachFehlergrund;
use App\Service\Postfach\PostfachPruefungGescheitert;
use App\Service\Postfach\SmtpBewerbungsmailversand;
use App\Service\Postfach\SmtpPostfachpruefung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\Process;

/**
 * Gespeichert wird erst nach erfolgreicher Anmeldung (#301): gegen einen Mailserver-Ersatz mit echtem TLS (Zertifikat
 * für smtp.example.org, eigens erzeugt und nur in diesem Test vertraut). Bietet der Server nach TLS kein AUTH an,
 * scheitert die Prüfung, auch wenn er die Mail ohne Anmeldung annehmen würde. Ebenso der Versand einer Bewerbung (#303)
 * über dieselbe abgesicherte Verbindung.
 */
final class SmtpPostfachpruefungMitTlsTest extends TestCase
{
    private const string PASSWORT = 'geheimes-app-passwort';

    private ?Process $server = null;
    private string $verzeichnis;

    protected function setUp(): void
    {
        $verzeichnis = sys_get_temp_dir().'/smtp-tls-attrappe-'.bin2hex(random_bytes(6));
        mkdir($verzeichnis);
        $this->verzeichnis = $verzeichnis;
        touch($verzeichnis.'/protokoll');
        self::zertifikatErzeugen($verzeichnis);
    }

    protected function tearDown(): void
    {
        $this->server?->stop(0);
        foreach (glob($this->verzeichnis.'/*') ?: [] as $datei) {
            unlink($datei);
        }
        rmdir($this->verzeichnis);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ports(): iterable
    {
        yield 'TLS von Anfang an (465)' => ['465'];
        yield 'STARTTLS (587)' => ['587'];
    }

    #[DataProvider('ports')]
    public function testOhneAuthNachTlsScheitertDiePruefungUndKeineMailGehtRaus(string $port): void
    {
        $this->serverStarten($port, 'ohne-auth');

        try {
            $this->pruefen($port);
            self::fail('Ohne Anmeldung darf die Testmail nicht als verschickt gelten.');
        } catch (PostfachPruefungGescheitert $e) {
            self::assertSame(PostfachFehlergrund::AnmeldungAbgelehnt, $e->grund);
            self::assertStringNotContainsString(self::PASSWORT, $e->getMessage());
        }
        $protokoll = $this->protokoll();
        self::assertStringContainsString('EHLO', $protokoll, 'der Ersatz wurde wirklich über TLS angesprochen');
        self::assertStringNotContainsString('MAIL FROM', $protokoll);
        self::assertStringNotContainsString('RCPT TO', $protokoll);
    }

    #[DataProvider('ports')]
    public function testMitAuthMeldetSieSichAnUndSchicktDieTestmail(string $port): void
    {
        $this->serverStarten($port, 'mit-auth');

        $this->pruefen($port);

        $protokoll = $this->protokoll();
        self::assertStringContainsString('AUTH PLAIN '.base64_encode("anna@example.org\0anna@example.org\0".self::PASSWORT), $protokoll);
        self::assertStringContainsString('MAIL FROM:<anna@example.org>', $protokoll);
        self::assertLessThan(strpos($protokoll, 'MAIL FROM'), strpos($protokoll, 'AUTH PLAIN'), 'erst anmelden, dann die Mail');
    }

    public function testEinFremdesZertifikatBrichtAbAuchMitAuth(): void
    {
        $this->serverStarten('465', 'mit-auth');

        try {
            (new SmtpPostfachpruefung())->testmailUeber(PostfachAngaben::aus('anna@example.org', 'smtp.example.org', '465'), self::PASSWORT, '127.0.0.1', $this->port());
            self::fail('Einem nicht vertrauten Zertifikat darf die Prüfung nicht folgen.');
        } catch (PostfachPruefungGescheitert $e) {
            self::assertSame(PostfachFehlergrund::NichtVerschluesselt, $e->grund);
        }
        self::assertStringNotContainsString('AUTH', $this->protokoll());
    }

    #[DataProvider('ports')]
    public function testBewerbungGehtNachAnmeldungVerschluesseltAnDenEmpfaengerMitAnhang(string $port): void
    {
        $this->serverStarten($port, 'mit-auth');

        (new SmtpBewerbungsmailversand($this->verzeichnis.'/server.pem'))->verschickenUeber(
            PostfachAngaben::aus('anna@example.org', 'smtp.example.org', $port),
            self::PASSWORT,
            '127.0.0.1',
            $this->port(),
            (new Email())->from('anna@example.org')->to('jobs@firma.example')->subject('Bewerbung als PHP-Entwicklerin')->text('Sehr geehrte Damen und Herren')->attach('%PDF-1.4 Lebenslauf', 'Lebenslauf.pdf', 'application/pdf'),
        );

        $protokoll = $this->protokoll();
        self::assertStringContainsString('AUTH PLAIN', $protokoll);
        self::assertStringContainsString('MAIL FROM:<anna@example.org>', $protokoll);
        self::assertStringContainsString('RCPT TO:<jobs@firma.example>', $protokoll);
        self::assertStringContainsString('filename=Lebenslauf.pdf', $protokoll);
        self::assertLessThan(strpos($protokoll, 'MAIL FROM'), strpos($protokoll, 'AUTH PLAIN'), 'erst anmelden, dann die Mail');
    }

    public function testBewerbungOhneAuthGehtNichtRausUndGiltAlsNichtAngekommen(): void
    {
        $this->serverStarten('465', 'ohne-auth');

        try {
            (new SmtpBewerbungsmailversand($this->verzeichnis.'/server.pem'))->verschickenUeber(
                PostfachAngaben::aus('anna@example.org', 'smtp.example.org', '465'),
                self::PASSWORT,
                '127.0.0.1',
                $this->port(),
                (new Email())->from('anna@example.org')->to('jobs@firma.example')->subject('Bewerbung')->text('Text'),
            );
            self::fail('Ohne Anmeldung darf keine Bewerbung rausgehen.');
        } catch (BewerbungsmailGescheitert $e) {
            self::assertSame(PostfachFehlergrund::AnmeldungAbgelehnt, $e->grund);
            self::assertFalse($e->vielleichtAngekommen);
        }
        self::assertStringNotContainsString('RCPT TO', $this->protokoll());
    }

    public function testUmlauteImLokalteilOhneSmtputf8GehenNichtRausUndGeltenAlsAbgelehnteAdresse(): void
    {
        $this->serverStarten('465', 'mit-auth');

        try {
            (new SmtpBewerbungsmailversand($this->verzeichnis.'/server.pem'))->verschickenUeber(
                PostfachAngaben::aus('anna@example.org', 'smtp.example.org', '465'),
                self::PASSWORT,
                '127.0.0.1',
                $this->port(),
                (new Email())->from('anna@example.org')->to('jürgen@firma.example')->subject('Bewerbung')->text('Text'),
            );
            self::fail('Der Mailserver kennt kein SMTPUTF8, die Adresse lässt sich nicht übergeben.');
        } catch (BewerbungsadresseAbgelehnt) {
            // erwartet: sicher nichts raus, die Bewerbung wartet statt als unklar zu gelten
        }
        self::assertStringNotContainsString('MAIL FROM', $this->protokoll());
    }

    private function pruefen(string $port): void
    {
        (new SmtpPostfachpruefung($this->verzeichnis.'/server.pem'))
            ->testmailUeber(PostfachAngaben::aus('anna@example.org', 'smtp.example.org', $port), self::PASSWORT, '127.0.0.1', $this->port());
    }

    private function serverStarten(string $port, string $auth): void
    {
        $this->server = new Process([\PHP_BINARY, __DIR__.'/smtp-mit-tls.php', $this->verzeichnis.'/port', $this->verzeichnis.'/protokoll', $this->verzeichnis.'/server.pem', $port, $auth]);
        $this->server->start();
    }

    /**
     * Selbst signiertes Zertifikat für smtp.example.org; Schlüssel und Zertifikat in einer PEM-Datei. Der Client vertraut
     * genau diesem Zertifikat (als Zertifizierungsstelle), der Server nutzt es als eigenes.
     */
    private static function zertifikatErzeugen(string $verzeichnis): void
    {
        $konfiguration = $verzeichnis.'/openssl.cnf';
        file_put_contents($konfiguration, "[req]\ndistinguished_name = dn\n[dn]\n[erweiterungen]\nsubjectAltName = DNS:smtp.example.org\nbasicConstraints = critical,CA:TRUE\nkeyUsage = digitalSignature,keyCertSign\nextendedKeyUsage = serverAuth\n");
        $optionen = ['config' => $konfiguration, 'digest_alg' => 'sha256', 'x509_extensions' => 'erweiterungen'];
        $schluessel = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($schluessel);
        $fuerAnfrage = $schluessel;
        $anfrage = openssl_csr_new(['commonName' => 'smtp.example.org'], $fuerAnfrage, $optionen);
        self::assertNotFalse($anfrage);
        self::assertNotTrue($anfrage);
        $zertifikat = openssl_csr_sign($anfrage, null, $schluessel, 1, $optionen);
        self::assertNotFalse($zertifikat);
        self::assertTrue(openssl_x509_export($zertifikat, $zertifikatPem));
        self::assertTrue(openssl_pkey_export($schluessel, $schluesselPem, null, $optionen));
        self::assertIsString($zertifikatPem);
        self::assertIsString($schluesselPem);
        file_put_contents($verzeichnis.'/server.pem', $zertifikatPem.$schluesselPem);
    }

    private function port(): int
    {
        $datei = $this->verzeichnis.'/port';
        for ($versuch = 0; $versuch < 100; ++$versuch) {
            $port = is_file($datei) ? trim((string) file_get_contents($datei)) : '';
            if ('' !== $port) {
                return (int) $port;
            }
            usleep(50_000);
        }
        self::fail('Der Mailserver-Ersatz ist nicht gestartet: '.$this->server?->getErrorOutput());
    }

    private function protokoll(): string
    {
        return (string) file_get_contents($this->verzeichnis.'/protokoll');
    }
}

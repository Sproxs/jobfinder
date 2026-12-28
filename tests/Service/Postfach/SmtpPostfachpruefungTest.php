<?php

declare(strict_types=1);

namespace App\Tests\Service\Postfach;

use App\Service\Postfach\PostfachAngaben;
use App\Service\Postfach\PostfachFehlergrund;
use App\Service\Postfach\PostfachPruefungGescheitert;
use App\Service\Postfach\SmtpPostfachpruefung;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Nur verschlüsselte Verbindungen (#301): gegen einen Mailserver-Ersatz, der nur unverschlüsselt spricht und AUTH
 * anbietet. Weder auf 587 (STARTTLS Pflicht) noch auf 465 (TLS von Anfang an) geht eine Anmeldung oder Mail raus.
 */
final class SmtpPostfachpruefungTest extends TestCase
{
    private const string PASSWORT = 'geheimes-app-passwort';

    private Process $server;
    private string $verzeichnis;

    protected function setUp(): void
    {
        $verzeichnis = sys_get_temp_dir().'/smtp-attrappe-'.bin2hex(random_bytes(6));
        mkdir($verzeichnis);
        $this->verzeichnis = $verzeichnis;
        touch($verzeichnis.'/protokoll');
        $this->server = new Process([\PHP_BINARY, __DIR__.'/smtp-ohne-tls.php', $verzeichnis.'/port', $verzeichnis.'/protokoll']);
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop(0);
        foreach (glob($this->verzeichnis.'/*') ?: [] as $datei) {
            unlink($datei);
        }
        rmdir($this->verzeichnis);
    }

    public function testAuf587OhneStarttlsGehtWederAnmeldungNochMailRaus(): void
    {
        $grund = $this->scheitert(PostfachAngaben::aus('anna@example.org', 'smtp.example.org', '587'));

        self::assertSame(PostfachFehlergrund::NichtVerschluesselt, $grund);
        $protokoll = $this->protokoll();
        self::assertStringContainsString('EHLO', $protokoll, 'der Ersatz wurde wirklich angesprochen');
        self::assertStringNotContainsString('AUTH', $protokoll);
        self::assertStringNotContainsString('MAIL FROM', $protokoll);
        self::assertStringNotContainsString(base64_encode(self::PASSWORT), $protokoll);
    }

    public function testAuf465OhneTlsKommtKeineVerbindungZustande(): void
    {
        $grund = $this->scheitert(PostfachAngaben::aus('anna@example.org', 'smtp.example.org', '465'));

        self::assertSame(PostfachFehlergrund::NichtVerschluesselt, $grund);
        $protokoll = $this->protokoll();
        self::assertStringNotContainsString('EHLO', $protokoll);
        self::assertStringNotContainsString('AUTH', $protokoll);
    }

    public function testOhneServerIstDerServerNichtErreichbar(): void
    {
        $port = $this->port();
        $this->server->stop(0);

        try {
            (new SmtpPostfachpruefung())->testmailUeber(PostfachAngaben::aus('anna@example.org', 'smtp.example.org', '587'), self::PASSWORT, '127.0.0.1', $port);
            self::fail('Ohne Server darf die Testmail nicht als verschickt gelten.');
        } catch (PostfachPruefungGescheitert $e) {
            self::assertSame(PostfachFehlergrund::NichtErreichbar, $e->grund);
            self::assertStringNotContainsString(self::PASSWORT, $e->getMessage());
        }
    }

    public function testDieTestmailGehtVonDerEigenenAdresseAnDieEigeneAdresse(): void
    {
        $mail = SmtpPostfachpruefung::testmail('anna@example.org');

        self::assertSame('anna@example.org', $mail->getFrom()[0]->getAddress());
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertCount(1, $mail->getTo());
        self::assertSame('Testmail vom Jobfinder', $mail->getSubject());
    }

    private function scheitert(PostfachAngaben $angaben): PostfachFehlergrund
    {
        try {
            (new SmtpPostfachpruefung())->testmailUeber($angaben, self::PASSWORT, '127.0.0.1', $this->port());
        } catch (PostfachPruefungGescheitert $e) {
            self::assertStringNotContainsString(self::PASSWORT, $e->getMessage());

            return $e->grund;
        }
        self::fail('Ohne Verschlüsselung darf die Testmail nicht als verschickt gelten.');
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
        self::fail('Der Mailserver-Ersatz ist nicht gestartet: '.$this->server->getErrorOutput());
    }

    private function protokoll(): string
    {
        return (string) file_get_contents($this->verzeichnis.'/protokoll');
    }
}

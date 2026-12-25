<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Service\AlertMail\AlertPostfachZugang;
use App\Service\AlertMail\ImapAlertPostfach;
use App\Service\AlertMail\PostfachNichtErreichbar;
use DirectoryTree\ImapEngine\Connection\Streams\FakeStream;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;
use PHPUnit\Framework\TestCase;

/**
 * Der Adapter zum Alert-Postfach (#250) ohne Netz: Statt des TLS-Sockets bekommt er einen FakeStream der Bibliothek
 * mit vorgegebenen Antworten des IMAP-Servers. So laufen die echten Klassen von `directorytree/imapengine` (Mailbox,
 * Verbindung, Parser), nur der Socket fehlt.
 */
final class ImapAlertPostfachTest extends TestCase
{
    private const string BENUTZER = 'sammel@alert.example.org';
    private const string HOST = 'imap.example.net';

    private const string KOPF_1 = "From: Absender <absender@example.com>\r\nX-Original-To: abcdefghijkmnpqr@alert.example.org\r\nSubject: Erste\r\n\r\n";
    private const string KOPF_2 = "From: absender@example.com\r\nSubject: Zweite\r\n\r\n";

    /** @var list<FakeStream> */
    private array $stroeme = [];

    public function testEingaengeLiefernUidGroesseUndKopfOhneAlsGelesenZuMarkieren(): void
    {
        $strom = $this->strom();
        $strom->feed(['* SEARCH 7 9 12', 'TAG4 OK SEARCH completed']);
        $strom->feedRaw([
            '* 1 FETCH (UID 7 RFC822.SIZE 1234 BODY[HEADER] {'.\strlen(self::KOPF_1)."}\r\n",
            self::KOPF_1,
            ")\r\n",
            '* 2 FETCH (UID 9 RFC822.SIZE 99 BODY[HEADER] {'.\strlen(self::KOPF_2)."}\r\n",
            self::KOPF_2,
            ")\r\n",
            "TAG5 OK FETCH completed\r\n",
        ]);

        $eingaenge = $this->postfach()->eingaenge(2);

        self::assertCount(2, $eingaenge);
        self::assertSame([7, 1234], [$eingaenge[0]->uid, $eingaenge[0]->groesse]);
        self::assertSame([9, 99], [$eingaenge[1]->uid, $eingaenge[1]->groesse]);
        self::assertStringContainsString('X-Original-To: abcdefghijkmnpqr@alert.example.org', $eingaenge[0]->kopf);
        self::assertStringContainsString('Subject: Zweite', $eingaenge[1]->kopf);

        $strom->assertWritten('LOGIN "'.self::BENUTZER.'"');
        $strom->assertWritten('SELECT "INBOX"');
        // Nur die ältesten zwei, Größe und Kopfzeilen mit PEEK (setzt kein \Seen)
        $strom->assertWritten('UID FETCH 7,9 (RFC822.SIZE BODY.PEEK[HEADER])');
        $strom->assertNotWritten('BODY[');
        $strom->assertNotWritten('STORE');
    }

    public function testEingaengeBeiLeeremPostfach(): void
    {
        $strom = $this->strom();
        $strom->feed(['* SEARCH', 'TAG4 OK SEARCH completed']);

        self::assertSame([], $this->postfach()->eingaenge(100));
        $strom->assertNotWritten('FETCH');
    }

    public function testInhaltLiefertDieGanzeMailRoh(): void
    {
        $text = "Bitte bestaetigen Sie die Weiterleitung.\r\n";
        $strom = $this->strom();
        $strom->feed(['* 1 FETCH (UID 7)', 'TAG4 OK FETCH completed']);
        $strom->feedRaw([
            '* 1 FETCH (UID 7 BODY[HEADER] {'.\strlen(self::KOPF_1)."}\r\n",
            self::KOPF_1,
            ' BODY[TEXT] {'.\strlen($text)."}\r\n",
            $text,
            ")\r\n",
            "TAG5 OK FETCH completed\r\n",
        ]);

        $roh = $this->postfach()->inhalt(7);

        self::assertSame(self::KOPF_1.$text, $roh);
        $strom->assertWritten('UID FETCH 7 (BODY.PEEK[HEADER] BODY.PEEK[TEXT])');
    }

    public function testInhaltEinerMailDieEsNichtMehrGibt(): void
    {
        $this->strom()->feed(['TAG4 OK FETCH completed']);

        $this->expectException(PostfachNichtErreichbar::class);
        $this->expectExceptionMessage('Die Mail ist nicht mehr im Postfach.');

        $this->postfach()->inhalt(7);
    }

    public function testLoeschenMarkiertUndEntferntEndgueltig(): void
    {
        $strom = $this->strom();
        $strom->feed(['TAG4 OK STORE completed', '* 1 EXPUNGE', 'TAG5 OK EXPUNGE completed']);

        $this->postfach()->loeschen(7);

        $strom->assertWritten('UID STORE 7 +FLAGS.SILENT (\Deleted)');
        $strom->assertWritten('TAG5 EXPUNGE');
    }

    /**
     * Die Antwort des Servers nennt den Benutzernamen, eine Mailadresse. Sie steht nur in der vorigen Ausnahme, nicht in
     * der Meldung, die ins Log und in den QuellenLauf geht.
     */
    public function testAbgelehnteAnmeldungOhneMeldungDesServers(): void
    {
        $strom = $this->strom(anmelden: false);
        $strom->feed(['TAG1 NO [AUTHENTICATIONFAILED] Authentication failed for '.self::BENUTZER]);

        $fehler = $this->fehlerVon(fn () => $this->postfach()->eingaenge(100));

        self::assertSame('IMAP-Fehler (ImapCommandException)', $fehler->getMessage());
        self::assertStringContainsString(self::BENUTZER, (string) $fehler->getPrevious()?->getMessage());
    }

    public function testVerbindungScheitertOhneHostInDerMeldung(): void
    {
        $this->stroeme[] = new class extends FakeStream {
            /**
             * @param array<mixed> $options
             */
            public function open(?string $transport = null, ?string $host = null, ?int $port = null, ?int $timeout = null, array $options = []): bool
            {
                throw new ImapConnectionFailedException("Unable to connect to {$transport}://{$host}:{$port} (Connection refused)");
            }
        };

        $fehler = $this->fehlerVon(fn () => $this->postfach()->eingaenge(100));

        self::assertSame('IMAP-Fehler (ImapConnectionFailedException)', $fehler->getMessage());
        self::assertStringContainsString(self::HOST, (string) $fehler->getPrevious()?->getMessage());
    }

    public function testAbgebrocheneVerbindungMittenImLauf(): void
    {
        // Der Server antwortet auf SEARCH nicht mehr (Strom leer, dann Ende).
        $strom = $this->strom();
        $strom->setMeta('eof', true);

        $fehler = $this->fehlerVon(fn () => $this->postfach()->loeschen(7));

        self::assertStringStartsWith('IMAP-Fehler (', $fehler->getMessage());
        self::assertStringNotContainsString(self::BENUTZER, $fehler->getMessage());
        self::assertStringNotContainsString(self::HOST, $fehler->getMessage());
    }

    public function testAbgelehnterBefehlOhneMeldungDesServers(): void
    {
        $this->strom()->feed(['TAG4 NO [CANNOT] Mailbox of '.self::BENUTZER.' is read-only']);

        $fehler = $this->fehlerVon(fn () => $this->postfach()->loeschen(7));

        self::assertSame('IMAP-Fehler (ImapCommandException)', $fehler->getMessage());
    }

    /**
     * Nach einem Fehler ist die Verbindung verworfen; der nächste Aufruf meldet sich neu an.
     */
    public function testNachEinemFehlerNeueVerbindung(): void
    {
        $this->strom()->feed(['TAG4 NO [CANNOT] Fehler']);
        $zweiter = $this->strom();
        $zweiter->feed(['TAG4 OK STORE completed', 'TAG5 OK EXPUNGE completed']);
        $postfach = $this->postfach();

        $this->fehlerVon(fn () => $postfach->loeschen(7));
        $postfach->loeschen(7);

        $zweiter->assertWritten('LOGIN');
        $zweiter->assertWritten('UID STORE 7 +FLAGS.SILENT (\Deleted)');
        self::assertSame([], $this->stroeme);
    }

    public function testSchliessenMeldetAbUndOhneVerbindungPassiertNichts(): void
    {
        $postfach = $this->postfach();
        $postfach->schliessen();

        $strom = $this->strom();
        $strom->feed(['* SEARCH', 'TAG4 OK SEARCH completed', '* BYE', 'TAG5 OK LOGOUT completed']);
        $postfach->eingaenge(1);
        $postfach->schliessen();

        $strom->assertWritten('TAG5 LOGOUT');
        self::assertSame([], $this->stroeme);
    }

    /**
     * Ein FakeStream mit Begrüßung, angenommener Anmeldung, Posteingang und SELECT (Befehle TAG1 bis TAG3); weitere
     * Antworten gibt der Test dazu.
     */
    private function strom(bool $anmelden = true): FakeStream
    {
        $strom = new FakeStream();
        $strom->feed('* OK IMAP4rev1 ready');
        if ($anmelden) {
            $strom->feed([
                'TAG1 OK LOGIN completed',
                '* LIST (\HasNoChildren) "." INBOX',
                'TAG2 OK LIST completed',
                '* 3 EXISTS',
                'TAG3 OK [READ-WRITE] SELECT completed',
            ]);
        }
        $this->stroeme[] = $strom;

        return $strom;
    }

    private function postfach(): ImapAlertPostfach
    {
        return new ImapAlertPostfach(
            new AlertPostfachZugang(self::HOST, 993, self::BENUTZER, 'geheim', 'alert.example.org'),
            function (): FakeStream {
                $strom = array_shift($this->stroeme);
                self::assertNotNull($strom, 'Keine weitere Verbindung erwartet');

                return $strom;
            },
        );
    }

    /**
     * @param \Closure(): mixed $aufruf
     */
    private function fehlerVon(\Closure $aufruf): PostfachNichtErreichbar
    {
        try {
            $aufruf();
        } catch (PostfachNichtErreichbar $e) {
            self::assertStringNotContainsString(self::BENUTZER, $e->getMessage());
            self::assertStringNotContainsString(self::HOST, $e->getMessage());
            self::assertStringNotContainsString('geheim', $e->getMessage());

            return $e;
        }

        self::fail('PostfachNichtErreichbar erwartet');
    }
}

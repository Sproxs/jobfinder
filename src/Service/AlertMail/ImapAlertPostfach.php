<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Connection\Streams\StreamInterface;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Message;
use DirectoryTree\ImapEngine\MessageInterface;

/**
 * Liest das Alert-Postfach per IMAP über TLS (Port 993) mit `directorytree/imapengine` (Konzept § 4.3, Entscheidung
 * des PO vom 22.12.2026). Gelesen wird nur der Posteingang; Kopfzeilen und Inhalt werden mit PEEK geholt, also nicht
 * als gelesen markiert.
 *
 * Fehler der Bibliothek kommen als PostfachNichtErreichbar mit nur dem Namen der Ausnahme heraus: Ihre Meldungen
 * können Antworten des Servers mit dem Benutzernamen (einer Mailadresse) enthalten.
 *
 * Die Verbindung läuft über einen Datenstrom der Bibliothek (StreamInterface). Im Betrieb ist das ein TLS-Socket
 * (ImapStream); Tests geben einen FakeStream mit vorgegebenen Antworten des Servers hinein und kommen so ohne Netz aus.
 */
final class ImapAlertPostfach implements AlertPostfach
{
    /** Zeitlimit für Verbindung und jede Antwort in Sekunden */
    private const int ZEITLIMIT = 30;

    private ?Mailbox $mailbox = null;

    /**
     * @param (\Closure(): StreamInterface)|null $neuerStrom liefert den Datenstrom für jede neue Verbindung; ohne ihn
     *                                                       ein TLS-Socket (nur für Tests anders)
     */
    public function __construct(
        private readonly AlertPostfachZugang $zugang,
        private readonly ?\Closure $neuerStrom = null,
    ) {
    }

    public function eingaenge(int $hoechstens): array
    {
        return $this->versuchen(function () use ($hoechstens): array {
            $eingaenge = [];
            foreach ($this->posteingang()->messages()->withHeaders()->withSize()->oldest()->limit($hoechstens)->get() as $mail) {
                if (!$mail instanceof Message) {
                    continue;
                }
                $eingaenge[] = new PostfachEingang($mail->uid(), $mail->size() ?? 0, $mail->head());
            }

            return $eingaenge;
        });
    }

    public function inhalt(int $uid): string
    {
        return $this->versuchen(function () use ($uid): string {
            $mail = $this->posteingang()->messages()->withHeaders()->withBody()->find($uid);
            if (!$mail instanceof MessageInterface) {
                throw new PostfachNichtErreichbar('Die Mail ist nicht mehr im Postfach.');
            }

            return (string) $mail;
        });
    }

    public function loeschen(int $uid): void
    {
        $this->versuchen(function () use ($uid): bool {
            $this->posteingang()->messages()->destroy([$uid], expunge: true);

            return true;
        });
    }

    public function schliessen(): void
    {
        try {
            $this->mailbox?->disconnect();
        } catch (\Throwable) {
            // Beim Abmelden gibt es nichts mehr zu retten.
        }
        $this->mailbox = null;
    }

    private function posteingang(): FolderInterface
    {
        $this->mailbox ??= $this->verbinden();

        return $this->mailbox->inbox();
    }

    private function verbinden(): Mailbox
    {
        $mailbox = new Mailbox([
            'host' => $this->zugang->host,
            'port' => $this->zugang->port,
            'username' => $this->zugang->benutzer,
            'password' => $this->zugang->passwort,
            'encryption' => 'ssl',
            'validate_cert' => true,
            'timeout' => self::ZEITLIMIT,
        ]);
        $strom = null === $this->neuerStrom ? new ImapStream() : ($this->neuerStrom)();
        $mailbox->connect(new ImapConnection($strom));

        return $mailbox;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $aktion
     *
     * @return T
     */
    private function versuchen(\Closure $aktion): mixed
    {
        try {
            return $aktion();
        } catch (PostfachNichtErreichbar $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->schliessen();

            throw new PostfachNichtErreichbar(\sprintf('IMAP-Fehler (%s)', (new \ReflectionClass($e))->getShortName()), 0, $e);
        }
    }
}

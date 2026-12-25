<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\PostfachEingang;
use App\Service\AlertMail\PostfachNichtErreichbar;

/**
 * Alert-Postfach ohne Netz: hält rohe Mails nach UID. Größe und Kopfzeilen ergeben sich aus der Mail, außer eine
 * Größe ist ausdrücklich vorgegeben. Einzelne Aktionen lassen sich scheitern lassen.
 */
final class AlertPostfachAttrappe implements AlertPostfach
{
    /** @var array<int, string> */
    public array $mails = [];

    /** @var array<int, int> vorgegebene Größen je UID */
    public array $groessen = [];

    /** @var list<int> UIDs, deren Inhalt nicht geholt werden kann */
    public array $inhaltScheitert = [];

    public bool $nichtErreichbar = false;

    /** @var list<int> */
    public array $geloescht = [];

    /** @var list<int> */
    public array $inhaltGeholt = [];

    public int $geschlossen = 0;

    private int $naechsteUid = 1;

    public function einliefern(string $roh, ?int $groesse = null): int
    {
        $uid = $this->naechsteUid++;
        $this->mails[$uid] = $roh;
        if (null !== $groesse) {
            $this->groessen[$uid] = $groesse;
        }

        return $uid;
    }

    public function eingaenge(int $hoechstens): array
    {
        if ($this->nichtErreichbar) {
            throw new PostfachNichtErreichbar('IMAP-Fehler (ImapConnectionFailedException)');
        }
        $eingaenge = [];
        foreach (\array_slice($this->mails, 0, $hoechstens, true) as $uid => $roh) {
            $trenner = strpos($roh, "\r\n\r\n");
            $kopf = false === $trenner ? $roh : substr($roh, 0, $trenner);
            $eingaenge[] = new PostfachEingang($uid, $this->groessen[$uid] ?? \strlen($roh), $kopf);
        }

        return $eingaenge;
    }

    public function inhalt(int $uid): string
    {
        $this->inhaltGeholt[] = $uid;
        if (\in_array($uid, $this->inhaltScheitert, true) || !isset($this->mails[$uid])) {
            throw new PostfachNichtErreichbar('IMAP-Fehler (ImapCommandException)');
        }

        return $this->mails[$uid];
    }

    public function loeschen(int $uid): void
    {
        unset($this->mails[$uid]);
        $this->geloescht[] = $uid;
    }

    public function schliessen(): void
    {
        ++$this->geschlossen;
    }
}

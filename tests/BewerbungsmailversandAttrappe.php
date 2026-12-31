<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Postfach\BewerbungsadresseAbgelehnt;
use App\Service\Postfach\BewerbungsmailGescheitert;
use App\Service\Postfach\Bewerbungsmailversand;
use App\Service\Postfach\PostfachAngaben;
use Symfony\Component\Mime\Email;

/**
 * Mailserver des Jobsuchenden ohne Netz (#303): merkt sich jede Bewerbung und scheitert auf Wunsch, entweder mit einem
 * Grund (BewerbungsmailGescheitert) oder mit einem beliebigen Fehler, nachdem die Mail schon „raus“ ist (Abbruch
 * zwischen Versand und Vermerk).
 */
final class BewerbungsmailversandAttrappe implements Bewerbungsmailversand
{
    /** @var list<array{absender: string, server: string, port: int, passwort: string, ip: string, mail: Email}> */
    public array $mails = [];

    public ?BewerbungsmailGescheitert $scheitertMit = null;

    /** Wie oft `scheitertMit` greift; null = jedes Mal. Danach nimmt der Mailserver die Mail an */
    public ?int $scheitertNurSoOft = null;

    /** Scheitert ab dem zweiten Versuch so, statt mit `scheitertMit` (etwa: die Wiederholung kommt nicht mehr durch) */
    public ?BewerbungsmailGescheitert $danachScheitertMit = null;

    /** Wie oft verschicken() aufgerufen wurde, auch gescheiterte Versuche */
    public int $versuche = 0;

    /** Der Mailserver lehnt die Empfängeradresse ab, bevor etwas rausgeht (etwa Umlaute im Lokalteil ohne SMTPUTF8) */
    public bool $adresseAbgelehnt = false;

    /** Nach dem Versand ein unerwarteter Fehler, als bräche der Lauf zwischen Versand und Abschluss ab */
    public ?\Throwable $danachAbbruch = null;

    /**
     * Läuft nach jeder angenommenen Mail, bevor der Versand weitergeht: ändert etwa die Datenbank an den Objekten im
     * Speicher vorbei, als schalte der Jobsuchende während eines Laufs um oder verwerfe einen Treffer.
     *
     * @var (\Closure(Email): void)|null
     */
    public ?\Closure $nachJederMail = null;

    /**
     * Läuft zu Beginn jedes Versuchs, vor einem Scheitern: ändert etwa die Datenbank, als verschicke ein gleichzeitiger
     * Lauf gerade eine andere Mail.
     *
     * @var (\Closure(): void)|null
     */
    public ?\Closure $vorJedemVersuch = null;

    public function verschicken(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip, Email $mail): void
    {
        ++$this->versuche;
        if (null !== $this->vorJedemVersuch) {
            ($this->vorJedemVersuch)();
        }
        if ($this->versuche > 1 && null !== $this->danachScheitertMit) {
            throw $this->danachScheitertMit;
        }
        if (null !== $this->scheitertMit && (null === $this->scheitertNurSoOft || $this->versuche <= $this->scheitertNurSoOft)) {
            throw $this->scheitertMit;
        }
        if ($this->adresseAbgelehnt) {
            throw new BewerbungsadresseAbgelehnt();
        }
        $this->mails[] = ['absender' => $angaben->adresse, 'server' => $angaben->server, 'port' => $angaben->port, 'passwort' => $passwort, 'ip' => $ip, 'mail' => $mail];
        if (null !== $this->nachJederMail) {
            ($this->nachJederMail)($mail);
        }
        if (null !== $this->danachAbbruch) {
            throw $this->danachAbbruch;
        }
    }
}

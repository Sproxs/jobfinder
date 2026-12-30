<?php

declare(strict_types=1);

namespace App\Service\Postfach;

use Symfony\Component\Mime\Email;

/**
 * Verschickt eine Bewerbung über das eigene Postfach des Jobsuchenden (Konzept § 4.12, #303). In Tests ersetzt eine
 * Attrappe den Mailserver.
 */
interface Bewerbungsmailversand
{
    /**
     * @param string $ip die geprüfte öffentliche Adresse des Servers; verbunden wird genau mit ihr, das Zertifikat
     *                   wird gegen den Namen aus den Angaben geprüft
     *
     * @throws BewerbungsmailGescheitert  die Mail ging nicht oder nicht sicher raus
     * @throws BewerbungsadresseAbgelehnt die Empfängeradresse lässt sich nicht übergeben, sicher ging nichts raus
     */
    public function verschicken(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip, Email $mail): void;
}

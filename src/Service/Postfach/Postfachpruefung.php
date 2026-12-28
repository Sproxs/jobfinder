<?php

declare(strict_types=1);

namespace App\Service\Postfach;

/**
 * Meldet sich mit den Zugangsdaten am Mailserver des Jobsuchenden an und schickt eine Testmail an die eigene Adresse
 * (#301). In Tests ersetzt eine Attrappe den Mailserver.
 */
interface Postfachpruefung
{
    /**
     * @param string $ip die geprüfte öffentliche Adresse des Servers; verbunden wird genau mit ihr, das Zertifikat
     *                   wird gegen den Namen aus den Angaben geprüft
     *
     * @throws PostfachPruefungGescheitert
     */
    public function testmailSchicken(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip): void;
}

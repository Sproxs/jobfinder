<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Postfach\PostfachAngaben;
use App\Service\Postfach\PostfachFehlergrund;
use App\Service\Postfach\Postfachpruefung;
use App\Service\Postfach\PostfachPruefungGescheitert;

/**
 * Mailserver des Jobsuchenden ohne Netz (#301): merkt sich jede Testmail und scheitert auf Wunsch mit einem Grund.
 */
final class PostfachpruefungAttrappe implements Postfachpruefung
{
    /** @var list<array{adresse: string, server: string, port: int, passwort: string, ip: string}> */
    public array $testmails = [];

    public function __construct(public ?PostfachFehlergrund $scheitertMit = null)
    {
    }

    public function testmailSchicken(PostfachAngaben $angaben, #[\SensitiveParameter] string $passwort, string $ip): void
    {
        $this->testmails[] = ['adresse' => $angaben->adresse, 'server' => $angaben->server, 'port' => $angaben->port, 'passwort' => $passwort, 'ip' => $ip];
        if (null !== $this->scheitertMit) {
            throw new PostfachPruefungGescheitert($this->scheitertMit);
        }
    }
}

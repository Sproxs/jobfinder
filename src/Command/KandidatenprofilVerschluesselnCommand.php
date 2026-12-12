<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Kandidatenprofil\KandidatenprofilAltbestand;
use App\Service\Kandidatenprofil\KandidatenprofilVerschluesselung;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Verschlüsselt Lebensläufe und Prioritäten, die noch im Klartext in der Datenbank stehen (#152). Den Bestand
 * verschlüsselt schon die Migration (ohne LLM_KEY_SCHLUESSEL bricht sie ab); der Befehl ist der Weg von Hand für
 * Altbestand, der anders in die Datenbank gekommen ist. Mehrfaches Ausführen schadet nicht.
 */
#[AsCommand(
    name: 'app:kandidatenprofil:verschluesseln',
    description: 'Verschlüsselt Lebensläufe und Prioritäten, die noch im Klartext in der Datenbank stehen',
)]
final readonly class KandidatenprofilVerschluesselnCommand
{
    public function __construct(
        private KandidatenprofilAltbestand $altbestand,
        private KandidatenprofilVerschluesselung $verschluesselung,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $offen = $this->altbestand->anzahl();
        if (0 === $offen) {
            $io->success('Kein Kandidatenprofil steht im Klartext in der Datenbank.');

            return Command::SUCCESS;
        }

        if (!$this->verschluesselung->istEingerichtet()) {
            $io->error(\sprintf('%d Kandidatenprofil(e) stehen im Klartext in der Datenbank, aber LLM_KEY_SCHLUESSEL fehlt oder ist ungültig. Schlüssel in .env.local setzen (README, „Konfiguration“) und den Befehl erneut ausführen.', $offen));

            return Command::FAILURE;
        }

        $io->success(\sprintf('%d Kandidatenprofil(e) verschlüsselt.', $this->altbestand->verschluesseln()));

        return Command::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Kandidatenprofil;

use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\DBAL\Connection;

/**
 * Altbestand von vor #152: Kandidatenprofile, deren Lebenslauf oder Prioritäten noch im Klartext in der Datenbank
 * stehen. Die Migration Version20261212100000 verschlüsselt ihn und bricht ohne Server-Schlüssel ab;
 * `app:kandidatenprofil:verschluesseln` verschlüsselt Altbestand, der anders in die Datenbank gekommen ist.
 */
final readonly class KandidatenprofilAltbestand
{
    public function __construct(
        private Connection $verbindung,
        private KandidatenprofilVerschluesselung $verschluesselung,
    ) {
    }

    /**
     * Zahl der Kandidatenprofile, bei denen Lebenslauf oder Prioritäten noch im Klartext stehen.
     */
    public function anzahl(): int
    {
        return \count($this->zeilen());
    }

    /**
     * Verschlüsselt jeden Lebenslauf und alle Prioritäten, die noch im Klartext stehen. „Geändert am“ bleibt.
     *
     * @return int Zahl der Kandidatenprofile, die verschlüsselt wurden
     *
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL, sofern es etwas zu verschlüsseln gibt
     */
    public function verschluesseln(): int
    {
        return $this->verbindung->transactional(function (): int {
            $zeilen = $this->zeilen(sperren: true);
            foreach ($zeilen as $zeile) {
                $this->verbindung->update('kandidatenprofil', [
                    'lebenslauf' => $this->verschluesselt($zeile['lebenslauf']),
                    'prioritaeten' => $this->verschluesselt($zeile['prioritaeten']),
                ], ['id' => $zeile['id']]);
            }

            return \count($zeilen);
        });
    }

    private function verschluesselt(string $gespeichert): string
    {
        return KandidatenprofilVerschluesselung::istVerschluesselt($gespeichert)
            ? $gespeichert
            : $this->verschluesselung->verschluesseln($gespeichert);
    }

    /**
     * @return list<array{id: int, lebenslauf: string, prioritaeten: string}>
     */
    private function zeilen(bool $sperren = false): array
    {
        $zeilen = [];
        $abfrage = 'SELECT id, lebenslauf, prioritaeten FROM kandidatenprofil ORDER BY id'.($sperren ? ' FOR UPDATE' : '');
        foreach ($this->verbindung->fetchAllAssociative($abfrage) as $zeile) {
            $lebenslauf = $zeile['lebenslauf'];
            $prioritaeten = $zeile['prioritaeten'];
            if (!\is_int($zeile['id']) || !\is_string($lebenslauf) || !\is_string($prioritaeten)) {
                throw new \UnexpectedValueException('Unerwartete Zeile in kandidatenprofil.');
            }
            if (KandidatenprofilVerschluesselung::istVerschluesselt($lebenslauf) && KandidatenprofilVerschluesselung::istVerschluesselt($prioritaeten)) {
                continue;
            }
            $zeilen[] = ['id' => $zeile['id'], 'lebenslauf' => $lebenslauf, 'prioritaeten' => $prioritaeten];
        }

        return $zeilen;
    }
}

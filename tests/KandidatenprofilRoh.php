<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Jobsuchender;
use App\Service\Kandidatenprofil\KandidatenprofilVerschluesselung;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\DBAL\Connection;

/**
 * Liest und schreibt Lebenslauf und Prioritäten an Doctrine vorbei, so wie sie in der Tabelle `kandidatenprofil`
 * stehen (#152): zum Prüfen, was wirklich gespeichert ist, und zum Herstellen von Altbestand im Klartext oder von
 * Werten, die mit einem anderen Server-Schlüssel verschlüsselt sind.
 */
trait KandidatenprofilRoh
{
    /**
     * @return array{lebenslauf: string, prioritaeten: string, geaendert_am: string}
     */
    protected function kandidatenprofilRoh(Jobsuchender $jobsuchender): array
    {
        $zeile = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT lebenslauf, prioritaeten, geaendert_am FROM kandidatenprofil WHERE jobsuchender_id = :id',
            ['id' => $jobsuchender->getId()],
        );
        self::assertIsArray($zeile, 'Es gibt kein Kandidatenprofil.');
        self::assertIsString($zeile['lebenslauf']);
        self::assertIsString($zeile['prioritaeten']);
        self::assertIsString($zeile['geaendert_am']);

        return ['lebenslauf' => $zeile['lebenslauf'], 'prioritaeten' => $zeile['prioritaeten'], 'geaendert_am' => $zeile['geaendert_am']];
    }

    /**
     * Schreibt die Werte genau so in die Tabelle; legt die Zeile an, wenn es noch keine gibt.
     */
    protected function kandidatenprofilRohSchreiben(Jobsuchender $jobsuchender, string $lebenslauf, string $prioritaeten): void
    {
        $verbindung = self::getContainer()->get(Connection::class);
        $geaendert = $verbindung->update('kandidatenprofil', ['lebenslauf' => $lebenslauf, 'prioritaeten' => $prioritaeten], ['jobsuchender_id' => $jobsuchender->getId()]);
        if (0 === $geaendert) {
            $verbindung->executeStatement(
                "INSERT INTO kandidatenprofil (jobsuchender_id, lebenslauf, prioritaeten, geaendert_am) VALUES (:jobsuchender, :lebenslauf, :prioritaeten, '2026-11-24 10:00:00')",
                ['jobsuchender' => $jobsuchender->getId(), 'lebenslauf' => $lebenslauf, 'prioritaeten' => $prioritaeten],
            );
        }
    }

    /**
     * Ein Wert, wie ihn ein Server mit einem anderen LLM_KEY_SCHLUESSEL gespeichert hätte.
     */
    protected static function mitAnderemSchluesselVerschluesselt(string $klartext): string
    {
        $andere = new KandidatenprofilVerschluesselung(new ApiKeyVerschluesselung(base64_encode(str_repeat('z', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES))));

        return $andere->verschluesseln($klartext);
    }

    /**
     * Ein Wert, wie ihn dieser Server (LLM_KEY_SCHLUESSEL aus .env.test) speichert.
     */
    protected static function mitServerSchluesselVerschluesselt(string $klartext): string
    {
        $schluessel = $_SERVER['LLM_KEY_SCHLUESSEL'] ?? null;
        self::assertIsString($schluessel);

        return (new KandidatenprofilVerschluesselung(new ApiKeyVerschluesselung($schluessel)))->verschluesseln($klartext);
    }
}

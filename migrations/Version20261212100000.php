<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lebenslauf und Prioritäten stehen ab jetzt verschlüsselt in `kandidatenprofil` (#152): gleiches Verfahren und
 * gleicher Schlüssel wie beim API-Key (`sodium_crypto_secretbox` mit LLM_KEY_SCHLUESSEL, ADR 0006), als
 * `verschluesselt:v1:` + base64(Nonce ‖ Geheimtext). Das Schema bleibt, die Migration verschlüsselt nur den Bestand.
 *
 * Ist beim Migrieren kein gültiger LLM_KEY_SCHLUESSEL gesetzt und steht noch ein Lebenslauf oder stehen noch
 * Prioritäten im Klartext, bricht die Migration ab und ändert nichts (Entscheidung des PO vom 12.12.2026): Ein
 * Deployment schlägt dann sichtbar fehl, statt den Bestand unbemerkt im Klartext zu lassen. Ohne Klartext (leere
 * Tabelle oder alles schon verschlüsselt) läuft sie auch ohne Schlüssel durch.
 */
final class Version20261212100000 extends AbstractMigration
{
    private const string PRAEFIX = 'verschluesselt:v1:';

    public function getDescription(): string
    {
        return 'kandidatenprofil: Lebenslauf und Prioritäten verschlüsseln (#152)';
    }

    public function up(Schema $schema): void
    {
        $klartext = array_values(array_filter(
            $this->zeilen(),
            static fn (array $zeile): bool => !str_starts_with($zeile['lebenslauf'], self::PRAEFIX) || !str_starts_with($zeile['prioritaeten'], self::PRAEFIX),
        ));
        if ([] === $klartext) {
            return;
        }

        $schluessel = self::schluessel();
        $this->abortIf(null === $schluessel, \sprintf('%d Kandidatenprofil(e) stehen noch im Klartext, und LLM_KEY_SCHLUESSEL fehlt oder ist ungültig. Schlüssel in .env.local setzen (32 Byte, base64; auf dem Server erzeugt ihn bin/wizard-server.sh) und die Migration erneut ausführen.', \count($klartext)));
        \assert(null !== $schluessel);

        foreach ($klartext as $zeile) {
            $this->addSql('UPDATE kandidatenprofil SET lebenslauf = :lebenslauf, prioritaeten = :prioritaeten WHERE id = :id', [
                'lebenslauf' => self::verschluesselt($zeile['lebenslauf'], $schluessel),
                'prioritaeten' => self::verschluesselt($zeile['prioritaeten'], $schluessel),
                'id' => $zeile['id'],
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        $verschluesselt = array_values(array_filter(
            $this->zeilen(),
            static fn (array $zeile): bool => str_starts_with($zeile['lebenslauf'], self::PRAEFIX) || str_starts_with($zeile['prioritaeten'], self::PRAEFIX),
        ));
        if ([] === $verschluesselt) {
            return;
        }

        $schluessel = self::schluessel();
        $this->abortIf(null === $schluessel, 'Ohne gültigen LLM_KEY_SCHLUESSEL lassen sich Lebenslauf und Prioritäten nicht entschlüsseln.');
        \assert(null !== $schluessel);

        foreach ($verschluesselt as $zeile) {
            $this->addSql('UPDATE kandidatenprofil SET lebenslauf = :lebenslauf, prioritaeten = :prioritaeten WHERE id = :id', [
                'lebenslauf' => $this->entschluesselt($zeile['lebenslauf'], $schluessel),
                'prioritaeten' => $this->entschluesselt($zeile['prioritaeten'], $schluessel),
                'id' => $zeile['id'],
            ]);
        }
    }

    /**
     * @return list<array{id: int, lebenslauf: string, prioritaeten: string}>
     */
    private function zeilen(): array
    {
        $zeilen = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, lebenslauf, prioritaeten FROM kandidatenprofil ORDER BY id') as $zeile) {
            if (!\is_int($zeile['id']) || !\is_string($zeile['lebenslauf']) || !\is_string($zeile['prioritaeten'])) {
                throw new \UnexpectedValueException('Unerwartete Zeile in kandidatenprofil.');
            }
            $zeilen[] = ['id' => $zeile['id'], 'lebenslauf' => $zeile['lebenslauf'], 'prioritaeten' => $zeile['prioritaeten']];
        }

        return $zeilen;
    }

    /**
     * Der Server-Schlüssel als 32 Byte; null ohne gültigen LLM_KEY_SCHLUESSEL (32 Byte, base64).
     */
    private static function schluessel(): ?string
    {
        $wert = $_SERVER['LLM_KEY_SCHLUESSEL'] ?? $_ENV['LLM_KEY_SCHLUESSEL'] ?? getenv('LLM_KEY_SCHLUESSEL');
        if (!\is_string($wert)) {
            return null;
        }
        $roh = base64_decode(trim($wert), true);

        return \is_string($roh) && \SODIUM_CRYPTO_SECRETBOX_KEYBYTES === \strlen($roh) ? $roh : null;
    }

    private static function verschluesselt(string $wert, #[\SensitiveParameter] string $schluessel): string
    {
        if (str_starts_with($wert, self::PRAEFIX)) {
            return $wert;
        }
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PRAEFIX.base64_encode($nonce.sodium_crypto_secretbox($wert, $nonce, $schluessel));
    }

    private function entschluesselt(string $wert, #[\SensitiveParameter] string $schluessel): string
    {
        if (!str_starts_with($wert, self::PRAEFIX)) {
            return $wert;
        }
        $roh = base64_decode(substr($wert, \strlen(self::PRAEFIX)), true);
        $klartext = \is_string($roh) && \strlen($roh) >= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES
            ? sodium_crypto_secretbox_open(substr($roh, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($roh, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $schluessel)
            : false;
        $this->abortIf(false === $klartext, 'Ein Kandidatenprofil lässt sich mit diesem LLM_KEY_SCHLUESSEL nicht entschlüsseln.');
        \assert(\is_string($klartext));

        return $klartext;
    }
}

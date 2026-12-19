<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Arbeitnow als Quelle (#231, Konzept § 4.3, § 5): Spalte `quellen_lauf.uebersprungen` für verworfene Anzeigen (bei
 * Arbeitnow die ohne Ort und nicht remote). Die Version vor #231 kennt sie nicht; mit dem Standardwert 0 schreibt sie
 * weiter BA-Läufe (Konzept § 4.10).
 */
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte quellen_lauf.uebersprungen (#231)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quellen_lauf ADD uebersprungen INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quellen_lauf DROP uebersprungen');
    }
}

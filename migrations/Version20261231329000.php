<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bewerbungen als Tabelle (#329, Konzept § 4.11, § 5): neue Spalte `jobsuchender.bewerbungsansicht` mit der gewählten
 * Ansicht der Seite „Bewerbungen“, Standard „karten“.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur eine neue Spalte mit Standard in der Datenbank, die die
 * Version davor nicht kennt und beim Anlegen eines Kontos mit „karten“ füllt. Nichts wird entfernt oder überschrieben.
 */
final class Version20261231329000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Gewählte Ansicht der Seite „Bewerbungen“ am Konto (#329)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE jobsuchender ADD bewerbungsansicht VARCHAR(10) DEFAULT 'karten' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP bewerbungsansicht');
    }
}

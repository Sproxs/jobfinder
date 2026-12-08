<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ergebnis des Uploads nach Google Drive am BackupLauf (#65, Konzept § 4.9, § 5).
 */
final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'backup_lauf: drive_hochgeladen, drive_fehler (#65)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE backup_lauf ADD drive_hochgeladen TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE backup_lauf ADD drive_fehler TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE backup_lauf DROP drive_hochgeladen');
        $this->addSql('ALTER TABLE backup_lauf DROP drive_fehler');
    }
}

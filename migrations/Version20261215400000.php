<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Funkstille-Tage je Jobsuchendem (#214, Konzept § 4.11, § 5): Spalte `jobsuchender.funkstille_tage`, Standard 14.
 *
 * Nur eine neue Spalte mit Default: Die Version vor #214 kennt sie nicht, neue Konten bekommen den Default
 * (Konzept § 4.10).
 */
final class Version20261215400000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte jobsuchender.funkstille_tage (#214)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD funkstille_tage INT DEFAULT 14 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP funkstille_tage');
    }
}

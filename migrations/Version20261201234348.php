<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notizen in der Sichtung (#46, Konzept § 4.5, § 5): ein Freitextfeld ohne Verlauf.
 */
final class Version20261201234348 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sichtung: notizen (#46)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD notizen TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP notizen');
    }
}

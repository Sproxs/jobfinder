<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Verwerfgrund in der Sichtung (#45, Konzept § 4.5, § 5): optional und nur im Stand „Verworfen“.
 */
final class Version20261129150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sichtung: verwerfgrund (#45)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD verwerfgrund TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP verwerfgrund');
    }
}

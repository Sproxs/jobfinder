<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Suchprofile von der Tagesmail ausnehmen (#268, Konzept § 4.8, § 5): am Suchprofil `in_tagesmail`, ob seine Treffer in
 * die Tagesmail kommen.
 *
 * Standard an, auch für bestehende Suchprofile. Der Default bleibt in der Datenbank stehen: Die Version vor #268 kennt
 * die Spalte nicht, legt Suchprofile ohne sie an und bekommt so ebenfalls „an“ (Konzept § 4.10).
 */
final class Version20261225268000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte in_tagesmail an suchprofil (#268)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE suchprofil ADD in_tagesmail BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE suchprofil DROP in_tagesmail');
    }
}

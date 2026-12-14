<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * „Zuletzt aktiv“ am Jobsuchenden für die Kontenliste des Admins (#195): Kalendertag (Europe/Berlin) der letzten
 * angemeldeten Anfrage. Bestehende Konten bekommen keinen Wert und erscheinen als „unbekannt“, bis sie aktiv werden.
 *
 * Die neue Spalte ist optional und stört die Version vor #195 nicht (Konzept § 4.10).
 */
final class Version20261214090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'jobsuchender.zuletzt_aktiv (#195)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD zuletzt_aktiv DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP zuletzt_aktiv');
    }
}

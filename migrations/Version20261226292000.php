<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Teilweise gelesene Mails (#292, Konzept § 4.3, § 5): `unverarbeitete_mail.teilweise_gelesen` sagt, dass der Jobfinder
 * aus der Mail einen Teil der Stellen übernommen hat; nur solche Mails zeigt die Trefferliste. Bestehende Mails sind
 * nicht erkannte Mails ohne gelesene Stelle.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur eine neue Spalte mit Standardwert, sodass die Version davor
 * Zeilen ohne sie anlegt.
 */
final class Version20261226292000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Nicht erkannte Mails: Spalte teilweise_gelesen (#292)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE unverarbeitete_mail ADD teilweise_gelesen BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE unverarbeitete_mail DROP teilweise_gelesen');
    }
}

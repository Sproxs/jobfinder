<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Automatisch bewerben (#304, Konzept § 4.12, § 5): Schwelle und Tagesgrenze je Konto, `jobsuchender.bewerbung_schwelle`
 * (Standard 75) und `jobsuchender.bewerbung_tagesgrenze` (Standard 5). Bestehende Konten bekommen die Standardwerte, die
 * bisher fest galten; es ändert sich also nichts.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): zwei neue Spalten mit Standardwert; die Version davor kennt sie
 * nicht und schreibt sie nie. Nichts wird entfernt oder überschrieben.
 */
final class Version20261230304000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Schwelle und Tagesgrenze für das automatische Bewerben (#304)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD bewerbung_schwelle SMALLINT DEFAULT 75 NOT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD bewerbung_tagesgrenze SMALLINT DEFAULT 5 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP bewerbung_schwelle');
        $this->addSql('ALTER TABLE jobsuchender DROP bewerbung_tagesgrenze');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Die KI liest den Anzeigentext (#326, Konzept § 4.12, § 5): neue Spalte `anzeige.textlesung` mit dem verschlüsselten
 * Ergebnis (Textlesungsablage).
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur eine neue Spalte ohne Pflicht, die die Version davor nicht
 * kennt und nie schreibt. Nichts wird entfernt oder überschrieben.
 */
final class Version20261231326000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ergebnis der KI beim Lesen des Anzeigentexts an der Anzeige (#326)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD textlesung TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP textlesung');
    }
}

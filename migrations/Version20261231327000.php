<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bewerbungsadresse auf der Webseite der Firma (#327, Konzept § 4.12, § 5): neue Spalte `anzeige.webseitensuche` mit dem
 * verschlüsselten Ergebnis der Suche (Webseitenablage).
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur eine neue Spalte ohne Pflicht, die die Version davor nicht
 * kennt und nie schreibt. Nichts wird entfernt oder überschrieben.
 */
final class Version20261231327000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suche nach der Bewerbungsadresse auf der Webseite der Firma an der Anzeige (#327)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD webseitensuche TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP webseitensuche');
    }
}

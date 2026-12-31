<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Datum einer Bewerbung ändern (#330, Konzept § 4.11, § 5): neue Spalte `sichtung.beworben_am_eigen` mit dem eigenen
 * Datum „Beworben am“; null = automatisch aus dem Verlauf. Für bestehende Bewerbungen bleibt sie leer.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur eine neue Spalte, die NULL erlaubt und die die Version davor
 * nicht kennt. Nichts wird entfernt oder überschrieben.
 */
final class Version20261231330000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eigenes Datum „Beworben am“ am Treffer (#330)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD beworben_am_eigen DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP beworben_am_eigen');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Abruf der verlinkten Originalanzeige der Firma (#300, Konzept § 4.12, § 5): `anzeige.originalanzeige` (Ergebnis samt
 * erkannten Adressen und Bewerbungslink, verschlüsselt) und `anzeige.originalanzeige_abgerufen_am` (höchstens ein
 * Abruf je Anzeige).
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue Spalten, die NULL sein dürfen.
 */
final class Version20261229300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anzeige: Abruf der Originalanzeige der Firma (#300)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD originalanzeige TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE anzeige ADD originalanzeige_abgerufen_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP originalanzeige');
        $this->addSql('ALTER TABLE anzeige DROP originalanzeige_abgerufen_am');
    }
}

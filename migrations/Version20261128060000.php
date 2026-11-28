<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entfernung vom Wohnort in der Sichtung (#41, Konzept § 4.5, § 5). Bestehende Sichtungen bleiben ohne
 * Entfernung, bis sie neu gesichtet werden.
 */
final class Version20261128060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sichtung: entfernung_km (#41)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD entfernung_km INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP entfernung_km');
    }
}

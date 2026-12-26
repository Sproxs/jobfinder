<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Originallink einer Anzeige aus einer Mail (#252, Konzept § 4.3, § 5): Spalte `anzeige.original_link`, verschlüsselt,
 * null bei allen Anzeigen, deren Link gekürzt ist oder fehlt. Bestehende Anzeigen brauchen keine Daten. Die Version
 * davor kennt die Spalte nicht und lässt sie in Ruhe (Konzept § 4.10).
 */
final class Version20261226252000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte anzeige.original_link (#252)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD original_link TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP original_link');
    }
}

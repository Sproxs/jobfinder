<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anschreiben per Anweisung überarbeiten (#216, Konzept § 4.11, § 5): Spalte `anschreiben.vorige_fassung` (der Text vor
 * der letzten Überarbeitung, nur verschlüsselt wie der Text; null = keine).
 *
 * Nur eine neue Spalte mit null: Die Version vor #216 kennt sie nicht und schreibt weiter Anschreiben ohne vorige
 * Fassung (Konzept § 4.10).
 */
final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte anschreiben.vorige_fassung (#216)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anschreiben ADD vorige_fassung TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anschreiben DROP vorige_fassung');
    }
}

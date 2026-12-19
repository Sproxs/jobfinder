<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Admin trennt eine Anzeige von ihrer Stelle (#233, Konzept § 4.4 Punkt 3, § 5): Spalte `sichtung.stelle_getrennt_am`,
 * wann zuletzt eine Anzeige von der Stelle abgetrennt wurde, wie der Jobsuchende sie sieht; eine ältere Bewertung gilt
 * dann als veraltet. null = nie.
 *
 * Nur eine neue Spalte mit null: Die Version vor #233 kennt sie nicht und trennt nicht (Konzept § 4.10).
 */
final class Version20261219100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte sichtung.stelle_getrennt_am (#233)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD stelle_getrennt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP stelle_getrennt_am');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Wegen aufgebrauchtem Guthaben abgelehnte LLM-Calls (#285, Konzept § 4.6, § 5): Spalte
 * `llm_verbrauch.wegen_guthaben_abgelehnt`, Standard false. Frühere Einträge bleiben ungekennzeichnet (Ticket: kein
 * nachträgliches Kennzeichnen). Die Version davor kennt die Spalte nicht; der Standardwert füllt sie für ihre Einträge
 * (Konzept § 4.10).
 */
final class Version20261226285000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte llm_verbrauch.wegen_guthaben_abgelehnt (#285)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE llm_verbrauch ADD wegen_guthaben_abgelehnt BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE llm_verbrauch DROP wegen_guthaben_abgelehnt');
    }
}

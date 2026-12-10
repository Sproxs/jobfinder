<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Eigener API-Key und eigenes Tageslimit pro Jobsuchendem (#117, ADR 0006, Konzept § 5). Der Key steht nur
 * verschlüsselt in api_key_verschluesselt; tageslimit null heißt Standard LLM_TAGESLIMIT.
 */
final class Version20261210180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'jobsuchender: api_key_verschluesselt, api_key_hinterlegt_am, api_key_ungueltig_seit, tageslimit (#117)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD api_key_verschluesselt TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD api_key_hinterlegt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD api_key_ungueltig_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD tageslimit INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP api_key_verschluesselt');
        $this->addSql('ALTER TABLE jobsuchender DROP api_key_hinterlegt_am');
        $this->addSql('ALTER TABLE jobsuchender DROP api_key_ungueltig_seit');
        $this->addSql('ALTER TABLE jobsuchender DROP tageslimit');
    }
}

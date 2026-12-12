<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Konto löschen mit Löschfrist (#139, ADR 0007 E5): `loeschung_beantragt_am` am Jobsuchenden. Kein bestehendes
 * Konto ist in der Löschfrist. Die Spalte ist optional, die Version vor #139 läuft also auch mit ihr
 * (Konzept § 4.10).
 */
final class Version20261212150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'jobsuchender.loeschung_beantragt_am (#139)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD loeschung_beantragt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP loeschung_beantragt_am');
    }
}

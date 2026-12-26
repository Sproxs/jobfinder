<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Arbeitsmodell aus Job-Alert-Mails (#293, Konzept § 4.3, § 4.4, § 5): `anzeige.arbeitsmodell` trägt das Arbeitsmodell
 * einer privaten Anzeige, das nur für ihren Jobsuchenden gilt (bisher nur aus Mails). Bestehende Anzeigen nennen keins.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur eine neue Spalte, die NULL sein darf; die Version davor legt
 * Anzeigen ohne sie an.
 */
final class Version20261226293000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anzeige: Spalte arbeitsmodell für private Anzeigen (#293)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD arbeitsmodell VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP arbeitsmodell');
    }
}

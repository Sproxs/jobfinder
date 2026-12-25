<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hinweis bei ausgefallener KI-Bewertung in der Tagesmail (#265, Konzept § 4.8, § 5): beim Jobsuchenden
 * `bewertungsausfall_gemeldet_am`, wann die Tagesmail den laufenden Ausfall gemeldet hat (null = kein Ausfall gemeldet
 * oder der gemeldete ist vorbei).
 *
 * Die Spalte ist nullable ohne Daten: Ein Ausfall, der schon besteht, gilt damit als noch nicht gemeldet und steht in
 * der nächsten Mail. Die Version vor #265 kennt die Spalte nicht und lässt sie unverändert (Konzept § 4.10).
 */
final class Version20261225265000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte bewertungsausfall_gemeldet_am an jobsuchender (#265)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD bewertungsausfall_gemeldet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP bewertungsausfall_gemeldet_am');
    }
}

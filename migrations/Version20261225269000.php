<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Versand der Tagesmails auf der Statusseite (#269, Konzept § 4.8, § 5): beim Jobsuchenden
 * `tagesmail_zuletzt_gescheitert_am`, wann ein Durchlauf der Tagesmail zuletzt auch nach allen Wiederholungen
 * gescheitert ist (null = nie).
 *
 * Die Spalte ist nullable ohne Daten: Was vor #269 gescheitert ist, zählt nicht. Die Version vor #269 kennt die Spalte
 * nicht und lässt sie unverändert (Konzept § 4.10).
 */
final class Version20261225269000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte tagesmail_zuletzt_gescheitert_am an jobsuchender (#269)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_zuletzt_gescheitert_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_zuletzt_gescheitert_am');
    }
}

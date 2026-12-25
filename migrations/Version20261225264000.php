<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Funkstille in der Tagesmail (#264, Konzept § 4.8, § 5): bei der Sichtung `funkstille_gemeldet_am`, wann die
 * Tagesmail zuletzt eine Funkstille an diesem Treffer gemeldet hat (null = nie).
 *
 * Die Spalte ist nullable ohne Daten: Bestehende Funkstille gilt damit als noch nicht gemeldet und steht in der ersten
 * Mail. Die Version vor #264 kennt die Spalte nicht und lässt sie unverändert (Konzept § 4.10).
 */
final class Version20261225264000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte funkstille_gemeldet_am an sichtung (#264)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD funkstille_gemeldet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP funkstille_gemeldet_am');
    }
}

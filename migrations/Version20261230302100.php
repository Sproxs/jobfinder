<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Korrektur zu #302 (Konzept § 4.12, § 5): Ob die Anzeige nach Gehaltswunsch oder Startdatum fragt, meldet jetzt die
 * schreibende KI; die automatische Bewerbung merkt sich ihre letzte Meldung in `anzeige_fragt_gehaltswunsch` und
 * `anzeige_fragt_startdatum` (null = für diesen Anstoß noch nichts gemeldet, so auch alle bestehenden Bewerbungen).
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur zwei neue Spalten, die NULL sein dürfen; die Version davor
 * kennt sie nicht. Nichts wird entfernt oder überschrieben.
 */
final class Version20261230302100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Automatische Bewerbung merkt sich, ob die Anzeige nach Gehaltswunsch und Startdatum fragt (Korrektur zu #302)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE automatische_bewerbung ADD anzeige_fragt_gehaltswunsch BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD anzeige_fragt_startdatum BOOLEAN DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE automatische_bewerbung DROP anzeige_fragt_gehaltswunsch');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP anzeige_fragt_startdatum');
    }
}

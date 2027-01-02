<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * „Ganze Anzeige einfügen“ (#376, Felder vom PO mit dem Ticket freigegeben, Festlegung 3): An einer Anzeige aus einer
 * Mail steht, ob und wann sie mit der ganzen Anzeige vervollständigt wurde, woher diese stammt (vom Jobsuchenden
 * eingefügt oder, mit #377, von der Webseite der Firma) und ihr Link. Titel und Text stehen in den bestehenden
 * Spalten `titel` und `beschreibung` der Anzeige.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue, nullable Spalten, die die Version davor nicht kennt.
 * Nichts wird entfernt oder überschrieben; bestehende Anzeigen bleiben ohne ganze Anzeige.
 */
final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ganze Anzeige an einer Anzeige aus einer Mail (#376)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD ganze_anzeige_herkunft VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE anzeige ADD ganze_anzeige_link TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE anzeige ADD ganze_anzeige_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP ganze_anzeige_herkunft');
        $this->addSql('ALTER TABLE anzeige DROP ganze_anzeige_link');
        $this->addSql('ALTER TABLE anzeige DROP ganze_anzeige_am');
    }
}

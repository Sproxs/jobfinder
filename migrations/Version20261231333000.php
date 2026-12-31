<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bewerbungsmails einzeln und zu krummen Uhrzeiten (#333, Konzept § 4.12): am Konto der heutige Beginn
 * (`versandbeginn`) und ab wann die nächste Mail raus darf (`naechster_versand_ab`); an der automatischen Bewerbung,
 * wann sie versandfertig wurde (`versandfertig_am`), ob sie mit „Abschicken“ freigegeben ist (`von_hand_freigegeben`)
 * und ab wann der Versand sie erneut versucht (`naechster_versuch_ab`).
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue Spalten, nullable oder mit Standard in der Datenbank,
 * die die Version davor nicht kennt. Nichts wird entfernt oder überschrieben. Schon versandfertige Bewerbungen haben
 * kein `versandfertig_am` und gehen deshalb mit Abstand raus wie Liegengebliebenes.
 */
final class Version20261231333000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Beginn und Abstand des Versands am Konto, Versandfertig-Zeitpunkt an der automatischen Bewerbung (#333)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD versandbeginn TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD naechster_versand_ab TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD versandfertig_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD von_hand_freigegeben BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD naechster_versuch_ab TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP versandbeginn');
        $this->addSql('ALTER TABLE jobsuchender DROP naechster_versand_ab');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP versandfertig_am');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP von_hand_freigegeben');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP naechster_versuch_ab');
    }
}

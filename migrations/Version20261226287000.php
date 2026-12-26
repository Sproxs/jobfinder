<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * KI-Freigabe je Funktion (#287, ADR 0008, Konzept § 5): „erteilt am“ und „zugestimmt am“ je Funktion (Bewerten,
 * Vorausfüllen) in eigenen Spalten an `ki_freigabe`. Bestehende, nicht beendete Freigaben behalten beide Funktionen
 * mit dem Zeitpunkt der Freigabe und ihrer Zustimmung; niemand muss neu zustimmen.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue Spalten, nullable. `erteilt_am` und `zugestimmt_am`
 * bleiben; die neue Version schreibt `zugestimmt_am` nur bei Zustimmung zu beiden Funktionen (die Version davor liest
 * darin die Zustimmung zur ganzen Freigabe), und eine Zeile, die die Version davor ohne die neuen Spalten anlegt, gilt
 * für die neue Version als Freigabe für beide Funktionen. Bestehende Zeilen bleiben dabei gültig: Ihr `zugestimmt_am`
 * gilt nach der Migration für beide Funktionen.
 */
final class Version20261226287000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'KI-Freigabe je Funktion: Spalten erteilt am und zugestimmt am für Bewerten und Vorausfüllen (#287)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ki_freigabe ADD bewerten_erteilt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ki_freigabe ADD bewerten_zugestimmt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ki_freigabe ADD vorausfuellen_erteilt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ki_freigabe ADD vorausfuellen_zugestimmt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('UPDATE ki_freigabe SET bewerten_erteilt_am = erteilt_am, bewerten_zugestimmt_am = zugestimmt_am, vorausfuellen_erteilt_am = erteilt_am, vorausfuellen_zugestimmt_am = zugestimmt_am WHERE beendet_am IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ki_freigabe DROP bewerten_erteilt_am');
        $this->addSql('ALTER TABLE ki_freigabe DROP bewerten_zugestimmt_am');
        $this->addSql('ALTER TABLE ki_freigabe DROP vorausfuellen_erteilt_am');
        $this->addSql('ALTER TABLE ki_freigabe DROP vorausfuellen_zugestimmt_am');
    }
}

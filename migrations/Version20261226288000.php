<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anschreiben über die KI-Freigabe (#288, ADR 0008, ADR 0010, Konzept § 5): „erteilt am“ und „zugestimmt am“ für
 * Anschreiben und ein eigenes Tageslimit für Anschreiben an `ki_freigabe`, vorbelegt mit 5; dazu an
 * `ki_freigabe_anfrage`, ob der Hinweis beim Anfragen Anschreiben nannte. Bestehende Freigaben bekommen Anschreiben
 * nicht dazu, bestehende Anfragen gelten nicht für Anschreiben.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue Spalten, nullable oder mit Standardwert, sodass die
 * Version davor Zeilen ohne sie anlegt. Die Spalten für Anschreiben leert sie beim Beenden nicht; die neue Version lässt
 * sie nur gelten, wenn Anschreiben nicht vor der Freigabe erteilt sind (KiFreigabe::anschreibenVeraltet()).
 */
final class Version20261226288000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anschreiben über die KI-Freigabe: Spalten für Anschreiben und Tageslimit für Anschreiben, Anfrage mit Anschreiben (#288)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ki_freigabe ADD tageslimit_anschreiben INT DEFAULT 5 NOT NULL');
        $this->addSql('ALTER TABLE ki_freigabe ADD tageslimit_anschreiben_jobsuchender INT DEFAULT NULL');
        $this->addSql('ALTER TABLE ki_freigabe ADD anschreiben_erteilt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ki_freigabe ADD anschreiben_zugestimmt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ki_freigabe_anfrage ADD anschreiben_im_hinweis BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ki_freigabe DROP tageslimit_anschreiben');
        $this->addSql('ALTER TABLE ki_freigabe DROP tageslimit_anschreiben_jobsuchender');
        $this->addSql('ALTER TABLE ki_freigabe DROP anschreiben_erteilt_am');
        $this->addSql('ALTER TABLE ki_freigabe DROP anschreiben_zugestimmt_am');
        $this->addSql('ALTER TABLE ki_freigabe_anfrage DROP anschreiben_im_hinweis');
    }
}

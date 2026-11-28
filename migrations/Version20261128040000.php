<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Suchprofile haben keinen eigenen Ort mehr, der Umkreis gilt um den Wohnort (#39, ADR 0003).
 * „vor Ort okay“ wird zu „egal“, „nur remote“ hat keinen Umkreis.
 */
final class Version20261128040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Suchprofil ohne eigenen Ort, Remote-Modus „vor Ort okay“ entfällt (#39)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE suchprofil SET remote_modus = 'egal' WHERE remote_modus = 'vor_ort_okay'");
        $this->addSql("UPDATE suchprofil SET umkreis_km = NULL WHERE remote_modus = 'nur_remote'");
        $this->addSql('ALTER TABLE suchprofil DROP ort_label');
        $this->addSql('ALTER TABLE suchprofil DROP ort_lat');
        $this->addSql('ALTER TABLE suchprofil DROP ort_lon');
    }

    /**
     * Stellt nur die Spalten wieder her. Orte, „vor Ort okay“ und Umkreise bei „nur remote“ sind verloren.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE suchprofil ADD ort_label VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE suchprofil ADD ort_lat DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE suchprofil ADD ort_lon DOUBLE PRECISION DEFAULT NULL');
    }
}

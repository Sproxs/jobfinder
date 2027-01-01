<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Die KI liest den Ansprechpartner aus der Anzeige (#331, Konzept § 4.11, § 5): `ansprechpartner.aus_anzeige` kennzeichnet
 * Einträge aus dem Anzeigentext, `sichtung.ansprechpartner_aus_anzeige_am` hält fest, dass sie für den Treffer
 * berücksichtigt wurden (F12). Die Personen selbst stehen in der schon vorhandenen Spalte `anzeige.textlesung`.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue Spalten, eine mit Standard false, eine ohne Pflicht; die
 * Version davor kennt sie nicht und schreibt Ansprechpartner mit dem Standard. Nichts wird entfernt oder überschrieben.
 */
final class Version20261231331000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ansprechpartner aus dem Anzeigentext (#331)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ansprechpartner ADD aus_anzeige BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE sichtung ADD ansprechpartner_aus_anzeige_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP ansprechpartner_aus_anzeige_am');
        $this->addSql('ALTER TABLE ansprechpartner DROP aus_anzeige');
    }
}

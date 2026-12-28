<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Eigene Bewerbungsadresse am Treffer (#299, Konzept § 4.12, § 5): `sichtung.bewerbungsadresse` (verschlüsselt) und
 * `sichtung.bewerbungsadresse_geaendert_am`. Ohne eigene Angabe gilt die im Anzeigentext erkannte Adresse; die wird
 * nicht gespeichert, sondern bei Bedarf aus dem Text gelesen.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue Spalten, die NULL sein dürfen.
 */
final class Version20261228299000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sichtung: eigene Bewerbungsadresse des Jobsuchenden (#299)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD bewerbungsadresse TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE sichtung ADD bewerbungsadresse_geaendert_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP bewerbungsadresse');
        $this->addSql('ALTER TABLE sichtung DROP bewerbungsadresse_geaendert_am');
    }
}

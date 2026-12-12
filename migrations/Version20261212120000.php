<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * „Konfidenz“ heißt „Datengrundlage“ (#130): Die Spalte wird umbenannt und die Stufen übertragen
 * (hoch → gut, mittel → mittel, niedrig → duenn). Die Bedeutung bleibt gleich, vorhandene Bewertungen
 * bleiben gültig.
 */
final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'bewertung: konfidenz heißt datengrundlage, Stufen gut/mittel/duenn (#130)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bewertung RENAME COLUMN konfidenz TO datengrundlage');
        $this->addSql("UPDATE bewertung SET datengrundlage = CASE datengrundlage WHEN 'hoch' THEN 'gut' WHEN 'niedrig' THEN 'duenn' ELSE datengrundlage END WHERE datengrundlage IN ('hoch', 'niedrig')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bewertung RENAME COLUMN datengrundlage TO konfidenz');
        $this->addSql("UPDATE bewertung SET konfidenz = CASE konfidenz WHEN 'gut' THEN 'hoch' WHEN 'duenn' THEN 'niedrig' ELSE konfidenz END WHERE konfidenz IN ('gut', 'duenn')");
    }
}

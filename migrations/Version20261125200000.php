<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'quellen_lauf: Schlüssel der Abfrage, damit der reguläre BA-Lauf den letzten erfolgreichen Lauf jeder Abfrage findet (#14)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quellen_lauf ADD abfrage_schluessel TEXT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_quellen_lauf_abfrage_schluessel ON quellen_lauf (quelle, art, abfrage_schluessel)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_quellen_lauf_abfrage_schluessel');
        $this->addSql('ALTER TABLE quellen_lauf DROP abfrage_schluessel');
    }
}

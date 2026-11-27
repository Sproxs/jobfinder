<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'BA-Voll-Abgleich: Zahl der Teilabfragen im Quellenlauf (#27)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quellen_lauf ADD teilabfragen INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quellen_lauf DROP teilabfragen');
    }
}

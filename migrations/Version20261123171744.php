<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123171744 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ortscache für Nominatim-Antworten';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE ortscache (
              anfrage TEXT NOT NULL,
              lat DOUBLE PRECISION DEFAULT NULL,
              lon DOUBLE PRECISION DEFAULT NULL,
              abgefragt_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY (anfrage)
            )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ortscache');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sessions in PostgreSQL statt im Dateisystem des Containers (#141). Tabelle und Index wie von
 * PdoSessionHandler::configureSchema erzeugt; sess_lifetime ist der Ablaufzeitpunkt (Unix-Zeit).
 */
final class Version20261211083352 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'sessions: Sessions für den PdoSessionHandler (#141)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sessions (sess_id VARCHAR(128) NOT NULL, sess_data BYTEA NOT NULL, sess_lifetime INT NOT NULL, sess_time INT NOT NULL, PRIMARY KEY (sess_id))');
        $this->addSql('CREATE INDEX sess_lifetime_idx ON sessions (sess_lifetime)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sessions');
    }
}

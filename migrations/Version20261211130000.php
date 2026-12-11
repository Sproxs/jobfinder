<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nominatim-Drossel über alle Prozesse (#143): naechste_freigabe ist der Zeitpunkt in
 * Unix-Sekunden (mit Mikrosekunden), ab dem die nächste Anfrage erlaubt ist.
 */
final class Version20261211130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'drosselstand: gemeinsamer Stand der Nominatim-Drossel (#143)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE drosselstand (name VARCHAR(50) NOT NULL, naechste_freigabe DOUBLE PRECISION NOT NULL, PRIMARY KEY (name))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE drosselstand');
    }
}

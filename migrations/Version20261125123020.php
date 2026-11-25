<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125123020 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'anzeige.verschwunden_seit: seit wann die Quelle die Anzeige nicht mehr liefert';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD verschwunden_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP verschwunden_seit');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Laufzeit von Arbeitnow-Anzeigen (#232, Konzept § 4.3 „Verschwunden“, § 5): Spalte `anzeige.wieder_aktiv_seit`, wann
 * eine verschwundene Anzeige zuletzt wieder aufgetaucht ist; null = nie. Ohne Wert zählt die Laufzeit ab
 * `abgerufen_am`, deshalb braucht es keine Daten. Die Version vor #232 kennt die Spalte nicht und lässt sie null
 * (Konzept § 4.10); taucht während des Wechsels eine verschwundene Arbeitnow-Anzeige wieder auf, zählt ihre Laufzeit
 * dann weiter ab dem ersten Abrufen.
 */
final class Version20261220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalte anzeige.wieder_aktiv_seit (#232)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD wieder_aktiv_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige DROP wieder_aktiv_seit');
    }
}

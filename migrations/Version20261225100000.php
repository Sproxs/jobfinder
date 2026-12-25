<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tagesmail einschalten und regelmäßig verschicken (#260, Konzept § 4.8, § 5): beim Jobsuchenden
 * `tagesmail_eingeschaltet_am` (null = aus), `tagesmail_eingeplant_am` (letzter Durchlauf), `tagesmail_zuletzt_geprueft_am`
 * und `letzte_tagesmail_am`; bei der Sichtung `tagesmail_geprueft_am` (null = noch nicht geprüft).
 *
 * Alle Spalten sind nullable ohne Daten: Für bestehende Konten ist die Tagesmail damit aus. Die Version vor #260 kennt
 * die Spalten nicht und lässt sie unverändert (Konzept § 4.10).
 */
final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Spalten für die Tagesmail an jobsuchender und sichtung (#260)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_eingeschaltet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_eingeplant_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_zuletzt_geprueft_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD letzte_tagesmail_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE sichtung ADD tagesmail_geprueft_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_eingeschaltet_am');
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_eingeplant_am');
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_zuletzt_geprueft_am');
        $this->addSql('ALTER TABLE jobsuchender DROP letzte_tagesmail_am');
        $this->addSql('ALTER TABLE sichtung DROP tagesmail_geprueft_am');
    }
}

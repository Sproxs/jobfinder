<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stunde, Wochentage und Mindest-Score der Tagesmail und der ausgeblendete Hinweis in der Trefferliste (#261, Konzept
 * § 4.8, § 5): beim Jobsuchenden `tagesmail_stunde` (Standard 7), `tagesmail_wochentage` (Bitmaske, Bit 0 = Montag bis
 * Bit 6 = Sonntag, Standard 127 = alle), `tagesmail_mindest_score` (Standard 70) und
 * `tagesmail_hinweis_ausgeblendet_am` (null = nicht ausgeblendet).
 *
 * Die Standardwerte stehen in der Datenbank: Bestehende Konten behalten damit 7 Uhr, alle Tage und 70, und die Version
 * vor #261, die die Spalten nicht kennt, legt weiter Konten an (Konzept § 4.10).
 */
final class Version20261225200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stunde, Wochentage, Mindest-Score und Hinweis der Tagesmail an jobsuchender (#261)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_stunde INT DEFAULT 7 NOT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_wochentage INT DEFAULT 127 NOT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_mindest_score INT DEFAULT 70 NOT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD tagesmail_hinweis_ausgeblendet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_stunde');
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_wochentage');
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_mindest_score');
        $this->addSql('ALTER TABLE jobsuchender DROP tagesmail_hinweis_ausgeblendet_am');
    }
}

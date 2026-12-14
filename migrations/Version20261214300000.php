<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Zulassung neuer Konten durch den Admin (#198, ADR 0009): `jobsuchender.zugelassen_am` und
 * `jobsuchender.zulassung_erinnert_am`. Alle bestehenden bestätigten Konten gelten als zugelassen (ab „bestätigt
 * am“), ebenso jeder Admin (ab „bestätigt am“, sonst ab der Registrierung). Unbestätigte Konten werden mit der
 * Bestätigung wartend oder zugelassen, je nach Admin-Schalter.
 *
 * Neue Spalten sind optional: Die Version vor #198 schreibt weiter ohne sie (Konzept § 4.10). Ein Konto, das die alte
 * Version während des Wechsels bestätigt, ist danach wartend; der Admin lässt es auf der Seite „Konten“ zu.
 */
final class Version20261214300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'jobsuchender.zugelassen_am und zulassung_erinnert_am (#198)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender ADD zugelassen_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE jobsuchender ADD zulassung_erinnert_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('UPDATE jobsuchender SET zugelassen_am = bestaetigt_am WHERE bestaetigt_am IS NOT NULL');
        $this->addSql('UPDATE jobsuchender SET zugelassen_am = registriert_am WHERE ist_admin = true AND zugelassen_am IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP zugelassen_am');
        $this->addSql('ALTER TABLE jobsuchender DROP zulassung_erinnert_am');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * „Merken“ und „Bewerben“ getrennt (#344, Felder vom PO mit dem Ticket freigegeben): drei neue Zeitpunkte am Treffer.
 *
 * - `bewerben_gewuenscht_am`: Der Jobsuchende hat „Bewerben“ getippt. Überall, wo § 4.12 bisher nach „Interessant“
 *   fragte (ohne Mindest-Score, Vorrang, ohne Abstand), zählt ab jetzt dieses Feld.
 * - `bewerbung_gestoppt_am`: „Stoppen“ oder „Verwerfen“ hat eine noch nicht verschickte automatische Bewerbung
 *   angehalten; die Automatik fasst den Treffer nicht mehr an, bis er „Bewerben“ tippt.
 * - `firma_bestaetigt_am`: Er hat die Rückfrage zu einer früheren Bewerbung an dieselbe Firma (90 Tage) bestätigt.
 *
 * Bestand (Regel 10, E11): Treffer bei „Interessant“ mit einer noch nicht verschickten automatischen Bewerbung bekommen
 * den Wunsch, damit sie weiterlaufen wie bisher, auch unter dem Mindest-Score. Als Zeitpunkt gilt der letzte
 * Standwechsel (das ist der Wechsel auf „Interessant“), nicht der Zeitpunkt der Migration: Sonst gingen sie als „heute
 * gewünscht“ durch. Alle übrigen Treffer bleiben ohne Wunsch.
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue, nullable Spalten, die die Version davor nicht kennt.
 * Nichts wird entfernt oder überschrieben.
 */
final class Version20270101344000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Wunsch „Bewerben“, „Stoppen“ und bestätigte Firma am Treffer (#344)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung ADD bewerben_gewuenscht_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE sichtung ADD bewerbung_gestoppt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE sichtung ADD firma_bestaetigt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql("UPDATE sichtung s SET bewerben_gewuenscht_am = COALESCE(s.stand_geaendert_am, date_trunc('second', LOCALTIMESTAMP))
            WHERE s.bewerbungsstand = 'interessant'
              AND EXISTS (SELECT 1 FROM automatische_bewerbung b WHERE b.sichtung_id = s.id AND b.zustand <> 'verschickt')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sichtung DROP bewerben_gewuenscht_am');
        $this->addSql('ALTER TABLE sichtung DROP bewerbung_gestoppt_am');
        $this->addSql('ALTER TABLE sichtung DROP firma_bestaetigt_am');
    }
}

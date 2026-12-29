<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bewerbungen verschicken (#303, Konzept § 4.12, § 5): Versand je Konto (`jobsuchender.versand`, Standard „aus“, so auch
 * alle bestehenden Konten, und `versand_eingeschaltet_am`), Pause nach abgelehnter Anmeldung am Postfach
 * (`postfach.anmeldung_abgelehnt_seit`) und an der automatischen Bewerbung der Vermerk vor dem Versand und was
 * verschickt wurde (Empfänger und Text verschlüsselt, Dokumente wie bei der Mappe).
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur neue Spalten, die NULL sein dürfen oder einen Standard in der
 * Datenbank haben; die Version davor kennt sie nicht und legt Konten und Bewerbungen weiter an. Die neuen Zustände in
 * `automatische_bewerbung.zustand` passen in die vorhandene Spalte (VARCHAR(20)); sie entstehen erst, wenn jemand den
 * Versand einschaltet und verschickt.
 */
final class Version20261229303000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Versand automatischer Bewerbungen: Schalter, Pause am Postfach, Vermerk und Festgehaltenes (#303)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE jobsuchender ADD versand VARCHAR(10) DEFAULT 'aus' NOT NULL");
        $this->addSql('ALTER TABLE jobsuchender ADD versand_eingeschaltet_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE postfach ADD anmeldung_abgelehnt_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD versand_vermerkt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD probelauf BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD verschickt_am TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD empfaenger TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD ist_freemail BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD verschickter_text TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE automatische_bewerbung ADD verschickte_dokumente JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE jobsuchender DROP versand');
        $this->addSql('ALTER TABLE jobsuchender DROP versand_eingeschaltet_am');
        $this->addSql('ALTER TABLE postfach DROP anmeldung_abgelehnt_seit');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP versand_vermerkt_am');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP probelauf');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP verschickt_am');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP empfaenger');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP ist_freemail');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP verschickter_text');
        $this->addSql('ALTER TABLE automatische_bewerbung DROP verschickte_dokumente');
    }
}

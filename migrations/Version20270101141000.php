<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Merker an der automatischen Bewerbung, mit welcher prompt_version die Vorbereitung den geprüften Mailtext schrieb
 * (`mailtext_prompt_version`, #341, Entscheidung des PO vom 01.01.2027). Er ersetzt für die einmalige Neufassung die
 * prompt_version am Anschreiben, die nach „Überarbeiten“ die der Überarbeitung ist und auch nach „Rückgängig“ bleibt.
 *
 * Keine Vorbelegung des Bestands: Aus den Daten lässt sich nicht sicher ablesen, mit welcher prompt_version die
 * Vorbereitung einen bestehenden Text schrieb. Die prompt_version am Anschreiben ist die des letzten KI-Schritts: nach
 * „Überarbeiten“ die der Überarbeitung, nach „Neu entwerfen“ (prompts/anschreiben.md, schon Version 4) die des
 * Entwurfs, auch wenn der Jobsuchende danach den Text der Vorbereitung von Hand wieder einsetzt. Der Merker bleibt
 * darum für alle bestehenden Bewerbungen leer, und ihr Text gilt als alt (lieber einmal unnötig neu geschrieben als
 * ein alter Text an eine Firma).
 *
 * Mit der Version davor verträglich (Konzept § 4.10): nur eine neue, nullable Spalte, die die Version davor nicht kennt.
 * Nichts wird entfernt oder überschrieben; am Anschreiben ändert sich nichts.
 */
final class Version20270101141000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Merker für die prompt_version des Mailtexts an der automatischen Bewerbung (#341)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE automatische_bewerbung ADD mailtext_prompt_version INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE automatische_bewerbung DROP mailtext_prompt_version');
    }
}

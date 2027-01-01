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
 * Vorbelegung des Bestands: Hat das Anschreiben keine vorige Fassung, war sein letzter KI-Schritt ein Entwurf, und seine
 * prompt_version ist die des Texts der Vorbereitung, sofern das Anschreiben noch deren Text trägt (das prüft die
 * Neufassung über die Prüfsumme; sonst ist der Wert ohne Wirkung). Hat es eine vorige Fassung, ist die Version der
 * Vorbereitung nicht mehr bekannt: Der Merker bleibt leer, und der Text gilt als alt (lieber einmal unnötig neu
 * geschrieben als ein alter Text an eine Firma). Übernommene Texte und Bewerbungen ohne Prüfsumme bekommen keinen.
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
        $this->addSql(<<<'SQL'
            UPDATE automatische_bewerbung b SET mailtext_prompt_version = a.prompt_version
            FROM anschreiben a
            WHERE a.sichtung_id = b.sichtung_id
              AND b.mailtext_pruefsumme IS NOT NULL AND b.mailtext_uebernommen = false
              AND a.vorige_fassung IS NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE automatische_bewerbung DROP mailtext_prompt_version');
    }
}

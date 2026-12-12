<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Manuelle Anzeigen sind privat (#140, ADR 0007, E6; Konzept § 4.3, § 4.4, § 5): Die Anzeige bekommt „hinzugefügt
 * von“ und trägt ihre Angaben (Firma, Titel, Beschreibung) selbst, ein Ort aus einer manuellen Anzeige hängt an ihr.
 * `stelle.nicht_mehr_ausgeschrieben_seit` und `stelle.zuletzt_gesehen` richten sich nur noch nach den Anzeigen
 * anderer Quellen. `stelle.beschreibung_seit` merkt, seit wann die Stelle ihre Beschreibung hat.
 *
 * Altdaten: Alle bestehenden manuellen Anzeigen gehören dem ersten Admin-Konto (vom PO am 11.12.2026 entschieden,
 * Konzept § 4.3, § 8); gibt es keins, bleiben sie ohne und niemand sieht sie. Bei Stellen, die nur manuelle Anzeigen
 * haben, stammen Orte und Beschreibung sicher aus ihnen und werden privat. Bei Stellen, die auch Anzeigen anderer
 * Quellen haben, lässt sich bei Orten und Beschreibung nicht mehr feststellen, welche Angabe woher kam; dort bleiben
 * sie für alle. Firma und Titel kamen bis #140 von der ersten Anzeige: War das eine manuelle und gibt es inzwischen
 * eine Anzeige einer anderen Quelle, bekommt die Stelle Firma und Titel der ersten Anzeige einer anderen Quelle.
 */
final class Version20261212023914 extends AbstractMigration
{
    private const string NUR_MANUELLE_ANZEIGEN = "EXISTS (SELECT 1 FROM anzeige m WHERE m.stelle_id = %1\$s AND m.quelle = 'manuell')"
        ." AND NOT EXISTS (SELECT 1 FROM anzeige q WHERE q.stelle_id = %1\$s AND q.quelle <> 'manuell')";

    public function getDescription(): string
    {
        return 'anzeige.hinzugefuegt_von und eigene Angaben, stellen_ort.anzeige: manuelle Anzeigen privat (#140)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anzeige ADD firma TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE anzeige ADD titel TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE anzeige ADD beschreibung TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE anzeige ADD hinzugefuegt_von_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE anzeige ADD CONSTRAINT FK_6DAB91424F5F9023 FOREIGN KEY (hinzugefuegt_von_id) REFERENCES jobsuchender (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_6DAB91424F5F9023 ON anzeige (hinzugefuegt_von_id)');
        $this->addSql('ALTER TABLE stellen_ort ADD anzeige_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE stellen_ort ADD CONSTRAINT FK_CAFC9D0F3C015DC8 FOREIGN KEY (anzeige_id) REFERENCES anzeige (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_CAFC9D0F3C015DC8 ON stellen_ort (anzeige_id)');
        $this->addSql('ALTER TABLE stelle ADD beschreibung_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');

        // Bestehende manuelle Anzeigen: erstes Admin-Konto, Angaben aus den bestätigten Angaben in rohdaten (#92),
        // sonst Firma und Titel der Stelle
        $this->addSql(<<<'SQL'
            UPDATE anzeige a SET
                hinzugefuegt_von_id = (SELECT j.id FROM jobsuchender j WHERE j.ist_admin ORDER BY j.id LIMIT 1),
                firma = COALESCE(NULLIF(BTRIM(a.rohdaten->>'firma'), ''), s.firma),
                titel = COALESCE(NULLIF(BTRIM(a.rohdaten->>'titel'), ''), s.titel),
                beschreibung = NULLIF(BTRIM(a.rohdaten->>'beschreibung'), '')
            FROM stelle s
            WHERE s.id = a.stelle_id AND a.quelle = 'manuell'
            SQL);

        // Manuelle Anzeige zuerst, später eine Anzeige einer anderen Quelle: Firma und Titel der Stelle stammen noch
        // aus der manuellen Anzeige (bis #140 kamen sie von der ersten Anzeige) und wären für alle sichtbar. Sie
        // kommen jetzt von der ersten Anzeige einer anderen Quelle, wie es die Zuordnung seit #140 macht. Die
        // normalisierten Werte und der Fingerprint bleiben: Über ihn wurde die Anzeige der Stelle zugeordnet.
        // Die einzige andere Quelle bisher ist die BA; ihre Angaben stehen in rohdaten (Details vor Suche, wie in
        // BaNormalisierung). Fehlen sie dort, bleibt die Angabe der Stelle stehen.
        $this->addSql(<<<'SQL'
            UPDATE stelle s SET
                firma = COALESCE(
                    CASE WHEN BTRIM(q.rohdaten->'details'->>'firma') <> '' THEN q.rohdaten->'details'->>'firma' END,
                    CASE WHEN BTRIM(q.rohdaten->'suche'->>'firma') <> '' THEN q.rohdaten->'suche'->>'firma' END,
                    s.firma
                ),
                titel = COALESCE(
                    CASE WHEN BTRIM(q.rohdaten->'details'->>'stellenangebotsTitel') <> '' THEN q.rohdaten->'details'->>'stellenangebotsTitel' END,
                    CASE WHEN BTRIM(q.rohdaten->'suche'->>'stellenangebotsTitel') <> '' THEN q.rohdaten->'suche'->>'stellenangebotsTitel' END,
                    s.titel
                )
            FROM anzeige q
            WHERE q.id = (SELECT MIN(a.id) FROM anzeige a WHERE a.stelle_id = s.id AND a.quelle <> 'manuell')
                AND q.quelle = 'ba'
                AND (SELECT e.quelle FROM anzeige e WHERE e.stelle_id = s.id ORDER BY e.id LIMIT 1) = 'manuell'
            SQL);

        // Stellen nur mit manuellen Anzeigen: Orte und Beschreibung stammen aus ihnen und gelten nicht für alle.
        $this->addSql(\sprintf(
            "UPDATE stellen_ort o SET anzeige_id = (SELECT MIN(a.id) FROM anzeige a WHERE a.stelle_id = o.stelle_id AND a.quelle = 'manuell') WHERE %s",
            \sprintf(self::NUR_MANUELLE_ANZEIGEN, 'o.stelle_id'),
        ));
        $this->addSql(\sprintf('UPDATE stelle s SET beschreibung = NULL WHERE %s', \sprintf(self::NUR_MANUELLE_ANZEIGEN, 's.id')));

        // Die Beschreibungen, die jetzt noch an Stellen stehen, gelten als von Anfang an bekannt.
        $this->addSql('UPDATE stelle SET beschreibung_seit = erstmals_gesehen WHERE beschreibung IS NOT NULL');

        // „Zuletzt gesehen“ der Stelle zählt nur noch für Anzeigen anderer Quellen (90-Tage-Fenster der Zuordnung,
        // § 4.4 Punkt 2): Wo eine manuelle Anzeige es weitergezählt hat, zurück auf die zuletzt gesehene Anzeige
        // einer anderen Quelle. Stellen nur mit manuellen Anzeigen behalten ihren Wert.
        $this->addSql(<<<'SQL'
            UPDATE stelle s SET zuletzt_gesehen = q.zuletzt_gesehen
            FROM (SELECT a.stelle_id, MAX(a.zuletzt_gesehen) AS zuletzt_gesehen FROM anzeige a WHERE a.quelle <> 'manuell' GROUP BY a.stelle_id) q
            WHERE q.stelle_id = s.id
                AND q.zuletzt_gesehen < s.zuletzt_gesehen
                AND EXISTS (SELECT 1 FROM anzeige m WHERE m.stelle_id = s.id AND m.quelle = 'manuell')
            SQL);

        // Eine manuelle Anzeige hält die Stelle nur noch für ihren Jobsuchenden ausgeschrieben: Stellen ohne aktive
        // Anzeige einer anderen Quelle sind für alle anderen nicht mehr ausgeschrieben, seit die letzte verschwand,
        // und wenn es nie eine gab, von Anfang an.
        $this->addSql(<<<'SQL'
            UPDATE stelle s SET nicht_mehr_ausgeschrieben_seit = COALESCE(
                (SELECT MAX(a.verschwunden_seit) FROM anzeige a WHERE a.stelle_id = s.id AND a.quelle <> 'manuell'),
                s.erstmals_gesehen
            )
            WHERE s.nicht_mehr_ausgeschrieben_seit IS NULL
                AND EXISTS (SELECT 1 FROM anzeige m WHERE m.stelle_id = s.id AND m.quelle = 'manuell')
                AND NOT EXISTS (SELECT 1 FROM anzeige q WHERE q.stelle_id = s.id AND q.quelle <> 'manuell' AND q.verschwunden_seit IS NULL)
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Wie vor #140: Jede aktive Anzeige, auch eine manuelle, hält die Stelle für alle ausgeschrieben. Orte und
        // Beschreibung aus manuellen Anzeigen gehen dabei verloren (die Orte mit der Spalte), wem eine Anzeige gehört ebenso.
        // Firma, Titel und „zuletzt gesehen“ der Stellen bleiben, wie sie sind.
        $this->addSql("UPDATE stelle s SET nicht_mehr_ausgeschrieben_seit = NULL WHERE EXISTS (SELECT 1 FROM anzeige m WHERE m.stelle_id = s.id AND m.quelle = 'manuell' AND m.verschwunden_seit IS NULL)");
        $this->addSql('DELETE FROM stellen_ort WHERE anzeige_id IS NOT NULL');
        $this->addSql('ALTER TABLE anzeige DROP CONSTRAINT FK_6DAB91424F5F9023');
        $this->addSql('DROP INDEX IDX_6DAB91424F5F9023');
        $this->addSql('ALTER TABLE anzeige DROP firma');
        $this->addSql('ALTER TABLE anzeige DROP titel');
        $this->addSql('ALTER TABLE anzeige DROP beschreibung');
        $this->addSql('ALTER TABLE anzeige DROP hinzugefuegt_von_id');
        $this->addSql('ALTER TABLE stellen_ort DROP CONSTRAINT FK_CAFC9D0F3C015DC8');
        $this->addSql('DROP INDEX IDX_CAFC9D0F3C015DC8');
        $this->addSql('ALTER TABLE stellen_ort DROP anzeige_id');
        $this->addSql('ALTER TABLE stelle DROP beschreibung_seit');
    }
}

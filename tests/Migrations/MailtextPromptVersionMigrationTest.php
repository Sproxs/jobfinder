<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20270101141000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Merker an der automatischen Bewerbung, mit welcher prompt_version die Vorbereitung den geprüften Mailtext schrieb
 * (#341, Entscheidung des PO vom 01.01.2027). Spielt die Migration gegen die Tabellen `automatische_bewerbung` und
 * `anschreiben` im Zustand davor ab, in einem eigenen Schema innerhalb einer Transaktion, die am Ende zurückgerollt wird.
 */
final class MailtextPromptVersionMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_mailtext_prompt_version');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_mailtext_prompt_version');
        // Tabellen wie vor der Migration (nur die Spalten, die hier zählen)
        $this->verbindung->executeStatement('CREATE TABLE anschreiben (id INT NOT NULL, sichtung_id INT NOT NULL, text TEXT DEFAULT NULL, vorige_fassung TEXT DEFAULT NULL, prompt_version INT DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE automatische_bewerbung (id INT NOT NULL, sichtung_id INT NOT NULL, mailtext_pruefsumme VARCHAR(64) DEFAULT NULL, mailtext_uebernommen BOOLEAN DEFAULT false NOT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    /**
     * Die Migration belegt den Merker für den Bestand nicht vor: Aus den Daten lässt sich nicht sicher ablesen, mit
     * welcher prompt_version die Vorbereitung den Text schrieb. Jeder Bestandstext gilt damit als alt (lieber einmal
     * unnötig neu geschrieben als ein alter Text an eine Firma).
     */
    public function testBestehendeBewerbungenBekommenKeinenMerker(): void
    {
        $pruefsumme = str_repeat('a', 64);
        // Letzter KI-Schritt am Anschreiben war ein Entwurf
        $this->bewerbung(1, $pruefsumme, anschreibenVersion: 2);
        $this->bewerbung(2, $pruefsumme, anschreibenVersion: 3);
        // „Neu entwerfen“ (prompts/anschreiben.md, prompt_version 4) leert die vorige Fassung; speichert der
        // Jobsuchende danach den Text der Vorbereitung (Version 2 oder 3) von Hand wieder ein, bleibt die 4 am
        // Anschreiben stehen und die Prüfsumme passt wieder: Der Merker darf nicht 4 werden
        $this->bewerbung(3, $pruefsumme, anschreibenVersion: 4);
        // Überarbeitet (vorige Fassung): Die Version am Anschreiben ist die der Überarbeitung
        $this->bewerbung(4, $pruefsumme, anschreibenVersion: 3, vorigeFassung: true);
        $this->bewerbung(5, $pruefsumme, anschreibenVersion: 4, vorigeFassung: true);
        // Kein von der KI geschriebener Text
        $this->bewerbung(6, null, anschreibenVersion: 3);
        $this->bewerbung(7, $pruefsumme, anschreibenVersion: 2, uebernommen: true);
        $this->bewerbung(8, $pruefsumme, anschreibenVersion: null);
        $this->verbindung->insert('automatische_bewerbung', ['id' => 9, 'sichtung_id' => 109, 'mailtext_pruefsumme' => $pruefsumme]);

        $this->migrieren();

        self::assertSame(
            array_map(static fn (int $id): array => ['id' => $id, 'mailtext_prompt_version' => null], range(1, 9)),
            $this->verbindung->fetchAllAssociative('SELECT id, mailtext_prompt_version FROM automatische_bewerbung ORDER BY id'),
        );
        self::assertSame(['prompt_version' => 4], $this->verbindung->fetchAssociative('SELECT prompt_version FROM anschreiben WHERE id = 3'), 'am Anschreiben ändert sich nichts');
    }

    private function bewerbung(int $id, ?string $pruefsumme, ?int $anschreibenVersion, bool $vorigeFassung = false, bool $uebernommen = false): void
    {
        $this->verbindung->insert('anschreiben', ['id' => $id, 'sichtung_id' => 100 + $id, 'text' => 'verschluesselt', 'vorige_fassung' => $vorigeFassung ? 'verschluesselt-vorher' : null, 'prompt_version' => $anschreibenVersion]);
        $this->verbindung->insert('automatische_bewerbung', ['id' => $id, 'sichtung_id' => 100 + $id, 'mailtext_pruefsumme' => $pruefsumme, 'mailtext_uebernommen' => $uebernommen ? 'true' : 'false']);
    }

    private function migrieren(): void
    {
        $migration = new Version20270101141000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Service\Arbeitnow\ArbeitnowNormalisierung;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261229299000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Spielt die Migration aus #299 gegen eine Tabelle `anzeige` im Zustand davor ab (Entscheidung des PO vom 29.12.2026:
 * erkannte Bewerbungsadressen an der Anzeige speichern, mit Migration über den Bestand). In einem eigenen Schema
 * innerhalb einer Transaktion, die am Ende zurückgerollt wird.
 */
final class BewerbungsadressenMigrationTest extends KernelTestCase
{
    private const string SCHLUESSEL = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private Connection $verbindung;

    private mixed $schluesselVorher;

    protected function setUp(): void
    {
        $this->schluesselVorher = $_SERVER['LLM_KEY_SCHLUESSEL'] ?? null;
        $_SERVER['LLM_KEY_SCHLUESSEL'] = self::SCHLUESSEL;
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_bewerbungsadressen');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_bewerbungsadressen');
        // Nur die Spalten, die die Migration liest
        $this->verbindung->executeStatement('CREATE TABLE anzeige (id INT NOT NULL, quelle VARCHAR(50) NOT NULL, beschreibung TEXT DEFAULT NULL, rohdaten JSON NOT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        if (null === $this->schluesselVorher) {
            unset($_SERVER['LLM_KEY_SCHLUESSEL']);
        } else {
            $_SERVER['LLM_KEY_SCHLUESSEL'] = $this->schluesselVorher;
        }
        parent::tearDown();
    }

    public function testFuelltDenBestandVerschluesseltAusDemTextJederAnzeige(): void
    {
        $details = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/bewerbungsadresse/bewerben-1.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($details);
        $baText = $details['stellenangebotsBeschreibung'];
        self::assertIsString($baText);
        $suche = ['refnr' => '10000-1', 'referenznummer' => '10000-1', 'firma' => 'Beispiel GmbH', 'stellenangebotsTitel' => 'Entwickler'];
        $this->anzeige(1, 'ba', null, ['suche' => $suche, 'details' => $details]);
        // Eine bekannte BA-Anzeige ohne Details hat keinen Text.
        $this->anzeige(2, 'ba', null, ['suche' => $suche]);
        $manuell = "Wir suchen dich.\nBewerbung bitte an anna-firma@example.com";
        $this->anzeige(3, 'manuell', $manuell, []);
        $this->anzeige(4, 'linkedin', null, []);
        $arbeitnow = ['slug' => 'entwickler-1', 'company_name' => 'Beispiel GmbH', 'title' => 'Entwickler', 'remote' => true, 'location' => '', 'description' => '<p>Bewerbungen an jobs@example.com</p>'];
        $this->anzeige(5, 'arbeitnow', null, ['eintrag' => $arbeitnow]);
        // Unbrauchbare Rohdaten (ohne Referenznummer) brechen nichts ab.
        $this->anzeige(6, 'ba', null, ['suche' => ['firma' => 'X'], 'details' => ['stellenangebotsBeschreibung' => 'Bewerbung an a@example.com']]);

        $this->migrieren();

        $gespeichert = $this->gespeichert();
        self::assertSame([1, 3, 5], array_keys(array_filter($gespeichert, static fn (?string $wert): bool => null !== $wert)));
        foreach ($gespeichert as $wert) {
            self::assertStringNotContainsString('@', (string) $wert);
        }
        $ablage = new Bewerbungsadressenablage(new Bewerbungsadresssuche(), new ApiKeyVerschluesselung(self::SCHLUESSEL));
        self::assertEquals((new Bewerbungsadresssuche())->imText($baText), $ablage->lesen((string) $gespeichert[1], $baText));
        self::assertSame('anna-firma@example.com', $ablage->lesen((string) $gespeichert[3], $manuell)?->bewerbungsadresse()?->adresse);
        $arbeitnowText = (new ArbeitnowNormalisierung())->normalisieren($arbeitnow)->beschreibung;
        self::assertSame('jobs@example.com', $ablage->lesen((string) $gespeichert[5], (string) $arbeitnowText)?->bewerbungsadresse()?->adresse);
    }

    public function testOhneServerSchluesselNurDieSpalte(): void
    {
        $_SERVER['LLM_KEY_SCHLUESSEL'] = '';
        $this->anzeige(1, 'manuell', 'Bewerbung bitte an anna-firma@example.com', []);

        $this->migrieren();

        self::assertSame([1 => null], $this->gespeichert());
    }

    /**
     * @param array<mixed> $rohdaten
     */
    private function anzeige(int $id, string $quelle, ?string $beschreibung, array $rohdaten): void
    {
        $this->verbindung->insert('anzeige', ['id' => $id, 'quelle' => $quelle, 'beschreibung' => $beschreibung, 'rohdaten' => json_encode($rohdaten, \JSON_THROW_ON_ERROR)]);
    }

    /**
     * @return array<int, ?string>
     */
    private function gespeichert(): array
    {
        $werte = [];
        foreach ($this->verbindung->fetchAllAssociative('SELECT id, bewerbungsadressen FROM anzeige ORDER BY id') as $zeile) {
            self::assertIsInt($zeile['id']);
            self::assertTrue(null === $zeile['bewerbungsadressen'] || \is_string($zeile['bewerbungsadressen']));
            $werte[$zeile['id']] = $zeile['bewerbungsadressen'];
        }

        return $werte;
    }

    private function migrieren(): void
    {
        $migration = new Version20261229299000($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            /** @var array<string, string|int> $parameter */
            $parameter = $abfrage->getParameters();
            $this->verbindung->executeStatement($abfrage->getStatement(), $parameter);
        }
    }
}

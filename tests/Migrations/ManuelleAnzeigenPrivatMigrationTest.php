<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261212023914;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Spielt die Migration zu #140 gegen Tabellen im alten Zustand ab: in einem eigenen Schema innerhalb einer
 * Transaktion, die am Ende zurückgerollt wird; die Test-Datenbank bleibt unberührt.
 */
final class ManuelleAnzeigenPrivatMigrationTest extends KernelTestCase
{
    private Connection $verbindung;

    protected function setUp(): void
    {
        $this->verbindung = self::getContainer()->get(Connection::class);
        $this->verbindung->beginTransaction();
        $this->verbindung->executeStatement('CREATE SCHEMA migration_manuelle_anzeigen_privat');
        $this->verbindung->executeStatement('SET LOCAL search_path TO migration_manuelle_anzeigen_privat');
        // Die betroffenen Spalten wie vor der Migration
        $this->verbindung->executeStatement('CREATE TABLE jobsuchender (id INT NOT NULL, ist_admin BOOLEAN DEFAULT false NOT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE stelle (id INT NOT NULL, firma TEXT NOT NULL, titel TEXT NOT NULL, beschreibung TEXT DEFAULT NULL, erstmals_gesehen TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, zuletzt_gesehen TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, nicht_mehr_ausgeschrieben_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE anzeige (id INT NOT NULL, stelle_id INT NOT NULL, quelle VARCHAR(50) NOT NULL, rohdaten JSON NOT NULL, abgerufen_am TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, zuletzt_gesehen TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, verschwunden_seit TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->verbindung->executeStatement('CREATE TABLE stellen_ort (id INT NOT NULL, stelle_id INT NOT NULL, label VARCHAR(255) NOT NULL, plz VARCHAR(10) DEFAULT NULL, PRIMARY KEY (id))');
    }

    protected function tearDown(): void
    {
        $this->verbindung->rollBack();
        parent::tearDown();
    }

    public function testBestehendeManuelleAnzeigenGehoerenDemErstenAdminKonto(): void
    {
        $this->jobsuchender(1, false);
        $this->jobsuchender(2, true);
        $this->jobsuchender(3, true);
        $this->stelle(1);
        $this->anzeige(10, 1, 'manuell', ['firma' => 'Muster', 'titel' => 'PHP-Entwickler', 'orte' => ['München'], 'beschreibung' => 'Wir suchen dich.', 'url' => null]);
        $this->anzeige(11, 1, 'ba', ['suche' => ['refnr' => '10001-1']]);
        $this->anzeige(12, 1, 'manuell', ['firma' => ' ', 'beschreibung' => '']);

        $this->migrieren();

        self::assertSame([
            ['id' => 10, 'hinzugefuegt_von_id' => 2, 'firma' => 'Muster', 'titel' => 'PHP-Entwickler', 'beschreibung' => 'Wir suchen dich.'],
            ['id' => 11, 'hinzugefuegt_von_id' => null, 'firma' => null, 'titel' => null, 'beschreibung' => null],
            ['id' => 12, 'hinzugefuegt_von_id' => 2, 'firma' => 'Muster GmbH', 'titel' => 'PHP-Entwickler (m/w/d)', 'beschreibung' => null],
        ], $this->verbindung->fetchAllAssociative('SELECT id, hinzugefuegt_von_id, firma, titel, beschreibung FROM anzeige ORDER BY id'));
    }

    public function testOhneAdminKontoBleibenSieOhne(): void
    {
        $this->jobsuchender(1, false);
        $this->stelle(1);
        $this->anzeige(10, 1, 'manuell', ['firma' => 'Muster', 'titel' => 'PHP-Entwickler']);

        $this->migrieren();

        self::assertNull($this->verbindung->fetchOne('SELECT hinzugefuegt_von_id FROM anzeige WHERE id = 10'));
    }

    public function testOrteUndBeschreibungEinerStelleNurMitManuellenAnzeigenWerdenPrivat(): void
    {
        $this->jobsuchender(1, true);
        // Stelle 1: nur manuelle Anzeigen; Stelle 2: BA und manuell; Stelle 3: nur BA
        $this->stelle(1, 'Text der manuellen Anzeige');
        $this->anzeige(10, 1, 'manuell', []);
        $this->anzeige(11, 1, 'manuell', []);
        $this->ort(100, 1);
        $this->stelle(2, 'Text von irgendwo');
        $this->anzeige(20, 2, 'ba', []);
        $this->anzeige(21, 2, 'manuell', []);
        $this->ort(200, 2);
        $this->stelle(3, 'Text der BA');
        $this->anzeige(30, 3, 'ba', []);
        $this->ort(300, 3);

        $this->migrieren();

        self::assertSame(
            [['id' => 100, 'anzeige_id' => 10], ['id' => 200, 'anzeige_id' => null], ['id' => 300, 'anzeige_id' => null]],
            $this->verbindung->fetchAllAssociative('SELECT id, anzeige_id FROM stellen_ort ORDER BY id'),
        );
        self::assertSame(
            [['id' => 1, 'beschreibung' => null], ['id' => 2, 'beschreibung' => 'Text von irgendwo'], ['id' => 3, 'beschreibung' => 'Text der BA']],
            $this->verbindung->fetchAllAssociative('SELECT id, beschreibung FROM stelle ORDER BY id'),
        );
    }

    public function testOhneAktiveAnzeigeEinerAnderenQuelleIstDieStelleNichtMehrAusgeschrieben(): void
    {
        $this->jobsuchender(1, true);
        // 1: nur manuell; 2: BA verschwunden, manuell aktiv; 3: BA aktiv und manuell; 4: nur BA aktiv;
        // 5: schon markiert, bleibt beim alten Zeitpunkt
        $this->stelle(1);
        $this->anzeige(10, 1, 'manuell', []);
        $this->stelle(2);
        $this->anzeige(20, 2, 'ba', [], '2026-12-05 03:00:00');
        $this->anzeige(21, 2, 'ba', [], '2026-12-06 03:00:00');
        $this->anzeige(22, 2, 'manuell', []);
        $this->stelle(3);
        $this->anzeige(30, 3, 'ba', []);
        $this->anzeige(31, 3, 'manuell', []);
        $this->stelle(4);
        $this->anzeige(40, 4, 'ba', []);
        $this->stelle(5, null, '2026-12-01 03:00:00');
        $this->anzeige(50, 5, 'ba', [], '2026-12-01 03:00:00');

        $this->migrieren();

        self::assertSame([
            1 => '2026-11-30 08:00:00',
            2 => '2026-12-06 03:00:00',
            3 => null,
            4 => null,
            5 => '2026-12-01 03:00:00',
        ], $this->verbindung->fetchAllKeyValue('SELECT id, nicht_mehr_ausgeschrieben_seit FROM stelle ORDER BY id'));
    }

    public function testKamDieManuelleAnzeigeZuerstKommenFirmaUndTitelDerStelleVonDerErstenAnzeigeEinerAnderenQuelle(): void
    {
        $this->jobsuchender(1, true);
        // 1: manuell zuerst, dann BA (Details überschreiben die Suche), dann eine zweite BA-Anzeige
        $this->stelle(1, firma: 'Muster', titel: 'PHP-Entwickler');
        $this->anzeige(10, 1, 'manuell', ['firma' => 'Muster', 'titel' => 'PHP-Entwickler']);
        $this->anzeige(11, 1, 'ba', ['suche' => ['firma' => 'Muster GmbH', 'stellenangebotsTitel' => 'PHP-Entwickler (m/w/d)'], 'details' => ['firma' => 'Muster GmbH & Co. KG']]);
        $this->anzeige(12, 1, 'ba', ['suche' => ['firma' => 'Muster AG', 'stellenangebotsTitel' => 'PHP-Entwickler*in']]);
        // 2: BA zuerst, dann manuell: Firma und Titel stammen schon von der BA
        $this->stelle(2, firma: 'Beispiel GmbH', titel: 'Entwickler (m/w/d)');
        $this->anzeige(20, 2, 'ba', ['suche' => ['firma' => 'Beispiel', 'stellenangebotsTitel' => 'Entwickler']]);
        $this->anzeige(21, 2, 'manuell', ['firma' => 'Beispiel', 'titel' => 'Entwickler']);
        // 3: nur manuell: bleibt, der Fingerprint braucht Firma und Titel
        $this->stelle(3, firma: 'Privat', titel: 'Geheim');
        $this->anzeige(30, 3, 'manuell', ['firma' => 'Privat', 'titel' => 'Geheim']);
        // 4: manuell zuerst, die BA-Anzeige trägt die Angaben nicht (kommt nicht vor): bleibt
        $this->stelle(4, firma: 'Rest', titel: 'Rest-Titel');
        $this->anzeige(40, 4, 'manuell', []);
        $this->anzeige(41, 4, 'ba', ['suche' => ['firma' => ' ']]);

        $this->migrieren();

        self::assertSame([
            ['id' => 1, 'firma' => 'Muster GmbH & Co. KG', 'titel' => 'PHP-Entwickler (m/w/d)'],
            ['id' => 2, 'firma' => 'Beispiel GmbH', 'titel' => 'Entwickler (m/w/d)'],
            ['id' => 3, 'firma' => 'Privat', 'titel' => 'Geheim'],
            ['id' => 4, 'firma' => 'Rest', 'titel' => 'Rest-Titel'],
        ], $this->verbindung->fetchAllAssociative('SELECT id, firma, titel FROM stelle ORDER BY id'));
        self::assertSame(
            ['firma' => 'Muster', 'titel' => 'PHP-Entwickler'],
            $this->verbindung->fetchAssociative('SELECT firma, titel FROM anzeige WHERE id = 10'),
            'die manuelle Anzeige behält ihre Angaben',
        );
    }

    public function testZuletztGesehenDerStelleZaehltNurNochAnzeigenAndererQuellen(): void
    {
        $this->jobsuchender(1, true);
        // 1: BA zuletzt am 01.12., danach eine manuelle Anzeige; 2: nur manuell; 3: nur BA
        $this->stelle(1, zuletztGesehen: '2026-12-10 08:00:00');
        $this->anzeige(10, 1, 'ba', [], zuletztGesehen: '2026-11-30 08:00:00');
        $this->anzeige(11, 1, 'ba', [], zuletztGesehen: '2026-12-01 08:00:00');
        $this->anzeige(12, 1, 'manuell', [], zuletztGesehen: '2026-12-10 08:00:00');
        $this->stelle(2, zuletztGesehen: '2026-12-10 08:00:00');
        $this->anzeige(20, 2, 'manuell', [], zuletztGesehen: '2026-12-10 08:00:00');
        $this->stelle(3, zuletztGesehen: '2026-12-10 08:00:00');
        $this->anzeige(30, 3, 'ba', [], zuletztGesehen: '2026-12-10 08:00:00');

        $this->migrieren();

        self::assertSame([
            1 => '2026-12-01 08:00:00',
            2 => '2026-12-10 08:00:00',
            3 => '2026-12-10 08:00:00',
        ], $this->verbindung->fetchAllKeyValue('SELECT id, zuletzt_gesehen FROM stelle ORDER BY id'));
    }

    public function testEineVorhandeneBeschreibungGiltAlsVonAnfangAnBekannt(): void
    {
        $this->jobsuchender(1, true);
        $this->stelle(1, 'Text der BA');
        $this->anzeige(10, 1, 'ba', []);
        $this->stelle(2);
        $this->anzeige(20, 2, 'ba', []);
        $this->stelle(3, 'Text der manuellen Anzeige');
        $this->anzeige(30, 3, 'manuell', []);

        $this->migrieren();

        self::assertSame(
            [1 => '2026-11-30 08:00:00', 2 => null, 3 => null],
            $this->verbindung->fetchAllKeyValue('SELECT id, beschreibung_seit FROM stelle ORDER BY id'),
        );
    }

    public function testOrteNurAusDerManuellenAnzeigeWerdenAuchNebenAnzeigenAndererQuellenPrivat(): void
    {
        $this->jobsuchender(1, true);
        $this->stelle(1);
        $this->anzeige(10, 1, 'ba', [
            'suche' => ['stellenlokationen' => [['adresse' => ['ort' => 'München', 'plz' => '80331']]]],
            'details' => ['stellenlokationen' => [['adresse' => ['ort' => 'München', 'plz' => '80331']], ['adresse' => ['ort' => 'Augsburg']]]],
        ]);
        $this->anzeige(11, 1, 'manuell', ['orte' => ['82377  Penzberg', 'münchen', 'Bad Tölz', '86150 Augsburg']]);
        $this->anzeige(12, 1, 'manuell', ['orte' => ['Bad Tölz', 'Weilheim']]);
        // Nur in der manuellen Anzeige: privat, an der ersten manuellen Anzeige, die den Ort nennt
        $this->ort(100, 1, 'Penzberg', '82377');
        $this->ort(101, 1, 'Bad Tölz');
        $this->ort(102, 1, 'Weilheim');
        // Auch in der BA-Anzeige (Suche oder Details, PLZ fehlt auf einer Seite): bleibt für alle
        $this->ort(103, 1, 'München', '80331');
        $this->ort(104, 1, 'Augsburg');
        // In keiner manuellen Anzeige (aus einer früheren Antwort der BA): bleibt für alle
        $this->ort(105, 1, 'Rosenheim');
        // Gleiches Label, andere PLZ als in der manuellen Anzeige: nicht derselbe Ort, bleibt für alle
        $this->ort(106, 1, 'Penzberg', '99999');
        // Stelle 2: neben der manuellen eine Anzeige einer Quelle, deren rohdaten die Migration nicht kennt: bleibt
        $this->stelle(2);
        $this->anzeige(20, 2, 'arbeitnow', ['location' => 'Berlin']);
        $this->anzeige(21, 2, 'manuell', ['orte' => ['Hamburg']]);
        $this->ort(200, 2, 'Hamburg');
        // Stelle 3: rohdaten ohne brauchbare Orte
        $this->stelle(3);
        $this->anzeige(30, 3, 'ba', ['suche' => ['stellenlokationen' => 'kaputt']]);
        $this->anzeige(31, 3, 'manuell', ['orte' => 'Köln']);
        $this->ort(300, 3, 'Köln');

        $this->migrieren();

        self::assertSame(
            [100 => 11, 101 => 11, 102 => 12, 103 => null, 104 => null, 105 => null, 106 => null, 200 => null, 300 => null],
            $this->verbindung->fetchAllKeyValue('SELECT id, anzeige_id FROM stellen_ort ORDER BY id'),
        );
    }

    public function testEineBeschreibungAusDerManuellenAnzeigeWirdAuchNebenAnzeigenAndererQuellenPrivat(): void
    {
        $this->jobsuchender(1, true);
        // 1: Beschreibung stammt aus der manuellen Anzeige, die BA hat eine andere: Die Stelle bekommt die der
        // ersten BA-Anzeige, die eine hat (Details vor Suche); für den Ersteller bleibt seine die bekannte.
        $this->stelle(1, 'Text der manuellen Anzeige');
        $this->anzeige(10, 1, 'manuell', ['beschreibung' => 'Text der manuellen Anzeige'], abgerufenAm: '2026-12-01 09:00:00');
        $this->anzeige(11, 1, 'ba', ['suche' => ['stellenangebotsBeschreibung' => ' ']]);
        $this->anzeige(12, 1, 'ba', ['suche' => ['stellenangebotsBeschreibung' => 'Kurztext der BA'], 'details' => ['stellenangebotsBeschreibung' => 'Text der BA']]);
        $this->anzeige(13, 1, 'manuell', ['beschreibung' => 'Zweiter Text'], abgerufenAm: '2026-12-03 10:00:00');
        // 2: Beschreibung stammt aus der manuellen Anzeige, die BA hat keine: Die Stelle hat für alle keine mehr
        $this->stelle(2, 'Text der manuellen Anzeige');
        $this->anzeige(20, 2, 'ba', ['suche' => []]);
        $this->anzeige(21, 2, 'manuell', ['beschreibung' => ' Text der manuellen Anzeige ']);
        // 3: Die BA nennt denselben Text: gilt für alle
        $this->stelle(3, 'Gleicher Text');
        $this->anzeige(30, 3, 'manuell', ['beschreibung' => 'Gleicher Text']);
        $this->anzeige(31, 3, 'ba', ['details' => ['stellenangebotsBeschreibung' => 'Gleicher Text']]);
        // 4: Beschreibung der Stelle ist nicht die der manuellen Anzeige: stammt aus der BA, bleibt
        $this->stelle(4, 'Text der BA');
        $this->anzeige(40, 4, 'ba', ['suche' => []]);
        $this->anzeige(41, 4, 'manuell', ['beschreibung' => 'Text der manuellen Anzeige']);
        // 5: Quelle, deren rohdaten die Migration nicht kennt: bleibt
        $this->stelle(5, 'Text der manuellen Anzeige');
        $this->anzeige(50, 5, 'arbeitnow', []);
        $this->anzeige(51, 5, 'manuell', ['beschreibung' => 'Text der manuellen Anzeige']);

        $this->migrieren();

        self::assertSame([
            ['id' => 1, 'beschreibung' => 'Text der BA', 'beschreibung_seit' => '2026-12-03 10:00:01'],
            ['id' => 2, 'beschreibung' => null, 'beschreibung_seit' => null],
            ['id' => 3, 'beschreibung' => 'Gleicher Text', 'beschreibung_seit' => '2026-11-30 08:00:00'],
            ['id' => 4, 'beschreibung' => 'Text der BA', 'beschreibung_seit' => '2026-11-30 08:00:00'],
            ['id' => 5, 'beschreibung' => 'Text der manuellen Anzeige', 'beschreibung_seit' => '2026-11-30 08:00:00'],
        ], $this->verbindung->fetchAllAssociative('SELECT id, beschreibung, beschreibung_seit FROM stelle ORDER BY id'));
        self::assertSame(
            [10 => 'Text der manuellen Anzeige', 13 => 'Zweiter Text', 21 => 'Text der manuellen Anzeige'],
            $this->verbindung->fetchAllKeyValue('SELECT id, beschreibung FROM anzeige WHERE id IN (10, 13, 21) ORDER BY id'),
            'die manuellen Anzeigen behalten ihre Beschreibung',
        );
    }

    private function jobsuchender(int $id, bool $istAdmin): void
    {
        $this->verbindung->insert('jobsuchender', ['id' => $id, 'ist_admin' => $istAdmin ? 'true' : 'false']);
    }

    private function stelle(int $id, ?string $beschreibung = null, ?string $nichtMehrAusgeschriebenSeit = null, string $firma = 'Muster GmbH', string $titel = 'PHP-Entwickler (m/w/d)', string $zuletztGesehen = '2026-11-30 08:00:00'): void
    {
        $this->verbindung->insert('stelle', [
            'id' => $id,
            'firma' => $firma,
            'titel' => $titel,
            'beschreibung' => $beschreibung,
            'erstmals_gesehen' => '2026-11-30 08:00:00',
            'zuletzt_gesehen' => $zuletztGesehen,
            'nicht_mehr_ausgeschrieben_seit' => $nichtMehrAusgeschriebenSeit,
        ]);
    }

    /**
     * @param array<mixed> $rohdaten
     */
    private function anzeige(int $id, int $stelleId, string $quelle, array $rohdaten, ?string $verschwundenSeit = null, string $zuletztGesehen = '2026-11-30 08:00:00', string $abgerufenAm = '2026-11-30 08:00:00'): void
    {
        $this->verbindung->insert('anzeige', [
            'id' => $id,
            'stelle_id' => $stelleId,
            'quelle' => $quelle,
            'rohdaten' => json_encode($rohdaten, \JSON_THROW_ON_ERROR),
            'abgerufen_am' => $abgerufenAm,
            'zuletzt_gesehen' => $zuletztGesehen,
            'verschwunden_seit' => $verschwundenSeit,
        ]);
    }

    private function ort(int $id, int $stelleId, string $label = 'München', ?string $plz = null): void
    {
        $this->verbindung->insert('stellen_ort', ['id' => $id, 'stelle_id' => $stelleId, 'label' => $label, 'plz' => $plz]);
    }

    private function migrieren(): void
    {
        $migration = new Version20261212023914($this->verbindung, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $abfrage) {
            self::assertSame([], $abfrage->getParameters());
            $this->verbindung->executeStatement($abfrage->getStatement());
        }
    }
}

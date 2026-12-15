<?php

declare(strict_types=1);

namespace App\Tests\Service\Dokument;

use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Service\Dokument\DokumentAbgelehnt;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Dokument\DokumentNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Dokumentenablage (#211, Konzept § 4.11): Hochladen mit Prüfung von Typ und Grenzen, Verschlüsselung, Zugriff nur
 * durch den Besitzer.
 */
final class DokumentenablageTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\nGeheimer Zeugnistext\n%%EOF\n";
    private const string PNG = "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR";

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-15 10:00:00'));
    }

    public function testSpeichertInhaltNameUndDateinameNurVerschluesselt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $id = $this->ablage()->hochladen($anna, self::PDF, 'Arbeitszeugnis Muster.pdf', DokumentArt::Zeugnis, 'Zeugnis Muster GmbH', true);

        $roh = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT inhalt, name, dateiname, mime_typ, groesse, art, standard FROM dokument WHERE id = :id', ['id' => $id]);
        self::assertIsArray($roh);
        $inhalt = \is_resource($roh['inhalt']) ? stream_get_contents($roh['inhalt']) : $roh['inhalt'];
        self::assertIsString($inhalt);
        self::assertNotSame(self::PDF, $inhalt, 'Rohwert ist nicht der Dateiinhalt');
        self::assertStringNotContainsString('Geheimer Zeugnistext', $inhalt);
        self::assertStringNotContainsString('%PDF', $inhalt);
        self::assertIsString($roh['name']);
        self::assertStringNotContainsString('Muster', $roh['name']);
        self::assertIsString($roh['dateiname']);
        self::assertStringNotContainsString('Muster', $roh['dateiname']);
        self::assertSame('application/pdf', $roh['mime_typ']);
        self::assertSame(\strlen(self::PDF), $roh['groesse']);
        self::assertSame('zeugnis', $roh['art']);
        self::assertTrue($roh['standard']);

        $datei = $this->ablage()->datei($anna, $id);
        self::assertNotNull($datei);
        self::assertSame(self::PDF, $datei->inhalt);
        self::assertSame('Arbeitszeugnis Muster.pdf', $datei->dateiname);
        self::assertSame('application/pdf', $datei->mimeTyp);
    }

    public function testListeZeigtDieEigenenDokumenteEntschluesselt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->ablage()->hochladen($anna, self::PDF, 'cv.pdf', DokumentArt::Lebenslauf, 'Lebenslauf 2026', true);
        $this->ablage()->hochladen($anna, self::PNG, 'scan.png', DokumentArt::Sonstiges, '', false);
        $this->ablage()->hochladen($bert, self::PDF, 'bert.pdf', DokumentArt::Zeugnis, 'Berts Zeugnis', false);

        $liste = $this->ablage()->liste($anna);

        self::assertCount(2, $liste);
        self::assertSame(['Lebenslauf 2026', 'scan'], array_map(static fn ($eintrag): ?string => $eintrag->name, $liste), 'ohne Titel gilt der Dateiname ohne Endung');
        self::assertSame([DokumentArt::Lebenslauf, DokumentArt::Sonstiges], array_map(static fn ($eintrag): DokumentArt => $eintrag->art, $liste));
        self::assertSame([true, false], array_map(static fn ($eintrag): bool => $eintrag->standard, $liste));
        self::assertSame(['image/png'], array_values(array_filter(array_map(static fn ($eintrag): string => $eintrag->mimeTyp, $liste), static fn (string $typ): bool => 'image/png' === $typ)));
        self::assertSame(\strlen(self::PDF) + \strlen(self::PNG), $this->ablage()->belegt($anna));
    }

    public function testLehntAndereTypenAbAuchMitPassenderEndung(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        try {
            $this->ablage()->hochladen($anna, "PK\x03\x04Word-Dokument", 'zeugnis.pdf', DokumentArt::Zeugnis, '', false);
            self::fail('Ein Word-Dokument mit Endung .pdf darf nicht angenommen werden.');
        } catch (DokumentAbgelehnt $e) {
            self::assertStringContainsString('PDF, JPG oder PNG', $e->getMessage());
        }

        self::assertSame([], $this->ablage()->liste($anna));
    }

    public function testLehntEineDateiUeber10MbAb(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        try {
            $this->ablage()->hochladen($anna, self::pdfMitGroesse(Dokumentenablage::MAX_DATEI + 1), 'gross.pdf', DokumentArt::Sonstiges, '', false);
            self::fail('Eine Datei über 10 MB darf nicht angenommen werden.');
        } catch (DokumentAbgelehnt $e) {
            self::assertStringContainsString('höchstens 10,0 MB je Datei', $e->getMessage());
            self::assertStringContainsString('0 B von 50,0 MB belegt', $e->getMessage());
            self::assertStringContainsString('noch frei: 50,0 MB', $e->getMessage());
        }

        self::assertSame(0, $this->ablage()->belegt($anna));
        $this->ablage()->hochladen($anna, self::pdfMitGroesse(Dokumentenablage::MAX_DATEI), 'genau.pdf', DokumentArt::Sonstiges, '', false);
        self::assertSame(Dokumentenablage::MAX_DATEI, $this->ablage()->belegt($anna));
    }

    public function testZuGrosseDateiNenntDenBelegtenPlatz(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->ablage()->hochladen($anna, self::pdfMitGroesse(3 * 1024 * 1024), 'drei.pdf', DokumentArt::Sonstiges, '', false);

        try {
            $this->ablage()->hochladen($anna, self::pdfMitGroesse(Dokumentenablage::MAX_DATEI + 1), 'gross.pdf', DokumentArt::Sonstiges, '', false);
            self::fail('Eine Datei über 10 MB darf nicht angenommen werden.');
        } catch (DokumentAbgelehnt $e) {
            self::assertStringContainsString('3,0 MB von 50,0 MB belegt', $e->getMessage());
            self::assertStringContainsString('noch frei: 47,0 MB', $e->getMessage());
        }
    }

    public function testMeldungZuGrossOhneBekannteGroesseNenntGrenzeUndBelegtenPlatz(): void
    {
        self::assertSame(
            'Die Datei ist zu groß. Erlaubt sind höchstens 10,0 MB je Datei; 3,0 MB von 50,0 MB belegt, noch frei: 47,0 MB.',
            Dokumentenablage::meldungZuGross(3 * 1024 * 1024),
        );
        self::assertSame(
            'Die Datei ist zu groß (12,0 MB). Erlaubt sind höchstens 10,0 MB je Datei; 50,0 MB von 50,0 MB belegt, noch frei: 0 B.',
            Dokumentenablage::meldungZuGross(Dokumentenablage::MAX_KONTO, 12 * 1024 * 1024),
        );
    }

    public function testLehntAbWennDasKontoUeber50MbKaeme(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        // 45 MB belegt, ohne 45 MB zu verschlüsseln: nur die Größe zählt.
        $this->belegtSetzen($anna, 45 * 1024 * 1024);

        try {
            $this->ablage()->hochladen($anna, self::pdfMitGroesse(5 * 1024 * 1024 + 1), 'zu-viel.pdf', DokumentArt::Sonstiges, '', false);
            self::fail('Über 50 MB je Konto darf nichts angenommen werden.');
        } catch (DokumentAbgelehnt $e) {
            self::assertStringContainsString('50,0 MB', $e->getMessage());
            self::assertStringContainsString('45,0 MB belegt', $e->getMessage());
            self::assertStringContainsString('noch frei: 5,0 MB', $e->getMessage());
        }
        self::assertSame(45 * 1024 * 1024, $this->ablage()->belegt($anna));

        // Genau bis zur Grenze geht es, und die Grenze gilt je Konto.
        $this->ablage()->hochladen($anna, self::pdfMitGroesse(5 * 1024 * 1024), 'passt.pdf', DokumentArt::Sonstiges, '', false);
        self::assertSame(Dokumentenablage::MAX_KONTO, $this->ablage()->belegt($anna));
        $this->ablage()->hochladen($bert, self::PDF, 'bert.pdf', DokumentArt::Sonstiges, '', false);
        self::assertSame(\strlen(self::PDF), $this->ablage()->belegt($bert));
    }

    public function testOhneServerSchluesselWirdNichtsGespeichert(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        self::assertFalse($this->ablage()->istEingerichtet());
        try {
            $this->ablage()->hochladen($anna, self::PDF, 'cv.pdf', DokumentArt::Lebenslauf, '', false);
            self::fail('Ohne Server-Schlüssel darf nichts gespeichert werden.');
        } catch (ServerSchluesselFehlt) {
        }

        self::assertEquals(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM dokument'));
    }

    public function testNichtEntschluesselbaresDokumentStehtOhneNamenInDerListeUndLaesstSichLoeschen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $id = $this->ablage()->hochladen($anna, self::PDF, 'cv.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', false);
        self::ensureKernelShutdown();
        self::bootKernel();
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(base64_encode(str_repeat('z', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES))));
        $anna = $this->neuLaden($anna);

        $liste = $this->ablage()->liste($anna);
        self::assertCount(1, $liste);
        self::assertFalse($liste[0]->istEntschluesselbar());
        self::assertNull($liste[0]->name);
        self::assertSame(DokumentArt::Lebenslauf, $liste[0]->art);

        try {
            $this->ablage()->datei($anna, $id);
            self::fail('Ein nicht entschlüsselbares Dokument darf keinen Inhalt liefern.');
        } catch (DokumentNichtEntschluesselbar) {
        }

        self::assertTrue($this->ablage()->loeschen($anna, $id));
        self::assertSame([], $this->ablage()->liste($anna));
    }

    public function testFremdeDokumenteGibtEsFuerAndereNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $id = $this->ablage()->hochladen($anna, self::PDF, 'cv.pdf', DokumentArt::Lebenslauf, '', false);

        self::assertNull($this->ablage()->eintrag($bert, $id));
        self::assertNull($this->ablage()->datei($bert, $id));
        self::assertFalse($this->ablage()->loeschen($bert, $id));
        self::assertNotNull($this->ablage()->eintrag($anna, $id));
        self::assertTrue($this->ablage()->loeschen($anna, $id));
        self::assertNull($this->ablage()->eintrag($anna, $id));
        self::assertFalse($this->ablage()->loeschen($anna, $id));
    }

    public function testDateinameOhnePfadUndSteuerzeichen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $id = $this->ablage()->hochladen($anna, self::PDF, "C:\\Users\\x/../Zeug\x00nis\n.pdf", DokumentArt::Zeugnis, "  Titel\nmit Umbruch  ", false);

        $eintrag = $this->ablage()->eintrag($anna, $id);
        self::assertNotNull($eintrag);
        self::assertSame('Zeugnis.pdf', $eintrag->dateiname);
        self::assertSame('Titel mit Umbruch', $eintrag->name);
    }

    private function ablage(): Dokumentenablage
    {
        return self::getContainer()->get(Dokumentenablage::class);
    }

    private function neuLaden(Jobsuchender $jobsuchender): Jobsuchender
    {
        $geladen = self::getContainer()->get(EntityManagerInterface::class)->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($geladen);

        return $geladen;
    }

    /**
     * Ein Dokument mit dieser Größe direkt in die Tabelle, ohne den Inhalt wirklich zu speichern.
     */
    private function belegtSetzen(Jobsuchender $jobsuchender, int $groesse): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO dokument (jobsuchender_id, art, name, dateiname, mime_typ, groesse, inhalt, standard, hochgeladen_am) VALUES (:id, 'sonstiges', 'x', 'x', 'application/pdf', :groesse, '\\x00', false, '2026-12-01 10:00:00')",
            ['id' => $jobsuchender->getId(), 'groesse' => $groesse],
        );
    }

    private static function pdfMitGroesse(int $groesse): string
    {
        return str_pad("%PDF-1.4\n", $groesse, 'x');
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use PHPUnit\Framework\TestCase;

/**
 * Ergebnis des Abrufs der Originalanzeige an der Anzeige (#300, Konzept § 5): verschlüsselt wie die im Anzeigentext
 * erkannten Adressen (#299), mit dem Zeitpunkt des Abrufs, und nur aus Anzeigen, die der Jobsuchende sehen darf.
 */
final class OriginalanzeigenablageTest extends TestCase
{
    private const string SCHLUESSEL = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    public function testSpeichertVerschluesseltMitZeitpunkt(): void
    {
        $ablage = self::ablage();
        $anzeige = self::baAnzeige();
        $am = new \DateTimeImmutable('2026-12-29 10:00:00');
        $adressen = (new Bewerbungsadresssuche())->imText('Bitte senden Sie Ihre Bewerbung an jobs@firma.example.')->ausOriginalanzeige('https://karriere.firma.example/jobs/1');

        $ablage->speichern($anzeige, new Originalanzeige('https://karriere.firma.example/jobs/1', $am, Abrufergebnis::Gelesen, $adressen));

        self::assertEquals($am, $anzeige->getOriginalanzeigeAbgerufenAm());
        $gespeichert = (string) $anzeige->getOriginalanzeige();
        self::assertStringNotContainsString('firma.example', $gespeichert);
        $gelesen = $ablage->lesen($anzeige);
        self::assertNotNull($gelesen);
        self::assertSame('https://karriere.firma.example/jobs/1', $gelesen->link);
        self::assertSame(Abrufergebnis::Gelesen, $gelesen->ergebnis);
        self::assertEquals($am, $gelesen->abgerufenAm);
        self::assertEquals($adressen, $gelesen->adressen);
        self::assertSame(Fundort::Originalanzeige, $gelesen->adressen->bewerbungsadresse()?->fundort);
        self::assertSame('https://karriere.firma.example/jobs/1', $gelesen->adressen->bewerbungslink);
    }

    public function testDieAnsichtNimmtNurAnzeigenDieDerJobsuchendeSehenDarf(): void
    {
        $ablage = self::ablage();
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable('2026-12-01'));
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable('2026-12-01'));
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29'));
        $privat = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-ben', new \DateTimeImmutable('2026-12-29'), $ben);
        $privat->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', null);
        $ablage->speichern($privat, new Originalanzeige('https://karriere.firma.example/jobs/1', new \DateTimeImmutable('2026-12-29'), Abrufergebnis::Fehlgeschlagen, new Adressergebnis([], false)));

        self::assertNull($ablage->fuerAnsicht($stelle->fuer($anna)));
        self::assertSame(Abrufergebnis::Fehlgeschlagen, $ablage->fuerAnsicht($stelle->fuer($ben))?->ergebnis);
        self::assertTrue($ablage->istAbgerufen($stelle->fuer($ben)));
        self::assertFalse($ablage->istAbgerufen($stelle->fuer($anna)));
    }

    public function testNichtEntschluesselbarIstAbgerufenAberOhneErgebnis(): void
    {
        $anzeige = self::baAnzeige();
        self::ablage()->speichern($anzeige, new Originalanzeige('https://karriere.firma.example/jobs/1', new \DateTimeImmutable('2026-12-29'), Abrufergebnis::RobotsVerboten, new Adressergebnis([], false)));

        $andere = new Originalanzeigenablage(new ApiKeyVerschluesselung(base64_encode(str_repeat('x', 32))));

        self::assertNull($andere->lesen($anzeige));
        // Abgerufen ist sie trotzdem: Sie wird nicht noch einmal abgerufen.
        self::assertTrue($andere->istAbgerufen($anzeige->getStelle()->fuerAlle()));
    }

    private static function ablage(): Originalanzeigenablage
    {
        return new Originalanzeigenablage(new ApiKeyVerschluesselung(self::SCHLUESSEL));
    }

    private static function baAnzeige(): Anzeige
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29'));

        return new Anzeige($stelle, 'ba', '10000-1', new \DateTimeImmutable('2026-12-29'));
    }
}

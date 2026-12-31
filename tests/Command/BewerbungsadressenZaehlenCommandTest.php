<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Bewerbungsadresse\Webseitensuche;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\Webseitenfund;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:bewerbungsadressen:zaehlen` (#299): zählt über den Bestand, wie viele Treffer eine Bewerbungsadresse haben,
 * ohne Adressen auszugeben; seit #300 getrennt nach Anzeigentext und Originalanzeige der Firma.
 */
final class BewerbungsadressenZaehlenCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-28 12:00:00';

    public function testZaehltJeStandOhneAdressenAuszugeben(): void
    {
        self::bootKernel();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->sichtung($anna, 'Bewerbung bitte an bewerbung@example.com');
        $this->sichtung($anna, 'Bewerbung bitte an muster.jobs@gmx.de');
        $this->sichtung($anna, 'Bei Fragen: team@example.com');
        $this->sichtung($anna, "Muster GmbH\nkontakt@example.com");
        $this->sichtung($anna, 'Bewerbungen ausschließlich über unser Bewerberportal.');
        $this->sichtung($anna, null);
        $geaendert = $this->sichtung($anna, null);
        $geaendert->bewerbungsadresseSetzen('verschluesselt', new \DateTimeImmutable(self::JETZT));
        $entfernt = $this->sichtung($anna, 'Bewerbung bitte an jobs@example.com');
        $entfernt->bewerbungsadresseSetzen(null, new \DateTimeImmutable(self::JETZT));
        // Keine Treffer: zählen nicht
        $this->sichtung($anna, 'Bewerbung bitte an anders@example.com', treffer: false);
        $this->em()->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:bewerbungsadressen:zaehlen'));
        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        $ausgabe = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringNotContainsString('@', $ausgabe);
        self::assertStringContainsString('Bewerbungsadresse erkannt 3 38 %', $ausgabe);
        self::assertStringContainsString('davon Freemail 1 13 %', $ausgabe);
        self::assertStringContainsString('Portal oder ein Formular 1 13 %', $ausgabe);
        self::assertStringContainsString('(etwa Rückfragen oder Datenschutz) 1 13 %', $ausgabe);
        self::assertStringContainsString('zum Bewerben gedacht sind 1 13 %', $ausgabe);
        self::assertStringContainsString('Keine Mailadresse im Anzeigentext 2 25 %', $ausgabe);
        self::assertStringContainsString('keine eindeutig 0 0 %', $ausgabe);
        self::assertStringContainsString('Treffer gesamt 8', $ausgabe);
        self::assertStringContainsString('geändert oder eingetragen 1', $ausgabe);
        self::assertStringContainsString('Bewerbungsadresse entfernt 1', $ausgabe);
    }

    public function testZaehltFundeGetrenntNachTextUndOriginalanzeige(): void
    {
        self::bootKernel();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $suche = new Bewerbungsadresssuche();
        // Adresse im Text, nicht abgerufen
        $this->sichtung($anna, 'Bewerbung bitte an bewerbung@example.com');
        // Adresse nur in der Originalanzeige
        $this->sichtung($anna, 'Wir freuen uns auf dich.', $suche->imText('Bitte senden Sie Ihre Bewerbung an jobs@example.com.')->ausOriginalanzeige(null));
        // Freemail-Adresse nur in der Originalanzeige
        $this->sichtung($anna, 'Wir freuen uns auf dich.', $suche->imText('Bitte senden Sie Ihre Bewerbung an muster.jobs@gmx.de.')->ausOriginalanzeige(null));
        // Formular in der Originalanzeige
        $this->sichtung($anna, 'Wir freuen uns auf dich.', $suche->imText('Kein Kontakt.')->ausOriginalanzeige('https://karriere.example.com/jobs/1'));
        // robots.txt verbietet, Abruf gescheitert
        $this->sichtung($anna, 'Wir freuen uns auf dich.', null, Abrufergebnis::RobotsVerboten);
        $this->sichtung($anna, 'Wir freuen uns auf dich.', null, Abrufergebnis::Fehlgeschlagen);
        $this->em()->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:bewerbungsadressen:zaehlen'));
        $tester->execute([]);

        $ausgabe = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringNotContainsString('@', $ausgabe);
        self::assertStringNotContainsString('karriere.example.com', $ausgabe);
        // Anzeigentext wie bisher
        self::assertStringContainsString('Bewerbungsadresse erkannt 1 17 %', $ausgabe);
        // Originalanzeige der Firma
        self::assertStringContainsString('Originalanzeige abgerufen und durchsucht 3 50 %', $ausgabe);
        self::assertStringContainsString('robots.txt verbietet den Abruf 1 17 %', $ausgabe);
        self::assertStringContainsString('Abruf gescheitert 1 17 %', $ausgabe);
        self::assertStringContainsString('Nicht abgerufen 1 17 %', $ausgabe);
        self::assertStringContainsString('Bewerbungsadresse in der Originalanzeige 2 33 %', $ausgabe);
        self::assertStringContainsString('davon Freemail (Originalanzeige) 1 17 %', $ausgabe);
        self::assertStringContainsString('Bewerbungslink (Formular) 1 17 %', $ausgabe);
        // Zusammen, je Fundort
        self::assertStringContainsString('aus dem Anzeigentext (feste Regeln) 1 17 %', $ausgabe);
        self::assertStringContainsString('aus dem Anzeigentext (von der KI gewählt) 0 0 %', $ausgabe);
        self::assertStringContainsString('keine eindeutige 5 83 %', $ausgabe);
        self::assertStringContainsString('nicht gelesen 1 17 %', $ausgabe);
        self::assertStringContainsString('aus der Originalanzeige der Firma 2 33 %', $ausgabe);
        self::assertStringContainsString('keine Bewerbungsadresse 3 50 %', $ausgabe);
    }

    public function testZaehltDieSucheAufDerWebseiteDerFirmaGetrennt(): void
    {
        self::bootKernel();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ohne = (new Bewerbungsadresssuche())->imText('Kein Kontakt.')->ausOriginalanzeige(null);
        $this->sichtung($anna, 'Wir freuen uns auf dich.', $ohne, webseite: Webseitenfund::gewaehlt('bewerbung@muster-gmbh.example'));
        $this->sichtung($anna, 'Wir freuen uns auf dich.', $ohne, webseite: Webseitensuche::keineSeite(false, new \DateTimeImmutable(self::JETZT)));
        $this->sichtung($anna, 'Wir freuen uns auf dich.', $ohne);
        $this->em()->flush();

        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:bewerbungsadressen:zaehlen'));
        $tester->execute([]);

        $ausgabe = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringNotContainsString('@', $ausgabe);
        self::assertStringNotContainsString('muster-gmbh', $ausgabe, 'keine Links');
        self::assertStringContainsString('Webseite der Firma', $ausgabe);
        self::assertStringContainsString('Bewerbungsadresse gewählt 1 33 %', $ausgabe);
        self::assertStringContainsString('keine Webseite gefunden 1 33 %', $ausgabe);
        self::assertStringContainsString('nicht gesucht 1 33 %', $ausgabe);
        self::assertStringContainsString('von der Webseite der Firma 1 33 %', $ausgabe);
        self::assertStringContainsString('aus der Originalanzeige der Firma 0 0 %', $ausgabe);
        self::assertStringContainsString('keine Bewerbungsadresse 2 67 %', $ausgabe);
    }

    private function sichtung(Jobsuchender $jobsuchender, ?string $beschreibung, ?Adressergebnis $originalanzeige = null, Abrufergebnis $ergebnis = Abrufergebnis::Gelesen, bool $treffer = true, ?Webseitensuche $webseite = null): Sichtung
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler '.uniqid(), new \DateTimeImmutable(self::JETZT));
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable(self::JETZT));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis($treffer ? [1] : [], []), new \DateTimeImmutable(self::JETZT));
        if (null !== $originalanzeige || Abrufergebnis::Gelesen !== $ergebnis) {
            $anzeige = new Anzeige($stelle, 'ba', uniqid('ba-'), new \DateTimeImmutable(self::JETZT));
            self::getContainer()->get(Originalanzeigenablage::class)->speichern($anzeige, new Originalanzeige('https://karriere.example.com/jobs/1', new \DateTimeImmutable(self::JETZT), $ergebnis, $originalanzeige ?? new Adressergebnis([], false)));
            // Abgerufen wird erst, nachdem die KI den Anzeigentext gelesen und nichts gefunden hat (#326, F1)
            self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme((string) $beschreibung), Adressauswahl::gewaehlt(null, 'Keine eindeutige.')));
            if (null !== $webseite) {
                self::getContainer()->get(Webseitenablage::class)->speichern($anzeige, $webseite);
            }
            $this->em()->persist($anzeige);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Repository\TerminRepository;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Termin\TerminAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Termine je Treffer mit Kalenderdatei (#212, Konzept § 4.11): anlegen, bearbeiten und löschen in der
 * Detailansicht, Download als .ics, nur an eigenen Treffern.
 */
final class TerminControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-15 12:30:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    public function testOhneTermineStehtEinHinweisUndDasFormularZumAnlegen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('Noch keine Termine.', trim($crawler->filter('#termine-leer')->text()));
        $formular = $crawler->filter('#termine form.termin-formular');
        self::assertSame('/treffer/'.$treffer->getId().'/termine', $formular->attr('action'));
        self::assertSame(
            ['Gespräch', 'Frist', 'Nachfassen', 'Sonstiges'],
            $formular->filter('select[name="termin[art]"] option')->each(static fn (Crawler $option): string => $option->text()),
        );
    }

    public function testTerminMitAllenAngabenAnlegen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anlegen($treffer, [
            'art' => 'gespraech',
            'datum' => '2026-12-21',
            'uhrzeit' => '10:30',
            'dauerMinuten' => '90',
            'ort' => 'Musterstraße 1, Augsburg',
            'notiz' => "Mappe mitbringen\nNach Frau Muster fragen",
        ]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#termine', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Termin „Gespräch“ am 21.12.2026 ist angelegt.');
        $eintrag = $crawler->filter('#termine .termin');
        self::assertCount(1, $eintrag);
        self::assertSame('Gespräch', trim($eintrag->filter('.termin-art')->text()));
        self::assertSame('21.12.2026, 10:30 Uhr (90 Min.)', self::text($eintrag->filter('.termin-zeit')));
        self::assertSame('Musterstraße 1, Augsburg', trim($eintrag->filter('.termin-ort')->text()));
        self::assertCount(0, $eintrag->filter('.termin-ort a'), 'Ein Ort ohne http(s) ist kein Link.');
        self::assertCount(1, $eintrag->filter('.termin-notiz br'));

        $termin = $this->einzigerTermin();
        self::assertSame($treffer->getId(), $termin->getSichtung()->getId());
        self::assertSame(TerminArt::Gespraech, $termin->getArt());
        self::assertSame('2026-12-21', $termin->getDatum()->format('Y-m-d'));
        self::assertSame('10:30', $termin->getUhrzeit()?->format('H:i'));
        self::assertSame(90, $termin->getDauerMinuten());
        self::assertSame('Musterstraße 1, Augsburg', $termin->getOrt());
        self::assertSame("Mappe mitbringen\nNach Frau Muster fragen", $termin->getNotiz());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $termin->getErstelltAm());
    }

    public function testGanztaegigerTerminNurMitArtUndDatum(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anlegen($treffer, ['art' => 'frist', 'datum' => '2026-12-31']);

        $crawler = $this->client->followRedirect();
        self::assertSame('31.12.2026, ganztägig', self::text($crawler->filter('#termine .termin-zeit')));
        self::assertCount(0, $crawler->filter('#termine .termin-ort, #termine .termin-notiz'));
        $termin = $this->einzigerTermin();
        self::assertTrue($termin->istGanztaegig());
        self::assertNull($termin->getDauerMinuten());
        self::assertNull($termin->getOrt());
        self::assertNull($termin->getNotiz());
    }

    public function testEinLinkAlsOrtWirdVerlinkt(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $this->terminAnlegen($treffer, TerminArt::Gespraech, '2026-12-21', '10:00', ort: 'https://meet.example.org/abc');
        $this->terminAnlegen($treffer, TerminArt::Sonstiges, '2026-12-22', ort: 'javascript:alert(1)');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        $link = $crawler->filter('#termine .termin')->eq(0)->filter('.termin-ort a');
        self::assertSame('https://meet.example.org/abc', $link->attr('href'));
        self::assertSame('noopener noreferrer', $link->attr('rel'));
        self::assertCount(0, $crawler->filter('#termine .termin')->eq(1)->filter('.termin-ort a'));
        self::assertSame('javascript:alert(1)', trim($crawler->filter('#termine .termin')->eq(1)->filter('.termin-ort')->text()));
    }

    public function testTermineStehenNachDatumUndUhrzeitGanztaegigeZuerst(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $this->terminAnlegen($treffer, TerminArt::Nachfassen, '2027-01-10');
        $this->terminAnlegen($treffer, TerminArt::Gespraech, '2026-12-21', '14:00');
        $this->terminAnlegen($treffer, TerminArt::Sonstiges, '2026-12-21', '09:00');
        $this->terminAnlegen($treffer, TerminArt::Frist, '2026-12-21');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertSame(
            ['Frist', 'Sonstiges', 'Gespräch', 'Nachfassen'],
            $crawler->filter('#termine .termin-art')->each(static fn (Crawler $art): string => trim($art->text())),
        );
    }

    public function testOhneDatumUndDauerOhneUhrzeitWerdenAbgelehnt(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anlegen($treffer, ['art' => 'gespraech', 'datum' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.termin-formular', 'Gib ein Datum an.');

        $this->anlegen($treffer, ['art' => 'gespraech', 'datum' => '2026-12-21', 'dauerMinuten' => '30']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.termin-formular', 'Eine Dauer gibt es nur mit Uhrzeit');

        $this->anlegen($treffer, ['art' => 'gespraech', 'datum' => '2026-12-21', 'uhrzeit' => '10:00', 'dauerMinuten' => '0']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.termin-formular', 'Die Dauer muss zwischen 1 und 1440 Minuten liegen.');

        self::assertSame(0, $this->termine()->count([]));
    }

    public function testTerminBearbeiten(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $termin = $this->terminAnlegen($treffer, TerminArt::Gespraech, '2026-12-21', '10:30', 60, 'Augsburg', 'Notiz');
        self::mockTime(new \DateTimeImmutable('2026-12-16 08:00:00'));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $crawler = $this->client->click($crawler->filter('#termin-'.$termin->getId().' a.termin-bearbeiten')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Termin bearbeiten');
        $formular = $crawler->selectButton('Speichern')->form();
        self::assertSame(
            ['termin[datum]' => '2026-12-21', 'termin[uhrzeit]' => '10:30', 'termin[dauerMinuten]' => '60', 'termin[ort]' => 'Augsburg'],
            array_intersect_key($formular->getValues(), array_flip(['termin[datum]', 'termin[uhrzeit]', 'termin[dauerMinuten]', 'termin[ort]'])),
        );

        $this->client->submit($formular, [
            'termin[art]' => 'nachfassen',
            'termin[datum]' => '2027-01-05',
            'termin[uhrzeit]' => '',
            'termin[dauerMinuten]' => '',
            'termin[ort]' => '',
            'termin[notiz]' => 'Anrufen',
        ]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#termine', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Termin „Nachfassen“ am 05.01.2027 ist gespeichert.');
        $gespeichert = $this->einzigerTermin();
        self::assertSame(TerminArt::Nachfassen, $gespeichert->getArt());
        self::assertSame('2027-01-05', $gespeichert->getDatum()->format('Y-m-d'));
        self::assertTrue($gespeichert->istGanztaegig());
        self::assertNull($gespeichert->getDauerMinuten());
        self::assertNull($gespeichert->getOrt());
        self::assertSame('Anrufen', $gespeichert->getNotiz());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $gespeichert->getErstelltAm());
        self::assertEquals(new \DateTimeImmutable('2026-12-16 08:00:00'), $gespeichert->getGeaendertAm());
    }

    public function testUngueltigeAenderungBleibtUngespeichert(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $termin = $this->terminAnlegen($treffer, TerminArt::Gespraech, '2026-12-21', '10:30');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId().'/termine/'.$termin->getId().'/bearbeiten');
        $this->client->submit($crawler->selectButton('Speichern')->form(), ['termin[uhrzeit]' => '', 'termin[dauerMinuten]' => '45']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('10:30', $this->einzigerTermin()->getUhrzeit()?->format('H:i'));
    }

    public function testTerminLoeschen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $termin = $this->terminAnlegen($treffer, TerminArt::Frist, '2026-12-31');
        $bleibt = $this->terminAnlegen($treffer, TerminArt::Gespraech, '2026-12-21');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#termin-'.$termin->getId().' form.termin-loeschen')->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#termine', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Termin „Frist“ am 31.12.2026 ist gelöscht.');
        self::assertSame([$bleibt->getId()], array_map(static fn (Termin $t): ?int => $t->getId(), $this->termine()->findAll()));
    }

    public function testKalenderdateiHerunterladen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), 'PHP-Entwickler (m/w/d)', 'Beispiel GmbH');
        $termin = $this->terminAnlegen($treffer, TerminArt::Gespraech, '2026-12-21', '10:30', 90, 'Musterstraße 1, Augsburg', 'Mappe mitbringen');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $link = $crawler->filter('#termin-'.$termin->getId().' a.termin-kalender');
        self::assertSame('In Kalender übernehmen', trim($link->text()));
        $this->client->click($link->link());

        self::assertResponseIsSuccessful();
        $antwort = $this->client->getResponse();
        self::assertSame('text/calendar; charset=utf-8', $antwort->headers->get('Content-Type'));
        self::assertSame('attachment; filename=termin-2026-12-21-gespraech.ics', $antwort->headers->get('Content-Disposition'));
        $inhalt = (string) $antwort->getContent();
        $zeilen = explode("\r\n", str_replace("\r\n ", '', $inhalt));
        self::assertSame('BEGIN:VCALENDAR', $zeilen[0]);
        self::assertContains('VERSION:2.0', $zeilen);
        self::assertContains('TZID:Europe/Berlin', $zeilen);
        self::assertContains(\sprintf('UID:termin-%d-%d@jobfinder', $termin->getId(), (new \DateTimeImmutable(self::JETZT))->getTimestamp()), $zeilen);
        // Jetzt in UTC; die Zeitzone von PHP ist im Container Europe/Berlin, in der CI UTC
        self::assertContains('DTSTAMP:'.(new \DateTimeImmutable(self::JETZT))->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'), $zeilen);
        self::assertContains('DTSTART;TZID=Europe/Berlin:20261221T103000', $zeilen);
        self::assertContains('DTEND;TZID=Europe/Berlin:20261221T120000', $zeilen);
        self::assertContains('SUMMARY:Gespräch: PHP-Entwickler (m/w/d) – Beispiel GmbH', $zeilen);
        self::assertContains('LOCATION:Musterstraße 1\, Augsburg', $zeilen);
        self::assertContains('DESCRIPTION:Mappe mitbringen', $zeilen);
        self::assertContains('END:VCALENDAR', $zeilen);
    }

    public function testFremdeUndUnbekannteIdsErgeben404(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsTreffer = $this->trefferAnlegen($bernd);
        $berndsTermin = $this->terminAnlegen($berndsTreffer, TerminArt::Gespraech, '2026-12-21', '10:00');
        $anna = $this->anmelden('anna@example.org');
        $annasTreffer = $this->trefferAnlegen($anna);
        $annasTermin = $this->terminAnlegen($annasTreffer, TerminArt::Frist, '2026-12-31');
        $annasZweiterTreffer = $this->trefferAnlegen($anna, 'Anderer Treffer');
        $token = (string) $this->client->request('GET', '/treffer/'.$annasTreffer->getId())
            ->filter('#termin-'.$annasTermin->getId().' form.termin-loeschen input[name="_token"]')->attr('value');
        $gescheitert = $this->sichtungAnlegen($anna, new Sichtungsergebnis([], []));

        $faelle = [
            // Bernds Treffer und Termin
            [$berndsTreffer->getId(), $berndsTermin->getId()],
            // Annas Treffer mit Bernds Termin
            [$annasTreffer->getId(), $berndsTermin->getId()],
            // Annas Termin an Annas anderem Treffer
            [$annasZweiterTreffer->getId(), $annasTermin->getId()],
            // Unbekannter Termin
            [$annasTreffer->getId(), 999999],
            // Sichtung ohne Treffer
            [$gescheitert->getId(), $annasTermin->getId()],
        ];
        foreach ($faelle as [$treffer, $termin]) {
            $basis = '/treffer/'.$treffer.'/termine/'.$termin;
            $this->client->request('GET', $basis.'/kalender.ics');
            self::assertResponseStatusCodeSame(404, $basis);
            $this->client->request('GET', $basis.'/bearbeiten');
            self::assertResponseStatusCodeSame(404, $basis);
            $this->client->request('POST', $basis.'/bearbeiten', ['termin' => ['art' => 'sonstiges', 'datum' => '2027-01-01']]);
            self::assertResponseStatusCodeSame(404, $basis);
            $this->client->request('POST', $basis.'/loeschen', ['_token' => $token]);
            self::assertResponseStatusCodeSame(404, $basis);
        }
        foreach ([$berndsTreffer->getId(), $gescheitert->getId(), 999999] as $treffer) {
            $this->client->request('POST', '/treffer/'.$treffer.'/termine', ['termin' => ['art' => 'sonstiges', 'datum' => '2027-01-01']]);
            self::assertResponseStatusCodeSame(404);
        }

        $this->em()->clear();
        self::assertSame(2, $this->termine()->count([]));
        $berndsGespeichert = $this->termine()->find($berndsTermin->getId());
        self::assertNotNull($berndsGespeichert);
        self::assertSame(TerminArt::Gespraech, $berndsGespeichert->getArt());
        self::assertSame(1, $this->termine()->count(['sichtung' => $berndsTreffer->getId()]));
    }

    public function testOhneGueltigesCsrfTokenAendertSichNichts(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $termin = $this->terminAnlegen($treffer, TerminArt::Gespraech, '2026-12-21', '10:00');
        $basis = '/treffer/'.$treffer->getId().'/termine';

        $this->client->request('POST', $basis, ['termin' => ['art' => 'frist', 'datum' => '2027-01-01', '_token' => 'falsch']]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $basis.'/'.$termin->getId().'/bearbeiten', ['termin' => ['art' => 'frist', 'datum' => '2027-01-01', '_token' => 'falsch']]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $basis.'/'.$termin->getId().'/loeschen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $basis.'/'.$termin->getId().'/loeschen');
        self::assertResponseStatusCodeSame(403);

        $this->em()->clear();
        $gespeichert = $this->einzigerTermin();
        self::assertSame(TerminArt::Gespraech, $gespeichert->getArt());
        self::assertSame('2026-12-21', $gespeichert->getDatum()->format('Y-m-d'));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/treffer/1/termine/1/kalender.ics');

        self::assertResponseRedirects('/anmelden');
    }

    /**
     * Füllt das Formular „Termin anlegen“ in der Detailansicht aus und schickt es ab (mit gültigem CSRF-Token).
     *
     * @param array<string, string> $felder
     */
    private function anlegen(Sichtung $treffer, array $felder): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $formular = $crawler->filter('#termine form.termin-formular')->form();
        $werte = [];
        foreach ($felder as $feld => $wert) {
            $werte['termin['.$feld.']'] = $wert;
        }
        $this->client->submit($formular, $werte);
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel = 'PHP-Entwickler', string $firma = 'Beispiel GmbH'): Sichtung
    {
        return $this->sichtungAnlegen($jobsuchender, new Sichtungsergebnis([1], []), $titel, $firma);
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Sichtungsergebnis $ergebnis, string $titel = 'PHP-Entwickler', string $firma = 'Beispiel GmbH'): Sichtung
    {
        $stelle = new Stelle($firma, $titel, new \DateTimeImmutable(self::JETZT));
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable(self::JETZT));
        $sichtung->ergebnisUebernehmen($ergebnis, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function terminAnlegen(Sichtung $sichtung, TerminArt $art, string $datum, ?string $uhrzeit = null, ?int $dauer = null, ?string $ort = null, ?string $notiz = null): Termin
    {
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable($datum);
        $angaben->uhrzeit = null === $uhrzeit ? null : new \DateTimeImmutable($uhrzeit);
        $angaben->dauerMinuten = $dauer;
        $angaben->ort = $ort;
        $angaben->notiz = $notiz;
        $termin = new Termin($sichtung, $angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($termin);
        $this->em()->flush();

        return $termin;
    }

    private function einzigerTermin(): Termin
    {
        $this->em()->clear();
        $termine = $this->termine()->findAll();
        self::assertCount(1, $termine);

        return $termine[0];
    }

    private function termine(): TerminRepository
    {
        return self::getContainer()->get(TerminRepository::class);
    }

    private static function text(Crawler $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->text()));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

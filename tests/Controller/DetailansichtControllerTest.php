<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Bewertung\NeuBewerten;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Detailansicht eines Treffers (Konzept § 4.7 Punkt 2): Angaben der Stelle, Bewertung samt früheren, frei wählbarer
 * Bewerbungsstand mit Verlauf und Notizen.
 */
final class DetailansichtControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string TAG1 = '2026-11-27 09:00:00';
    private const string TAG2 = '2026-11-28 09:00:00';
    private const string TAG3 = '2026-11-29 09:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/treffer/1');

        self::assertResponseRedirects('/anmelden');
    }

    public function testZeigtDieAngabenDerStelle(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->wohnortSetzen($anna, 'Augsburg', 48.3705449, 10.8979522);
        $stelle = $this->stelleAnlegen('PHP-Entwickler (m/w/d)', 'Beispiel GmbH', static function (Stelle $stelle): void {
            $stelle->setBeschreibung("Wir suchen Verstärkung.\nDeine Aufgaben: <b>Symfony</b>");
            $stelle->ortHinzufuegen('Mannheim', '68161', 49.4874592, 8.4660395);
            $stelle->ortHinzufuegen('Hamburg', null, null, null);
            $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);
            $stelle->setArbeitsmodell(Arbeitsmodell::HomeofficeMoeglich);
            $stelle->setGehalt(31200, 41600, true);
        });
        $this->anzeigeAnlegen($stelle, 'ba', '10001-1', 'https://ba.example.org/1', veroeffentlichtAm: '2026-11-20');
        $this->anzeigeAnlegen($stelle, 'arbeitnow', 'php', 'https://arbeitnow.example.org/php');
        $this->anzeigeAnlegen($stelle, 'ba', '10001-2', 'https://ba.example.org/2', verschwunden: true, veroeffentlichtAm: '2026-11-01');
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3, entfernungKm: 59);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('PHP-Entwickler (m/w/d)', trim($crawler->filter('h1')->text()));
        self::assertSame('Beispiel GmbH', trim($crawler->filter('.detail-firma')->text()));
        $beschreibung = $crawler->filter('.detail-beschreibung');
        self::assertStringContainsString('Deine Aufgaben: <b>Symfony</b>', $beschreibung->text());
        self::assertCount(0, $beschreibung->filter('b'), 'Die Beschreibung wird nicht als HTML ausgegeben.');
        self::assertSame(
            ['81673 München · 59 km', '68161 Mannheim · 217 km', 'Hamburg · Entfernung unbekannt'],
            $crawler->filter('.detail-orte li')->each(static fn (Crawler $ort): string => self::text($ort)),
        );
        self::assertSame('31.200–41.600 € (hochgerechnet)', trim($crawler->filter('.detail-gehalt')->text()));
        self::assertSame('Homeoffice möglich', trim($crawler->filter('.detail-arbeitsmodell')->text()));

        $anzeigen = $crawler->filter('.detail-anzeigen li');
        self::assertCount(3, $anzeigen);
        self::assertSame(
            [
                ['BA', 'https://ba.example.org/1', 'veröffentlicht 20.11.2026'],
                ['Arbeitnow', 'https://arbeitnow.example.org/php', 'Veröffentlichung unbekannt'],
                ['BA', 'https://ba.example.org/2', 'veröffentlicht 01.11.2026'],
            ],
            $anzeigen->each(static fn (Crawler $anzeige): array => [
                trim($anzeige->filter('a')->text()),
                (string) $anzeige->filter('a')->attr('href'),
                trim($anzeige->filter('.anzeige-veroeffentlicht')->text()),
            ]),
        );
        self::assertStringContainsString('verschwunden seit 28.11.2026', $anzeigen->eq(2)->text());
        self::assertStringNotContainsString('verschwunden', $anzeigen->eq(0)->text());
    }

    public function testBeschreibungErscheintFormatiertUndBleibtGespeichertWieVonDerQuelle(): void
    {
        $details = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/ba/details-18700-103790X356472-S.json'), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($details) && \is_string($details['stellenangebotsBeschreibung']));
        $markdown = $details['stellenangebotsBeschreibung'];
        $anna = $this->anmelden('anna@example.org');
        $stelle = $this->stelleAnlegen('Produktionsmitarbeiter (m/w/d)', einrichten: static function (Stelle $stelle) use ($markdown): void {
            $stelle->setBeschreibung($markdown);
        });
        $this->anzeigeAnlegen($stelle, 'ba', '18700-103790X356472-S', 'https://ba.example.org/1');
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertResponseIsSuccessful();
        $beschreibung = $crawler->filter('.detail-beschreibung');
        self::assertSame(
            ['Einleitung', 'Was dich erwartet', 'Was dich ausmacht'],
            \array_slice($beschreibung->filter('h2')->each(static fn (Crawler $h): string => $h->text()), 0, 3),
        );
        self::assertGreaterThanOrEqual(4, $beschreibung->filter('ul')->first()->filter('li')->count());
        self::assertSame('Bandstahlschnitte', $beschreibung->filter('ul li strong')->first()->text());
        self::assertStringNotContainsString('**', $beschreibung->text());
        self::assertStringNotContainsString('##', $beschreibung->text());
        foreach ($beschreibung->filter('a') as $link) {
            \assert($link instanceof \DOMElement);
            self::assertSame('noopener noreferrer', $link->getAttribute('rel'));
        }

        // Gespeichert bleibt der Text der Quelle, Sichten und Keywords arbeiten weiter darauf
        $this->em()->clear();
        $gespeichert = $this->em()->find(Stelle::class, $stelle->getId());
        self::assertNotNull($gespeichert);
        self::assertSame($markdown, $gespeichert->getBeschreibung());
    }

    public function testOhneBeschreibungOrtUndGehaltStehenPlatzhalter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $stelle = $this->stelleAnlegen('Backend-Entwickler');
        $this->anzeigeAnlegen($stelle, 'manuell', 'm-1', null, hinzugefuegtVon: $anna);
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Keine Beschreibung', $crawler->filter('.detail-beschreibung')->text());
        self::assertStringContainsString('Kein Ort bekannt', $crawler->filter('.detail-orte')->text());
        self::assertSame('–', trim($crawler->filter('.detail-gehalt')->text()));
        self::assertSame('unbekannt', trim($crawler->filter('.detail-arbeitsmodell')->text()));
        $anzeige = $crawler->filter('.detail-anzeigen li');
        self::assertCount(1, $anzeige);
        self::assertCount(0, $anzeige->filter('a'));
        self::assertStringContainsString('manuell', $anzeige->text());
        self::assertStringContainsString('ohne Link', $anzeige->text());
    }

    public function testOhneWohnortStehtDieEntfernungAlsUnbekannt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $stelle = $this->stelleAnlegen('PHP-Entwickler', einrichten: static function (Stelle $stelle): void {
            $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);
        });
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertSame(['81673 München · Entfernung unbekannt'], $crawler->filter('.detail-orte li')->each(static fn (Crawler $ort): string => self::text($ort)));
    }

    public function testZeigtDieBestandenenSuchprofile(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $java = $this->suchprofilAnlegen($anna, 'Java');
        $this->suchprofilAnlegen($anna, 'Go');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('Entwickler'), self::TAG3, [(int) $php->getId(), (int) $java->getId()]);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertSame(['Java', 'PHP'], $crawler->filter('.detail-suchprofile li')->each(static fn (Crawler $name): string => trim($name->text())));
        self::assertSelectorNotExists('.detail-erfuellt-nicht-mehr');
    }

    public function testErfuelltSuchprofileNichtMehr(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('Entwickler'), self::TAG1, [(int) $php->getId()], Bewerbungsstand::Interessant);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], [['suchprofil_id' => (int) $php->getId(), 'suchprofil' => 'PHP', 'gruende' => ['Kein Keyword in Titel oder Beschreibung']]]), new \DateTimeImmutable(self::TAG2));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertSelectorTextContains('.detail-erfuellt-nicht-mehr', 'erfüllt Suchprofile nicht mehr');
        self::assertCount(0, $crawler->filter('.detail-suchprofile li'));
    }

    public function testStandIstFreiZwischenAllenSiebenStaendenWaehlbar(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler', 'Beispiel GmbH'), self::TAG3);
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        $optionen = $crawler->filter('form.detail-stand select[name="stand"] option');
        self::assertSame(
            ['neu' => 'Neu', 'interessant' => 'Interessant', 'beworben' => 'Beworben', 'gespraech' => 'Gespräch', 'angebot' => 'Angebot', 'verworfen' => 'Verworfen', 'absage' => 'Absage'],
            array_combine(
                $optionen->each(static fn (Crawler $option): string => (string) $option->attr('value')),
                $optionen->each(static fn (Crawler $option): string => trim($option->text())),
            ),
        );
        self::assertSame('neu', $crawler->filter('form.detail-stand select[name="stand"] option[selected]')->attr('value'));

        // Neu → Angebot → Neu → Absage: jeder Stand ist von jedem aus erreichbar
        foreach ([Bewerbungsstand::Angebot, Bewerbungsstand::Neu, Bewerbungsstand::Absage] as $stand) {
            $this->standWaehlen($sichtung, $stand);
            self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
            self::assertSame($stand, $this->neuGeladen($sichtung)->getBewerbungsstand());
        }

        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', '„PHP-Entwickler“ bei Beispiel GmbH steht jetzt auf „Absage“.');
        self::assertSame('absage', $this->client->getCrawler()->filter('form.detail-stand select[name="stand"] option[selected]')->attr('value'));
    }

    public function testVerwerfenMitOptionalemVerwerfgrund(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertCount(1, $crawler->filter('form.detail-stand input[name="verwerfgrund"]'));

        $this->standWaehlen($sichtung, Bewerbungsstand::Verworfen, '  Zu weit weg ');

        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Verworfen, $gespeichert->getBewerbungsstand());
        self::assertSame('Zu weit weg', $gespeichert->getVerwerfgrund());
        $crawler = $this->client->followRedirect();
        self::assertSame('Zu weit weg', trim($crawler->filter('.detail-verwerfgrund')->text()));
        self::assertSame('Zu weit weg', $crawler->filter('form.detail-stand input[name="verwerfgrund"]')->attr('value'));

        // ohne Grund: verworfen bleibt verworfen, der Grund ist weg, kein neuer Verlaufseintrag
        $this->standWaehlen($sichtung, Bewerbungsstand::Verworfen);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Verworfen, $gespeichert->getBewerbungsstand());
        self::assertNull($gespeichert->getVerwerfgrund());
        self::assertCount(2, $gespeichert->getVerlauf());
    }

    public function testVerwerfgrundBeiEinemAnderenStandWirdAbgelehnt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $this->client->request('GET', '/treffer/'.$sichtung->getId());

        $this->standWaehlen($sichtung, Bewerbungsstand::Beworben, 'Zu weit weg');

        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand());
        self::assertNull($gespeichert->getVerwerfgrund());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Einen Verwerfgrund gibt es nur bei „Verworfen“.');
    }

    public function testWechselWegVonVerworfenMitVorbelegtemVerwerfgrund(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $this->standWaehlen($sichtung, Bewerbungsstand::Verworfen, 'Zu weit weg');

        // Das Formular trägt den bisherigen Grund noch im Feld; der Wechsel klappt trotzdem und entfernt ihn.
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $formular = $crawler->filter('form.detail-stand')->form();
        self::assertSame('Zu weit weg', $formular->getValues()['verwerfgrund'] ?? null);
        $this->client->submit($formular, ['stand' => Bewerbungsstand::Beworben->value]);

        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Beworben, $gespeichert->getBewerbungsstand());
        self::assertNull($gespeichert->getVerwerfgrund());
    }

    public function testUnbekannterStandErgibt400(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $token = $this->token($sichtung, 'form.detail-stand');

        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/stand', ['_token' => $token, 'stand' => 'eingestellt']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(Bewerbungsstand::Neu, $this->neuGeladen($sichtung)->getBewerbungsstand());
    }

    public function testVerlaufListetJedenWechselMitVonNachUndZeitpunkt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);
        $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::mockTime('2026-11-30 14:05:00');
        $this->standWaehlen($sichtung, Bewerbungsstand::Beworben);
        self::mockTime('2026-12-01 08:30:00');
        $this->standWaehlen($sichtung, Bewerbungsstand::Gespraech);
        $crawler = $this->client->followRedirect();

        $zeilen = $crawler->filter('.detail-verlauf tbody tr')->each(
            static fn (Crawler $zeile): array => $zeile->filter('td')->each(static fn (Crawler $zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            [
                ['01.12.2026 08:30', 'Beworben', 'Gespräch'],
                ['30.11.2026 14:05', 'Neu', 'Beworben'],
                ['27.11.2026 09:00', '–', 'Neu'],
            ],
            $zeilen,
        );
        $verlauf = $this->neuGeladen($sichtung)->getVerlauf();
        self::assertSame(
            ['2026-11-27 09:00', '2026-11-30 14:05', '2026-12-01 08:30'],
            array_map(static fn (StandVerlauf $eintrag): string => $eintrag->getAm()->format('Y-m-d H:i'), $verlauf),
        );
    }

    public function testNotizenSpeichern(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        $this->client->submit($crawler->filter('form.detail-notizen')->form(), ['notizen' => "Ansprechpartnerin anrufen.\nGehalt klären. "]);

        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame("Ansprechpartnerin anrufen.\nGehalt klären.", $gespeichert->getNotizen());
        self::assertCount(1, $gespeichert->getVerlauf());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Notizen gespeichert.');
        self::assertSame("Ansprechpartnerin anrufen.\nGehalt klären.", $crawler->filter('form.detail-notizen textarea[name="notizen"]')->text(normalizeWhitespace: false));

        $this->client->submit($crawler->filter('form.detail-notizen')->form(), ['notizen' => '']);
        self::assertNull($this->neuGeladen($sichtung)->getNotizen());
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function datengrundlagen(): iterable
    {
        yield 'gut' => ['gut', 'Datengrundlage gut', false];
        yield 'mittel' => ['mittel', 'Datengrundlage mittel', false];
        yield 'dünn' => ['duenn', 'Datengrundlage dünn', true];
    }

    #[DataProvider('datengrundlagen')]
    public function testZeigtDieDatengrundlageUndNurBeiDuennDenHinweis(string $wert, string $etikett, bool $hinweis): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);
        $this->bewertungAnlegen($sichtung, '2026-11-29 10:15:00', ['score' => 55, 'begruendung' => 'Passt teilweise.', 'pro' => [], 'contra' => [], 'datengrundlage' => $wert, 'aus_text' => []]);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertResponseIsSuccessful();
        $bewertung = $crawler->filter('#bewertung')->children('.bewertung');
        self::assertSame($etikett, self::text($bewertung->filter('.bewertung-datengrundlage')));
        self::assertStringNotContainsStringIgnoringCase('konfidenz', self::text($crawler->filter('#bewertung')));
        $hinweise = $bewertung->filter('.bewertung-datengrundlage-hinweis');
        if ($hinweis) {
            self::assertSame('Nur ein Ausschnitt der Anzeige lag vor – Anzeige selbst lesen', self::text($hinweise));
        } else {
            self::assertCount(0, $hinweise);
        }
    }

    public function testZeigtDieBewertungUndFruehereAufklappbar(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);
        $this->bewertungAnlegen($sichtung, '2026-11-28 10:15:00', [
            'score' => 61,
            'begruendung' => 'Erste Einschätzung.',
            'pro' => ['PHP'],
            'contra' => [],
            'datengrundlage' => 'duenn',
            'aus_text' => [],
        ], modell: 'claude-haiku-5-5', promptVersion: 1);
        $this->bewertungAnlegen($sichtung, '2026-11-29 16:40:00', [
            'score' => 78,
            'begruendung' => 'Symfony direkt gefragt, hybrid.',
            'pro' => ['Symfony', 'Hybrid'],
            'contra' => ['5 Jahre Erfahrung gefordert'],
            'datengrundlage' => 'gut',
            'aus_text' => ['gehalt_min' => 55000, 'gehalt_max' => 65000, 'arbeitsmodell' => 'hybrid', 'tech_stack' => ['Symfony', 'Docker'], 'seniority' => 'mid'],
        ], modell: 'claude-sonnet-5-5', promptVersion: 2);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertResponseIsSuccessful();
        $bereich = $crawler->filter('#bewertung');
        $aktuelle = $bereich->children('.bewertung');
        self::assertCount(1, $aktuelle, 'die aktuelle steht offen');
        self::assertSame('Score 78', self::text($aktuelle->filter('.bewertung-score')));
        self::assertSame('Datengrundlage gut', self::text($aktuelle->filter('.bewertung-datengrundlage')));
        self::assertCount(0, $aktuelle->filter('.bewertung-datengrundlage-hinweis'), 'bei „gut“ kein Hinweis');
        self::assertSame('Symfony direkt gefragt, hybrid.', self::text($aktuelle->filter('.bewertung-begruendung')));
        self::assertSame(['Symfony', 'Hybrid'], $aktuelle->filter('.bewertung-pro li')->each(static fn (Crawler $li): string => self::text($li)));
        self::assertSame(['5 Jahre Erfahrung gefordert'], $aktuelle->filter('.bewertung-contra li')->each(static fn (Crawler $li): string => self::text($li)));
        self::assertSame('55.000–65.000 € (aus Text)', self::text($aktuelle->filter('.aus-text-gehalt')));
        self::assertSame('hybrid (aus Text)', self::text($aktuelle->filter('.aus-text-arbeitsmodell')));
        self::assertSame('Symfony, Docker (aus Text)', self::text($aktuelle->filter('.aus-text-tech-stack')));
        self::assertSame('mid (aus Text)', self::text($aktuelle->filter('.aus-text-seniority')));
        self::assertSame('claude-sonnet-5-5', self::text($aktuelle->filter('.bewertung-modell')));
        self::assertSame('2', self::text($aktuelle->filter('.bewertung-prompt-version')));
        self::assertSame('29.11.2026 16:40', self::text($aktuelle->filter('.bewertung-datum')));

        $fruehere = $bereich->filter('details.fruehere-bewertungen');
        self::assertCount(1, $fruehere);
        self::assertNull($fruehere->attr('open'), 'frühere sind zugeklappt');
        self::assertSame('Frühere Bewertungen (1)', self::text($fruehere->filter('summary')));
        $frueher = $fruehere->filter('.bewertung');
        self::assertCount(1, $frueher);
        self::assertSame('Score 61', self::text($frueher->filter('.bewertung-score')));
        self::assertSame('Datengrundlage dünn', self::text($frueher->filter('.bewertung-datengrundlage')));
        self::assertSame('Nur ein Ausschnitt der Anzeige lag vor – Anzeige selbst lesen', self::text($frueher->filter('.bewertung-datengrundlage-hinweis')));
        self::assertSame('Erste Einschätzung.', self::text($frueher->filter('.bewertung-begruendung')));
        self::assertSame(['–'], $frueher->filter('.bewertung-contra li')->each(static fn (Crawler $li): string => self::text($li)));
        self::assertCount(0, $frueher->filter('.bewertung-aus-text'), 'ohne Angaben aus dem Text kein Abschnitt dazu');
        self::assertSame('claude-haiku-5-5', self::text($frueher->filter('.bewertung-modell')));
        self::assertSame('1', self::text($frueher->filter('.bewertung-prompt-version')));
        self::assertSame('28.11.2026 10:15', self::text($frueher->filter('.bewertung-datum')));
    }

    public function testOhneBewertungNochNichtBewertet(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertSame('Noch nicht bewertet.', self::text($crawler->filter('#bewertung #noch-nicht-bewertet')));
        self::assertCount(0, $crawler->filter('#bewertung .bewertung'));
        self::assertCount(0, $crawler->filter('details.fruehere-bewertungen'));
    }

    public function testOhneApiKeyStattNochNichtBewertetDerHinweisMitLinkZuDenEinstellungen(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        $hinweis = $crawler->filter('#bewertung #bewertung-aus');
        self::assertStringStartsWith('Bewertung aus: kein API-Key hinterlegt', self::text($hinweis));
        self::assertSame('/einstellungen', $hinweis->filter('a')->attr('href'));
        self::assertCount(0, $crawler->filter('#noch-nicht-bewertet'));
    }

    public function testMitUngueltigemApiKeyDerHinweisApiKeyUngueltig(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable(self::TAG2));
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        $hinweis = $crawler->filter('#bewertung #bewertung-aus');
        self::assertStringStartsWith('Bewertung aus: API-Key ungültig', self::text($hinweis));
        self::assertSame('/einstellungen', $hinweis->filter('a')->attr('href'));
        self::assertCount(0, $crawler->filter('#noch-nicht-bewertet'));
    }

    public function testEinNichtEntschluesselbarerKeyGiltWieEinUngueltiger(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->apiKeyNichtEntschluesselbar($anna);
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        $hinweis = $crawler->filter('#bewertung #bewertung-aus');
        self::assertStringStartsWith('Bewertung aus: API-Key ungültig', self::text($hinweis));
        self::assertSame('/einstellungen', $hinweis->filter('a')->attr('href'));
        self::assertCount(0, $crawler->filter('#noch-nicht-bewertet'));
    }

    public function testVorhandeneBewertungenBleibenOhneUndMitUngueltigemKeySichtbar(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->kandidatenprofilAnlegen($anna);
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);
        $this->bewertungAnlegen($sichtung, '2026-11-28 10:15:00');
        $this->bewertungAnlegen($sichtung, '2026-11-29 10:15:00', ['score' => 88, 'begruendung' => 'Passt sehr gut.', 'pro' => ['Symfony'], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);

        foreach (['ohne Key', 'mit ungültigem Key', 'mit nicht entschlüsselbarem Key'] as $fall) {
            if ('mit ungültigem Key' === $fall) {
                $this->apiKeyHinterlegen($anna);
                $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable(self::TAG3));
            } elseif ('mit nicht entschlüsselbarem Key' === $fall) {
                $this->apiKeyNichtEntschluesselbar($anna);
            }
            $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

            self::assertSame('Passt sehr gut.', self::text($crawler->filter('#bewertung > .bewertung .bewertung-begruendung')), $fall);
            self::assertCount(1, $crawler->filter('details.fruehere-bewertungen .bewertung'), $fall);
            self::assertCount(0, $crawler->filter('#bewertung-aus'), $fall);
            self::assertNotNull($crawler->filter('form.detail-neu-bewerten button')->attr('disabled'), $fall.': Neu bewerten ist aus');
            self::assertSame('/einstellungen', $crawler->filter('#neu-bewerten-gesperrt a')->attr('href'), $fall);
        }
    }

    public function testNurEineBewertungOhneFruehere(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->kandidatenprofilAnlegen($anna);
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);
        $this->bewertungAnlegen($sichtung, '2026-11-28 10:15:00');

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertCount(1, $crawler->filter('#bewertung .bewertung'));
        self::assertCount(0, $crawler->filter('details.fruehere-bewertungen'));
    }

    public function testOhneKandidatenprofilIstNeuBewertenAusMitHinweis(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        $button = $crawler->filter('form.detail-neu-bewerten button');
        self::assertSame('Neu bewerten', self::text($button));
        self::assertNotNull($button->attr('disabled'), 'Button ist aus');
        $hinweis = $crawler->filter('#neu-bewerten-gesperrt');
        self::assertStringContainsString(NeuBewerten::OHNE_KANDIDATENPROFIL, self::text($hinweis));
        self::assertSame('/kandidatenprofil', $hinweis->filter('a')->attr('href'));
    }

    public function testFremderTrefferErgibt404(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsTreffer = $this->trefferAnlegen($bernd, $this->stelleAnlegen('Bernds Treffer'), self::TAG3);
        $anna = $this->anmelden('anna@example.org');
        $annasTreffer = $this->trefferAnlegen($anna, $this->stelleAnlegen('Annas Treffer'), self::TAG3);
        $standToken = $this->token($annasTreffer, 'form.detail-stand');
        $notizenToken = $this->token($annasTreffer, 'form.detail-notizen');

        $this->client->request('GET', '/treffer/'.$berndsTreffer->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$berndsTreffer->getId().'/stand', ['_token' => $standToken, 'stand' => 'beworben']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$berndsTreffer->getId().'/notizen', ['_token' => $notizenToken, 'notizen' => 'Fremd']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/treffer/999999');
        self::assertResponseStatusCodeSame(404);

        $gespeichert = $this->neuGeladen($berndsTreffer);
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand());
        self::assertNull($gespeichert->getNotizen());
    }

    public function testSichtungOhneTrefferErgibt404(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $gescheitert = $this->sichtungAnlegen($anna, $this->stelleAnlegen('Gescheitert'), self::TAG3, new Sichtungsergebnis([], []));

        $this->client->request('GET', '/treffer/'.$gescheitert->getId());

        self::assertResponseStatusCodeSame(404);
    }

    public function testUngueltigesCsrfTokenErgibt403(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $notizenToken = $this->token($sichtung, 'form.detail-notizen');

        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/stand', ['_token' => 'falsch', 'stand' => 'beworben']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/stand', ['stand' => 'beworben']);
        self::assertResponseStatusCodeSame(403);
        // das Token der Notizen gilt nicht für den Stand
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/stand', ['_token' => $notizenToken, 'stand' => 'beworben']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/notizen', ['_token' => 'falsch', 'notizen' => 'Notiz']);
        self::assertResponseStatusCodeSame(403);

        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand());
        self::assertCount(1, $gespeichert->getVerlauf());
        self::assertNull($gespeichert->getNotizen());
    }

    public function testDieTrefferlisteVerlinktAufDieDetailansicht(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $crawler = $this->client->request('GET', '/');

        $link = $crawler->filter('#treffer-'.$sichtung->getId().' .treffer-titel a');
        self::assertSame('/treffer/'.$sichtung->getId(), $link->attr('href'));

        $this->client->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'PHP-Entwickler');
        self::assertSame('/', $this->client->getCrawler()->filter('a.zurueck')->attr('href'));
    }

    /**
     * Mit eigenem API-Key, hinterlegt vor allen Treffern der Tests (sonst wäre jeder Treffer ein älterer, K7).
     */
    private function anmelden(string $email, bool $apiKey = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }

        return $jobsuchender;
    }

    /**
     * Wählt in der Detailansicht einen Stand über das Formular (Seite muss geladen sein oder wird geladen).
     */
    private function standWaehlen(Sichtung $sichtung, Bewerbungsstand $stand, string $verwerfgrund = ''): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $formular = $crawler->filter('form.detail-stand')->form();
        $this->client->submit($formular, ['stand' => $stand->value, 'verwerfgrund' => $verwerfgrund]);
    }

    private function token(Sichtung $sichtung, string $formular): string
    {
        return (string) $this->client->request('GET', '/treffer/'.$sichtung->getId())->filter($formular.' input[name="_token"]')->attr('value');
    }

    /**
     * @param (callable(Stelle): void)|null $einrichten
     */
    private function stelleAnlegen(string $titel, string $firma = 'Beispiel GmbH', ?callable $einrichten = null): Stelle
    {
        $stelle = new Stelle($firma, $titel, new \DateTimeImmutable(self::TAG1));
        if (null !== $einrichten) {
            $einrichten($stelle);
        }

        $this->em()->persist($stelle);
        $this->em()->flush();

        return $stelle;
    }

    private function anzeigeAnlegen(Stelle $stelle, string $quelle, string $externeId, ?string $url, bool $verschwunden = false, ?string $veroeffentlichtAm = null, ?Jobsuchender $hinzugefuegtVon = null): Anzeige
    {
        $anzeige = new Anzeige($stelle, $quelle, $externeId, new \DateTimeImmutable(self::TAG1), $hinzugefuegtVon);
        $anzeige->setUrl($url);
        if (null !== $veroeffentlichtAm) {
            $anzeige->setVeroeffentlichtAm(new \DateTimeImmutable($veroeffentlichtAm));
        }
        if ($verschwunden) {
            $anzeige->alsVerschwundenMarkieren(new \DateTimeImmutable(self::TAG2));
        }

        $this->em()->persist($anzeige);
        $this->em()->flush();

        return $anzeige;
    }

    /**
     * @param list<int>|null $bestandeneSuchprofile ohne Angabe ein Suchprofil mit ID 1 (gibt es nicht wirklich)
     */
    private function trefferAnlegen(
        Jobsuchender $jobsuchender,
        Stelle $stelle,
        string $trefferSeit,
        ?array $bestandeneSuchprofile = null,
        Bewerbungsstand $stand = Bewerbungsstand::Neu,
        ?int $entfernungKm = null,
    ): Sichtung {
        $sichtung = $this->sichtungAnlegen($jobsuchender, $stelle, $trefferSeit, new Sichtungsergebnis($bestandeneSuchprofile ?? [1], [], $entfernungKm));
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable($trefferSeit));
            $this->em()->flush();
        }

        return $sichtung;
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, string $am, Sichtungsergebnis $ergebnis): Sichtung
    {
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable($am));
        $sichtung->ergebnisUebernehmen($ergebnis, new \DateTimeImmutable($am));
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @param array<string, mixed>|null $antwort Antwort wie vom LLM; ohne Angabe eine einfache
     */
    private function bewertungAnlegen(Sichtung $sichtung, string $am, ?array $antwort = null, string $modell = 'claude-haiku-5-5', int $promptVersion = 1): Bewertung
    {
        $antwort ??= ['score' => 70, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'mittel', 'aus_text' => []];
        $bewertung = new Bewertung($sichtung, Bewertungsantwort::pruefen($antwort), $modell, $promptVersion, new \DateTimeImmutable($am));
        $this->em()->persist($bewertung);
        $this->em()->flush();

        return $bewertung;
    }

    private function kandidatenprofilAnlegen(Jobsuchender $jobsuchender): void
    {
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable(self::TAG1)));
        $this->em()->flush();
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $name): Suchprofil
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->keywords = [$name];
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable(self::TAG1));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::TAG1));
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }

    /**
     * Text eines Elements mit zusammengefasstem Leerraum.
     */
    private static function text(Crawler $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->text()));
    }

    private function neuGeladen(Sichtung $sichtung): Sichtung
    {
        $this->em()->clear();
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);

        return $geladen;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

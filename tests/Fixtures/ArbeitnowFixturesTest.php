<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Service\Testdaten\Anonymisierung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die gespeicherten echten Antworten des Arbeitnow-Feeds in tests/Fixtures/arbeitnow/ (#231): eine auf
 * 13 Anzeigen gekürzte erste Seite vom 19.12.2026 und eine Seite hinter dem Ende (`page=100`). Anonymisiert sind
 * Namen und Fotos von Ansprechpartnern, Redner in einem verlinkten Vortrag, Telefonnummern und Namen in URLs
 * (DURCHGESEHENE_URLS).
 */
final class ArbeitnowFixturesTest extends TestCase
{
    public const string VERZEICHNIS = __DIR__.'/arbeitnow';

    /**
     * Jede URL der Fixtures (ohne Query und Fragment), von Hand auf Namen von Personen durchgesehen (#231). Pfade
     * können Namen tragen, die die Anonymisierung nicht erkennt (etwa `/story/<vorname-nachname>/` oder ein
     * Spendenlink); solche URLs sind durch `https://example.org/…` ersetzt. Kommt eine URL dazu, scheitert der Test,
     * bis sie durchgesehen und hier eingetragen ist.
     */
    private const array DURCHGESEHENE_URLS = [
        'https://agicap.com/en/',
        'https://agicap.com/en/clients/',
        'https://career.agicap.com/article/podcast-qualite/',
        'https://career.agicap.com/article/working-at-agicap/',
        'https://cow.fi/cow-swap',
        'https://docs.google.com/forms/d/e/1FAIpQLSeoJeduEZ2NdZF_65uZmWUrCM-zee7yADXX1s6Xr9zAGq8iKA/viewform',
        'https://example.org/bild.jpg',
        'https://example.org/spende',
        'https://example.org/story/',
        'https://harveyai.notion.site/Harvey-Candidate-Privacy-Notices-319ac3fcdd7a803bb807d5094f249922',
        'https://learn.datadoghq.com/',
        'https://newrelic.com/about/interview-process',
        'https://newrelic.com/termsandconditions/applicant-privacy-policy',
        'https://sfgov.org/olse/sites/default/files/FCO%20poster2020.pdf',
        'https://tailscale.com/scam-awareness',
        'https://www.arbeitnow.ch/english-speaking-jobs',
        'https://www.arbeitnow.ch/jobs/companies/swisspeak-partners-gmbh/senior-java-developer-performance-focused-zurich-347027',
        'https://www.arbeitnow.co.uk',
        'https://www.arbeitnow.co.uk/jobs/companies/harvey/environmental-sustainability-manager-london-414602',
        'https://www.arbeitnow.co.uk/jobs/companies/tailscale/senior-forward-deployed-engineer-digital-ai-sovereignty-171841',
        'https://www.arbeitnow.com',
        'https://www.arbeitnow.com/api/job-board-api',
        'https://www.arbeitnow.com/blog/job-board-api',
        'https://www.arbeitnow.com/english-speaking-jobs',
        'https://www.arbeitnow.com/jobs/companies/cow-dao/remote-junior-software-data-engineer-288655',
        'https://www.arbeitnow.com/jobs/companies/datadog/remote-senior-partner-manager-channels-central-emea-424136',
        'https://www.arbeitnow.com/jobs/companies/humansignal/freelance-brand-designer-ai-training-468142',
        'https://www.arbeitnow.com/jobs/companies/keyfactorinc/senior-software-engineer-aachen-492743',
        'https://www.arbeitnow.com/jobs/companies/newrelic/senior-account-executive-enterprise-sales-berlin-munich-195193',
        'https://www.arbeitnow.com/jobs/companies/quantum-systems-gmbh/senior-software-engineer-developer-infrastructure-gilching-342071',
        'https://www.arbeitnow.com/jobs/companies/steuerbot/senior-fullstack-entwicklerin-typescript-react-react-native-fellbach-164414',
        'https://www.arbeitnow.com/jobs/companies/virtual7-gmbh/remote-cloud-devsecops-engineer-software-supply-chain-security-bonn-410904',
        'https://www.arbeitnow.com/jobs/companies/virtual7-gmbh/senior-java-fullstack-developer-hamburg-322009',
        'https://www.arbeitnow.fr/english-speaking-jobs',
        'https://www.arbeitnow.fr/jobs/companies/agicap/senior-software-engineer-reporting-ia-f-h-lyon-307514',
        'https://www.datadoghq.com/legal/applicant-candidate-privacy/',
        'https://www.datadoghq.com/legal/candidate-legal-notices/',
        'https://www.datadoghq.com/legal/interviewing-at-datadog-ai-guidelines/',
        'https://www.eeoc.gov/sites/default/files/2023-06/22-088_EEOC_KnowYourRights6.12ScreenRdr.pdf',
        'https://www.instagram.com/datadoghq/',
        'https://www.keyfactor.com/privacy-policy/',
        'https://www.linkedin.com/company/datadog',
        'https://www.youtube.com/watch',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function dateien(): iterable
    {
        foreach (glob(self::VERZEICHNIS.'/*.json') ?: [] as $datei) {
            yield basename($datei) => [$datei];
        }
    }

    #[DataProvider('dateien')]
    public function testIstAnonymisiert(string $datei): void
    {
        $inhalt = (string) file_get_contents($datei);
        $daten = json_decode($inhalt, false, flags: \JSON_THROW_ON_ERROR);

        self::assertEquals($daten, (new Anonymisierung())->daten($daten), 'Die Anonymisierung würde noch etwas ersetzen.');
        self::assertStringNotContainsString('amazonaws.com', $inhalt, 'Fotos von Ansprechpartnern sind ersetzt.');
    }

    public function testJedeUrlIstAufNamenDurchgesehen(): void
    {
        $urls = [];
        foreach (self::dateien() as [$datei]) {
            $daten = json_decode((string) file_get_contents($datei), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($daten);
            array_walk_recursive($daten, static function (mixed $wert) use (&$urls): void {
                if (!\is_string($wert)) {
                    return;
                }
                foreach ([$wert, html_entity_decode($wert, \ENT_QUOTES | \ENT_HTML5, 'UTF-8')] as $text) {
                    preg_match_all('~https?://[^\s"<>\'&]+~', $text, $treffer);
                    foreach ($treffer[0] as $url) {
                        $urls[rtrim((string) preg_replace('~[?#].*$~', '', $url), '.,;)')] = true;
                    }
                }
            });
        }
        $urls = array_keys($urls);
        sort($urls);

        self::assertSame(self::DURCHGESEHENE_URLS, $urls);
    }

    public function testDieSeiteEnthaeltDeutscheAuslaendischeRemoteAnzeigenUndAnzeigenOhneOrt(): void
    {
        $orte = [];
        foreach (self::seite('seite-1.json')['data'] as $eintrag) {
            self::assertIsArray($eintrag);
            $orte[] = [$eintrag['location'] ?? null, $eintrag['remote'] ?? null];
        }

        self::assertSame([
            ['Berlin; Munich', false],
            ['Gilching, Bayern, Germany', false],
            ['Hamburg, Hamburg, Deutschland', false],
            ['Stuttgart (Fellbach)', false],
            ['Aachen', false],
            ['London', false],
            ['Lyon 🇫🇷', false],
            ['Zurich, Zürich, Switzerland', false],
            ['Remote', true],
            ['Homeoffice', true],
            ['Remote', true],
            ['', false],
            ['', false],
        ], $orte);
    }

    public function testDieSeiteHinterDemEndeIstLeer(): void
    {
        $leer = self::seite('leer.json');

        self::assertSame([], $leer['data']);
        self::assertIsArray($leer['meta'] ?? null);
        self::assertSame(100, $leer['meta']['current_page'] ?? null);
    }

    /**
     * @return array{data: list<mixed>, meta?: mixed}
     */
    public static function seite(string $datei): array
    {
        $json = json_decode((string) file_get_contents(self::VERZEICHNIS.'/'.$datei), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['data'] ?? null);
        self::assertTrue(array_is_list($json['data']));

        /** @var array{data: list<mixed>, meta?: mixed} $seite */
        $seite = $json;

        return $seite;
    }
}

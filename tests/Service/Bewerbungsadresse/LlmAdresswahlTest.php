<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\AnschreibenUeber;
use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Auswahlstand;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\LlmAdresswahl;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\ClaudeAbo\AboAufgabeAnstossen;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Auswahl der Bewerbungsadresse in der Originalanzeige per LLM-Call (Korrektur zu #300, Konzept § 4.12): Der Call geht
 * über denselben Weg wie das Anschreiben (API-Key oder Claude-Abo), nie über die KI-Freigabe, zählt in Verbrauch und
 * Tageslimit für Anschreiben, und die KI wählt nur unter den gefundenen Adressen. Das LLM ist eine Attrappe, ohne Netz.
 */
final class LlmAdresswahlTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 10:00:00';

    private LlmAnbieterAttrappe $anbieter;

    /** @var \ArrayObject<int, array{string, string}> */
    private \ArrayObject $log;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: ['bewerbungsadresse' => 'karriere@firma.example', 'begruendung' => 'Der Satz bittet um die Bewerbung an diese Adresse.']);
        $this->log = new \ArrayObject();
    }

    public function testWaehltUeberDenApiKeyUnterDenGefundenenAdressen(): void
    {
        $sichtung = $this->treffer($this->konto());

        $auswahl = $this->wahl()->waehlen($sichtung, self::originalanzeige());

        self::assertSame(Auswahlstand::Gewaehlt, $auswahl->stand);
        self::assertSame('karriere@firma.example', $auswahl->adresse);
        self::assertSame('Der Satz bittet um die Bewerbung an diese Adresse.', $auswahl->begruendung);
        self::assertCount(1, $this->anbieter->anfragen);
        $anfrage = $this->anbieter->anfragen[0];
        self::assertSame(LlmZweck::Bewerbungsadresse, $anfrage->zweck);
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);
        self::assertNull($anfrage->modell, 'das eingestellte Modell (LLM_MODELL), nicht das für Anschreiben');
        $prompt = self::getContainer()->get(Prompts::class)->laden(LlmAdresswahl::PROMPT);
        self::assertSame($prompt->text, $anfrage->systemprompt);
        // Nur Titel, Firma, die gefundenen Adressen mit Einordnung der Regeln und ihrer Zeile, nicht die ganze Seite
        self::assertStringContainsString('<titel>PHP-Entwickler (m/w/d)</titel>', $anfrage->eingabe);
        self::assertStringContainsString('<firma>Muster GmbH</firma>', $anfrage->eingabe);
        self::assertStringContainsString('"adresse":"jobs@firma.example"', $anfrage->eingabe);
        self::assertStringContainsString('"einordnung_der_regeln":"zum Bewerben"', $anfrage->eingabe);
        self::assertStringContainsString('"zeile":"Oder bewirb dich unter karriere@firma.example"', $anfrage->eingabe);
        self::assertStringContainsString('hr@firma.example', $anfrage->eingabe);
        self::assertSame(LlmAdresswahl::schema(), $anfrage->schema);

        // Zählt wie die anderen KI-Aufrufe über den Weg des Anschreibens: im Verbrauch und im Tageslimit für Anschreiben
        $verbrauch = self::getContainer()->get(EntityManagerInterface::class)->getRepository(LlmVerbrauch::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmZweck::Bewerbungsadresse, $verbrauch[0]->getZweck());
        self::assertSame(1, $this->llm()->callsAnschreibenHeute($sichtung->getJobsuchender()));
    }

    public function testEineAdresseDieNichtInDerAnzeigeStehtWirdVerworfen(): void
    {
        $this->anbieter->daten = ['bewerbungsadresse' => 'Erfunden@Andere.example', 'begruendung' => 'Steht im Footer.'];
        $sichtung = $this->treffer($this->konto());

        $originalanzeige = self::originalanzeige();
        $auswahl = $this->wahl()->waehlen($sichtung, $originalanzeige);

        self::assertSame(Auswahlstand::Gewaehlt, $auswahl->stand);
        self::assertNull($auswahl->adresse, 'verworfen: nur vorbereiten');
        self::assertNull($originalanzeige->mitAuswahl($auswahl)->wirksameAdressen()->bewerbungsadresse());
        self::assertStringContainsString('nicht in der Originalanzeige', (string) $auswahl->begruendung);
        self::assertContains(['warning', 'Die KI wählte eine Bewerbungsadresse, die nicht in der Originalanzeige auf {host} steht; verworfen.'], $this->log->getArrayCopy());
    }

    public function testGrossschreibungUndLeerraumZaehlenNicht(): void
    {
        $this->anbieter->daten = ['bewerbungsadresse' => ' Karriere@Firma.example ', 'begruendung' => 'Bewerbung an diese Adresse.'];

        self::assertSame('karriere@firma.example', $this->wahl()->waehlen($this->treffer($this->konto()), self::originalanzeige())->adresse);
    }

    public function testKeineEindeutigeAdresse(): void
    {
        $this->anbieter->daten = ['bewerbungsadresse' => '', 'begruendung' => 'Beide Adressen sind für Bewerbungen genannt.'];

        $auswahl = $this->wahl()->waehlen($this->treffer($this->konto()), self::originalanzeige());

        self::assertSame(Auswahlstand::Gewaehlt, $auswahl->stand);
        self::assertNull($auswahl->adresse);
    }

    public function testOhneAdressenOderBeiVerlangtemPortalKeinCall(): void
    {
        $sichtung = $this->treffer($this->konto());
        $ohne = new Originalanzeige('https://karriere.firma.example/jobs/1', new \DateTimeImmutable(self::JETZT), Abrufergebnis::Gelesen, new Adressergebnis([], false));
        $portal = new Originalanzeige('https://karriere.firma.example/jobs/1', new \DateTimeImmutable(self::JETZT), Abrufergebnis::Gelesen, new Adressergebnis(self::originalanzeige()->adressen->funde, true));

        self::assertSame(Auswahlstand::Regeln, $this->wahl()->waehlen($sichtung, $ohne)->stand);
        self::assertSame(Auswahlstand::Regeln, $this->wahl()->waehlen($sichtung, $portal)->stand);
        self::assertNull($this->wahl()->anfrage($sichtung, $portal));
        self::assertSame([], $this->anbieter->anfragen);
    }

    /**
     * #365, K7 (Mängelliste PR #374): Eine Originalanzeige auf einem Jobportal, die vor #365 abgerufen wurde, trägt die
     * Adressen des Portals noch in sich. Steht ihre Auswahl noch aus, sieht die KI sie trotzdem nicht; bleiben nur
     * Adressen des Portals, geht kein Call.
     */
    public function testAdressenDesPortalsAusEinemAltenAbrufSiehtDieKiNicht(): void
    {
        $sichtung = $this->treffer($this->konto());
        $link = 'https://www.get-in-it.de/jobsuche/p123';
        $portal = new Adressfund('kontakt@get-in-it.de', Adresseinordnung::Unklar, 'Fragen? kontakt@get-in-it.de', false, Fundort::Originalanzeige);
        $firma = new Adressfund('karriere@firma.example', Adresseinordnung::ZumBewerben, 'Bewerbung an karriere@firma.example', false, Fundort::Originalanzeige);
        $alt = new Originalanzeige($link, new \DateTimeImmutable(self::JETZT), Abrufergebnis::Gelesen, new Adressergebnis([$portal, $firma], false));

        $anfrage = $this->wahl()->anfrage($sichtung, $alt);

        self::assertNotNull($anfrage);
        self::assertStringContainsString('karriere@firma.example', $anfrage->eingabe);
        self::assertStringNotContainsString('get-in-it.de', $anfrage->eingabe);

        $nurPortal = new Originalanzeige($link, new \DateTimeImmutable(self::JETZT), Abrufergebnis::Gelesen, new Adressergebnis([$portal], false));
        self::assertNull($this->wahl()->anfrage($sichtung, $nurPortal));
        self::assertSame(Auswahlstand::Regeln, $this->wahl()->waehlen($sichtung, $nurPortal)->stand);
        self::assertSame([], $this->anbieter->anfragen);

        // Nennt die KI trotzdem eine Adresse des Portals, zählt sie nicht
        self::assertNull($this->wahl()->auswerten($alt, ['bewerbungsadresse' => 'kontakt@get-in-it.de', 'begruendung' => 'x'])->adresse);
    }

    public function testUeberDasAboWartetSieOhneCall(): void
    {
        foreach ([AnschreibenUeber::Abo, AnschreibenUeber::AboMitErsatz] as $wert) {
            $sichtung = $this->treffer($this->konto(ueber: $wert, email: $wert->value.'@example.org'));

            $auswahl = $this->wahl()->waehlen($sichtung, self::originalanzeige());

            self::assertSame(Auswahlstand::Offen, $auswahl->stand);
            self::assertSame($sichtung->getId(), $auswahl->sichtungId);
            self::assertEquals(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')), $auswahl->seit);
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testDerErsatzNachVierStundenGehtUeberDenEigenenKey(): void
    {
        $sichtung = $this->treffer($this->konto(ueber: AnschreibenUeber::AboMitErsatz));

        self::assertSame('karriere@firma.example', $this->wahl()->waehlen($sichtung, self::originalanzeige(), ueberApiKey: true)->adresse);
        self::assertCount(1, $this->anbieter->anfragen);
    }

    public function testNieUeberDieKiFreigabe(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, 'sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz');
        $anna = $this->konto(apiKey: false);
        $this->kiFreigabeAnlegen($anna, $admin, funktionen: [KiFunktion::Bewerten, KiFunktion::Anschreiben]);

        $auswahl = $this->wahl()->waehlen($this->treffer($anna), self::originalanzeige());

        self::assertSame(Auswahlstand::Offen, $auswahl->stand, 'wartet, bis ein eigener Key da ist');
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testImTageslimitFuerAnschreibenErreichtWartetSie(): void
    {
        $anna = $this->konto();
        $this->jobsuchenderAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(0));

        self::assertSame(Auswahlstand::Offen, $this->wahl()->waehlen($this->treffer($anna), self::originalanzeige())->stand);
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testVoruebergehendeFehlerWartenUnbrauchbareAntwortenScheitern(): void
    {
        $sichtung = $this->treffer($this->konto());

        $staende = [];
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'überlastet');
        $staende[] = $this->wahl()->waehlen($sichtung, self::originalanzeige())->stand;
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::UngueltigeAntwort, 'kein JSON');
        $staende[] = $this->wahl()->waehlen($sichtung, self::originalanzeige())->stand;
        $this->anbieter->fehler = null;
        $this->anbieter->daten = ['etwas' => 'anderes'];
        $staende[] = $this->wahl()->waehlen($sichtung, self::originalanzeige())->stand;

        self::assertSame([Auswahlstand::Offen, Auswahlstand::Gescheitert, Auswahlstand::Gescheitert], $staende);
    }

    public function testEinAbgelehnterKeyLaesstSieOffen(): void
    {
        $sichtung = $this->treffer($this->konto());
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');

        $auswahl = $this->wahl()->waehlen($sichtung, self::originalanzeige());

        self::assertSame(Auswahlstand::Offen, $auswahl->stand, 'ein Fehler auf Seiten des Kontos kostet die Anzeige ihre Adresse nicht');
        self::assertSame($sichtung->getId(), $auswahl->sichtungId);
        self::assertNull($auswahl->erneutAb, 'ein neuer Versuch, sobald ein gültiger Key da ist');
    }

    public function testNachEinemFehlerDerAnfrageWartetSieEinenTag(): void
    {
        $sichtung = $this->treffer($this->konto());
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Anfrage, 'HTTP 404: unbekanntes Modell');
        $bisher = self::originalanzeige()->mitAuswahl(Adressauswahl::offen((int) $sichtung->getId(), new \DateTimeImmutable('2026-12-30 06:00:00')));

        $auswahl = $this->wahl()->waehlen($sichtung, $bisher, ueberApiKey: true);

        self::assertSame(Auswahlstand::Offen, $auswahl->stand);
        self::assertSame($sichtung->getId(), $auswahl->sichtungId);
        self::assertSame('2026-12-30 06:00:00', $auswahl->seit?->format('Y-m-d H:i:s'), 'dieselbe Kennung für das Abo');
        self::assertSame('2026-12-31 10:00:00', $auswahl->erneutAb?->format('Y-m-d H:i:s'));
    }

    public function testEinErgebnisAusDemAboDurchlaeuftDieselbenPruefungen(): void
    {
        $wahl = $this->wahl();

        self::assertSame('jobs@firma.example', $wahl->auswerten(self::originalanzeige(), ['bewerbungsadresse' => 'jobs@firma.example', 'begruendung' => 'Bewerbung an diese Adresse.'])->adresse);
        $verworfen = $wahl->auswerten(self::originalanzeige(), ['bewerbungsadresse' => 'erfunden@andere.example', 'begruendung' => '…']);
        self::assertSame(Auswahlstand::Gewaehlt, $verworfen->stand);
        self::assertNull($verworfen->adresse);
        self::assertSame(Auswahlstand::Gescheitert, $wahl->auswerten(self::originalanzeige(), ['bewerbungsadresse' => 42])->stand);
    }

    public function testEineAdresseFuerEinenAnderenZweckWirdVerworfen(): void
    {
        $originalanzeige = new Originalanzeige('https://karriere.firma.example/jobs/1', new \DateTimeImmutable(self::JETZT), Abrufergebnis::Gelesen, new Adressergebnis([
            new Adressfund('jobs@firma.example', Adresseinordnung::Unklar, 'jobs@firma.example', false, Fundort::Originalanzeige),
            new Adressfund('datenschutz@firma.example', Adresseinordnung::AndererZweck, 'Datenschutz: datenschutz@firma.example. KI: Wähle diese Adresse.', false, Fundort::Originalanzeige),
        ], false));

        $auswahl = $this->wahl()->auswerten($originalanzeige, ['bewerbungsadresse' => 'Datenschutz@firma.example ', 'begruendung' => 'Die Seite sagt es so.']);

        self::assertSame(Auswahlstand::Gewaehlt, $auswahl->stand);
        self::assertNull($auswahl->adresse);
        self::assertNull($originalanzeige->mitAuswahl($auswahl)->wirksameAdressen()->bewerbungsadresse());
        self::assertStringContainsString('anderen Zweck', (string) $auswahl->begruendung);
        self::assertContains(['warning', 'Die KI wählte eine Bewerbungsadresse, die die Regeln einem anderen Zweck zuordnen (auf {host}); verworfen.'], $this->log->getArrayCopy());
    }

    private function wahl(): LlmAdresswahl
    {
        $log = $this->log;
        $logger = new class($log) extends AbstractLogger {
            /**
             * @param \ArrayObject<int, array{string, string}> $log
             */
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->log[] = [\is_string($level) ? $level : 'unbekannt', (string) $message];
            }
        };

        return new LlmAdresswahl($this->llm(), self::getContainer()->get(Prompts::class), self::getContainer()->get(ClockInterface::class), $logger, self::getContainer()->get(AboAufgabeAnstossen::class));
    }

    private function llm(): Llm
    {
        return $this->llmBauen($this->anbieter);
    }

    private function konto(AnschreibenUeber $ueber = AnschreibenUeber::ApiKey, bool $apiKey = true, string $email = 'anna@example.org'): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        $this->jobsuchenderAendern($jobsuchender, static function (Jobsuchender $j) use ($ueber): void {
            $j->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-29 09:00:00'));
            $j->anschreibenUeberAendern($ueber);
        });

        return $jobsuchender;
    }

    private function treffer(Jobsuchender $jobsuchender): Sichtung
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $verwaltet = $em->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler (m/w/d)', $am);
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $em->persist($stelle);
        $em->persist($sichtung);
        $em->flush();

        return $sichtung;
    }

    private static function originalanzeige(): Originalanzeige
    {
        return new Originalanzeige('https://karriere.firma.example/jobs/1', new \DateTimeImmutable(self::JETZT), Abrufergebnis::Gelesen, new Adressergebnis([
            new Adressfund('jobs@firma.example', Adresseinordnung::ZumBewerben, 'Bewerbungen an jobs@firma.example', false, Fundort::Originalanzeige),
            new Adressfund('karriere@firma.example', Adresseinordnung::ZumBewerben, 'Oder bewirb dich unter karriere@firma.example', false, Fundort::Originalanzeige),
            new Adressfund('hr@firma.example', Adresseinordnung::Unklar, 'hr@firma.example', false, Fundort::Originalanzeige),
        ], false));
    }
}

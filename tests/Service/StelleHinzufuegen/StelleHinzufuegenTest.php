<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\RemoteModus;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Stellenansicht;
use App\Entity\StellenOrt;
use App\Entity\Suchprofil;
use App\Message\StellenSichten;
use App\Message\TrefferBewerten;
use App\MessageHandler\TrefferBewertenMessageHandler;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\Llm;
use App\Service\Sichtung\ManuellAufnehmen;
use App\Service\Sichtung\Sichten;
use App\Service\StelleHinzufuegen\StelleHinzufuegen;
use App\Service\StelleHinzufuegen\StellenAngaben;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Bestätigen einer Stelle per Text (Konzept § 4.3 „Manuell“, F8): Anzeige mit Quelle „manuell“, normale Zuordnung
 * über Firma + Titel, geocodierte Orte; die Sichtung des Jobsuchenden wird dauerhaft Treffer bei „Neu“ wie bei
 * „trotzdem aufnehmen“ und wird bewertet.
 */
final class StelleHinzufuegenTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-10 14:00:00';

    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->geocoder = new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766));
    }

    public function testLegtEineNeueStelleMitEinerAnzeigeDerQuelleManuellAn(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $sichtung = $this->hinzufuegen($anna, new StellenAngaben(
            'Muster GmbH',
            'PHP-Entwickler (m/w/d)',
            ['82377 Penzberg', 'München'],
            "## Aufgaben\n\nSymfony.",
            'https://example.org/jobs/42',
        ));

        $this->em()->clear();
        $stellen = $this->em()->getRepository(Stelle::class)->findAll();
        self::assertCount(1, $stellen);
        $stelle = $stellen[0];
        self::assertSame($sichtung->getStelle()->getId(), $stelle->getId());
        // Die Stelle, wie Anna sie sieht; die Anzeige ist privat (ADR 0007, E6)
        $stelle = $stelle->fuer($anna);
        self::assertSame('Muster GmbH', $stelle->getFirma());
        self::assertSame('PHP-Entwickler (m/w/d)', $stelle->getTitel());
        self::assertSame("## Aufgaben\n\nSymfony.", $stelle->getBeschreibung());
        self::assertNull($stelle->getNichtMehrAusgeschriebenSeit());

        $anzeigen = $stelle->getAnzeigen();
        self::assertCount(1, $anzeigen);
        self::assertSame(StelleHinzufuegen::QUELLE, $anzeigen[0]->getQuelle());
        self::assertSame('manuell', $anzeigen[0]->getQuelle());
        self::assertSame('https://example.org/jobs/42', $anzeigen[0]->getUrl());
        self::assertNotSame('', $anzeigen[0]->getExterneId());
        self::assertTrue($anzeigen[0]->istAktiv());
    }

    public function testOrteWerdenGeocodiertUndEinePlzWirdAbgetrennt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $sichtung = $this->hinzufuegen($anna, $this->angaben(orte: ['82377 Penzberg', 'München']));

        self::assertSame(['82377 Penzberg', 'München'], $this->geocoder->anfragen);
        $orte = $this->orte($sichtung->getStellenansicht());
        self::assertSame([['Penzberg', '82377', 47.7529, 11.3766], ['München', null, 47.7529, 11.3766]], $orte);
    }

    public function testOrteEinerManuellenAnzeigeWerdenNurInDeutschlandGesucht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $this->hinzufuegen($anna, $this->angaben(orte: ['London', 'München']));

        self::assertSame(['London', 'München'], $this->geocoder->anfragen);
        self::assertSame([], $this->geocoder->weltweit, 'Manuelle Anzeigen suchen nicht weltweit (nur Arbeitnow, #231)');
    }

    public function testOrtOhneTrefferBeimGeocodingBleibtOhneKoordinaten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();

        $sichtung = $this->hinzufuegen($anna, $this->angaben(orte: ['Xyzzy']));

        self::assertSame([['Xyzzy', null, null, null]], $this->orte($sichtung->getStellenansicht()));
    }

    public function testZweiAnzeigenDesselbenJobsuchendenSindZweiAnzeigen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $erste = $this->hinzufuegen($anna, $this->angaben());
        $zweite = $this->hinzufuegen($anna, $this->angaben());

        self::assertSame($erste->getId(), $zweite->getId(), 'dieselbe Stelle, dieselbe Sichtung');
        $this->em()->clear();
        self::assertCount(2, $this->em()->getRepository(Anzeige::class)->findAll(), 'die externe ID ist jedes Mal neu');
    }

    public function testHaengtDieAnzeigeAnEineBekannteBaStelleAn(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $baStelle = $this->baStelleAnlegen();

        $sichtung = $this->hinzufuegen($anna, new StellenAngaben(
            'Muster',
            'PHP-Entwickler',
            ['München'],
            'Text aus der Anzeige',
            null,
        ));

        self::assertSame($baStelle->getId(), $sichtung->getStelle()->getId());
        $this->em()->clear();
        self::assertCount(1, $this->em()->getRepository(Stelle::class)->findAll(), 'keine neue Stelle');
        $stelle = $this->em()->find(Stelle::class, $baStelle->getId());
        self::assertNotNull($stelle);
        self::assertSame('Muster GmbH', $stelle->getFirma(), 'Firma und Titel der Stelle bleiben');
        self::assertSame('PHP-Entwickler (m/w/d)', $stelle->getTitel());
        self::assertSame('Beschreibung der BA', $stelle->getBeschreibung(), 'eine bekannte Beschreibung bleibt');
        self::assertSame(['ba'], array_map(static fn (Anzeige $a): string => $a->getQuelle(), $stelle->getAnzeigen()), 'für alle gilt nur die BA-Anzeige');
        $fuerAnna = $stelle->fuer($anna);
        self::assertSame('Muster GmbH', $fuerAnna->getFirma());
        self::assertSame('Beschreibung der BA', $fuerAnna->getBeschreibung());
        self::assertSame(['ba', 'manuell'], array_map(static fn (Anzeige $a): string => $a->getQuelle(), $fuerAnna->getAnzeigen()));
        self::assertSame(['Penzberg', 'München'], array_map(static fn (array $o): string => $o[0], $this->orte($fuerAnna)), 'Ort für Anna ergänzt');
    }

    public function testDieSichtungWirdDauerhaftTrefferBeiNeu(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        // Ein aktives Suchprofil, das die Stelle nicht durchlässt
        $this->suchprofilAnlegen($anna, 'Java');

        $sichtung = $this->hinzufuegen($anna, $this->angaben());

        self::assertTrue($sichtung->istTreffer());
        self::assertTrue($sichtung->istManuellAufgenommen());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertCount(1, $sichtung->getVerlauf());
        self::assertSame($anna->getId(), $sichtung->getJobsuchender()->getId());
        self::assertFalse($sichtung->erfuelltSuchprofile());

        // Neues Sichten ändert daran nichts
        $sichtungId = $sichtung->getId();
        self::getContainer()->get(Sichten::class)->alleSichten($anna);
        $this->em()->clear();
        $nachher = $this->em()->find(Sichtung::class, $sichtungId);
        self::assertNotNull($nachher);
        self::assertTrue($nachher->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $nachher->getBewerbungsstand());
    }

    public function testEineGescheiterteSichtungDerBekanntenStelleWirdManuellAufgenommen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, 'Java');
        $baStelle = $this->baStelleAnlegen();
        self::getContainer()->get(Sichten::class)->stellenSichten([(int) $baStelle->getId()]);
        $vorher = $this->em()->getRepository(Sichtung::class)->findOneBy(['stelle' => $baStelle->getId()]);
        self::assertNotNull($vorher);
        self::assertFalse($vorher->istTreffer());

        $sichtung = $this->hinzufuegen($anna, $this->angaben(firma: 'Muster', titel: 'PHP-Entwickler'));

        self::assertSame($vorher->getId(), $sichtung->getId(), 'dieselbe Sichtung');
        self::assertTrue($sichtung->istTreffer());
        self::assertTrue($sichtung->istManuellAufgenommen());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
    }

    public function testEinTrefferAbInteressantBehaeltSeinenStand(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $erste = $this->hinzufuegen($anna, $this->angaben());
        $erste->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable());
        $this->em()->flush();

        $zweite = $this->hinzufuegen($anna, $this->angaben());

        self::assertSame($erste->getId(), $zweite->getId());
        self::assertSame(Bewerbungsstand::Beworben, $zweite->getBewerbungsstand());
    }

    public function testMitGueltigemApiKeyWirdDerTrefferBewertet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->em()->persist(new Kandidatenprofil($anna, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable('2026-12-01')));
        $this->em()->flush();
        $this->apiKeyHinterlegen($anna);

        $sichtung = $this->hinzufuegen($anna, $this->angaben());

        $nachrichten = $this->asyncNachrichten(TrefferBewerten::class);
        self::assertSame([$sichtung->getId()], array_map(static fn (TrefferBewerten $n): int => $n->sichtungId, $nachrichten));

        $anbieter = $this->bewertenImWorker($nachrichten);

        self::assertCount(1, $anbieter->anfragen);
        self::assertSame([self::TEST_API_KEY], $anbieter->apiKeys);
        $bewertungen = $this->em()->getRepository(Bewertung::class)->findAll();
        self::assertCount(1, $bewertungen);
        self::assertSame($sichtung->getId(), $bewertungen[0]->getSichtung()->getId());
        self::assertSame(81, $bewertungen[0]->getScore());
    }

    public function testOhneApiKeyWirdNichtBewertet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->em()->persist(new Kandidatenprofil($anna, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable('2026-12-01')));
        $this->em()->flush();

        $sichtung = $this->hinzufuegen($anna, $this->angaben());

        self::assertTrue($sichtung->istTreffer());
        $anbieter = $this->bewertenImWorker($this->asyncNachrichten(TrefferBewerten::class));

        self::assertSame([], $anbieter->anfragen, 'kein Call');
        self::assertSame([], $this->em()->getRepository(Bewertung::class)->findAll());
    }

    public function testDieStelleWirdNachDemZuordnenFuerAlleGesichtet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $sichtung = $this->hinzufuegen($anna, $this->angaben());

        $nachrichten = $this->asyncNachrichten(StellenSichten::class);
        self::assertCount(1, $nachrichten);
        self::assertSame([$sichtung->getStelle()->getId()], $nachrichten[0]->stellenIds);
    }

    public function testAndereJobsuchendeBekommenKeinenManuellAufgenommenenTreffer(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($ben, 'Java');
        // Andere sichten die Stelle nur, weil sie auch eine Anzeige einer anderen Quelle hat (ADR 0007, E6)
        $this->baStelleAnlegen();

        $sichtung = $this->hinzufuegen($anna, $this->angaben());
        // Das Sichten nach dem Zuordnen im Worker
        self::getContainer()->get(Sichten::class)->stellenSichten([(int) $sichtung->getStelle()->getId()]);

        $this->em()->clear();
        $vonBen = $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $ben->getId()]);
        self::assertNotNull($vonBen, 'Ben sichtet die Stelle mit seinen Suchprofilen');
        self::assertFalse($vonBen->istTreffer());
        self::assertFalse($vonBen->istManuellAufgenommen());
        $vonAnna = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertNotNull($vonAnna);
        self::assertTrue($vonAnna->istTreffer(), 'Annas Treffer bleibt');
    }

    /**
     * @param list<TrefferBewerten> $nachrichten
     */
    private function bewertenImWorker(array $nachrichten): LlmAnbieterAttrappe
    {
        $anbieter = new LlmAnbieterAttrappe(daten: [
            'score' => 81,
            'begruendung' => 'Symfony direkt gefragt.',
            'pro' => ['Symfony'],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ]);
        self::getContainer()->set(Llm::class, $this->llmBauen($anbieter));
        $handler = self::getContainer()->get(TrefferBewertenMessageHandler::class);
        foreach ($nachrichten as $nachricht) {
            $handler($nachricht);
        }

        return $anbieter;
    }

    private function hinzufuegen(Jobsuchender $jobsuchender, StellenAngaben $angaben): Sichtung
    {
        $container = self::getContainer();

        return (new StelleHinzufuegen(
            $this->geocoder,
            $container->get(Zuordnung::class),
            $container->get(Sichten::class),
            $container->get(ManuellAufnehmen::class),
            $container->get(MessageBusInterface::class),
        ))->hinzufuegen($this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender, $angaben);
    }

    /**
     * @param list<string> $orte
     */
    private function angaben(string $firma = 'Muster GmbH', string $titel = 'PHP-Entwickler (m/w/d)', array $orte = ['München']): StellenAngaben
    {
        return new StellenAngaben($firma, $titel, $orte, 'Wir suchen dich.', null);
    }

    private function baStelleAnlegen(): Stelle
    {
        $ergebnis = self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: '10001-1000000001-S',
            firma: 'Muster GmbH',
            titel: 'PHP-Entwickler (m/w/d)',
            orte: [new NormalisierterOrt('Penzberg', '82377', 47.7529, 11.3766)],
            url: 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1000000001-S',
            beschreibung: 'Beschreibung der BA',
        ));

        return $ergebnis->stelle();
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $keyword): void
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Nur '.$keyword;
        $angaben->keywords = [$keyword];
        $angaben->remoteModus = RemoteModus::NurRemote;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable());
        $suchprofil->aendern($angaben, new \DateTimeImmutable());
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    /**
     * @return list<array{string, ?string, ?float, ?float}>
     */
    private function orte(Stellenansicht $stelle): array
    {
        return array_map(
            static fn (StellenOrt $ort): array => [$ort->getLabel(), $ort->getPlz(), $ort->getLat(), $ort->getLon()],
            $stelle->getOrte(),
        );
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

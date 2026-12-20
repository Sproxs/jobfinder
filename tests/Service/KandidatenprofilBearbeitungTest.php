<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Message\NeuesSichten;
use App\Repository\KandidatenprofilRepository;
use App\Service\Geocoding\Geocodierung;
use App\Service\Kandidatenprofil\KandidatenprofilSperre;
use App\Service\Kandidatenprofil\KandidatenprofilVerschluesselung;
use App\Service\KandidatenprofilBearbeitung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\KandidatenprofilRoh;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

final class KandidatenprofilBearbeitungTest extends KernelTestCase
{
    use AsyncNachrichten;
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use KandidatenprofilRoh;

    private EntityManagerInterface $em;
    private KandidatenprofilRepository $repository;
    private GeocoderAttrappe $geocoder;
    private MockClock $uhr;
    private KandidatenprofilBearbeitung $bearbeitung;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(KandidatenprofilRepository::class);
        $this->geocoder = new GeocoderAttrappe();
        $this->uhr = new MockClock('2026-11-24 10:00:00');
        $this->bearbeitung = new KandidatenprofilBearbeitung($this->repository, $this->geocoder, $this->em, $this->uhr, self::getContainer()->get(MessageBusInterface::class), self::getContainer()->get(KandidatenprofilVerschluesselung::class));
    }

    private function ohneServerSchluessel(): KandidatenprofilBearbeitung
    {
        return new KandidatenprofilBearbeitung($this->repository, $this->geocoder, $this->em, $this->uhr, self::getContainer()->get(MessageBusInterface::class), new KandidatenprofilVerschluesselung(new ApiKeyVerschluesselung('')));
    }

    public function testLebenslaufUndPrioritaetenStehenVerschluesseltInDerDatenbank(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->speichern($jobsuchender, 'Fachinformatiker, Symfony', 'Hybrid, Produktfirma', '');

        $roh = $this->kandidatenprofilRoh($jobsuchender);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['lebenslauf']);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['prioritaeten']);
        self::assertStringNotContainsString('Fachinformatiker', $roh['lebenslauf']);
        self::assertStringNotContainsString('Produktfirma', $roh['prioritaeten']);

        // Mit dem Schlüssel und dem Verfahren des API-Keys (ADR 0006) lesbar
        $apiKey = self::getContainer()->get(ApiKeyVerschluesselung::class);
        self::assertSame('Fachinformatiker, Symfony', $apiKey->entschluesseln(substr($roh['lebenslauf'], \strlen('verschluesselt:v1:'))));
        self::assertSame('Hybrid, Produktfirma', $apiKey->entschluesseln(substr($roh['prioritaeten'], \strlen('verschluesselt:v1:'))));
    }

    public function testAuchLeereFelderStehenVerschluesseltDa(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'Lebenslauf aus dem PDF');

        $roh = $this->kandidatenprofilRoh($jobsuchender);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['lebenslauf']);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['prioritaeten']);
        $this->em->clear();
        self::assertSame('', $this->bearbeitung->laden($this->neuLaden($jobsuchender))?->getPrioritaeten());
    }

    public function testUnveraendertesProfilWirdNichtNeuVerschluesselt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->bearbeitung->speichern($jobsuchender, 'Lebenslauf', 'Prioritäten', '');
        $vorher = $this->kandidatenprofilRoh($jobsuchender);
        $this->em->clear();

        $this->uhr->modify('+1 hour');
        $this->bearbeitung->speichern($this->neuLaden($jobsuchender), 'Lebenslauf', 'Prioritäten', '');

        self::assertSame($vorher, $this->kandidatenprofilRoh($jobsuchender));
    }

    public function testAenderungVerschluesseltNeu(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->bearbeitung->speichern($jobsuchender, 'Lebenslauf', 'Prioritäten', '');
        $vorher = $this->kandidatenprofilRoh($jobsuchender);
        $this->em->clear();

        $this->bearbeitung->speichern($this->neuLaden($jobsuchender), 'Lebenslauf mit Zusatz', 'Prioritäten', '');
        $this->em->clear();

        $nachher = $this->kandidatenprofilRoh($jobsuchender);
        self::assertNotSame($vorher['lebenslauf'], $nachher['lebenslauf']);
        self::assertStringNotContainsString('Zusatz', $nachher['lebenslauf']);
        self::assertSame('Lebenslauf mit Zusatz', $this->bearbeitung->laden($this->neuLaden($jobsuchender))?->getLebenslauf());
    }

    public function testAltbestandImKlartextWirdGelesenUndBeimNaechstenSpeichernVerschluesselt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->kandidatenprofilRohSchreiben($jobsuchender, 'Lebenslauf von früher', 'Prioritäten von früher');

        $profil = $this->bearbeitung->laden($jobsuchender);
        self::assertTrue($profil?->istEntschluesselbar());
        self::assertSame('Lebenslauf von früher', $profil->getLebenslauf());
        self::assertSame('Prioritäten von früher', $profil->getPrioritaeten());
        self::assertNull($this->bearbeitung->sperre($jobsuchender));

        // Auch ohne inhaltliche Änderung; „geändert am“ zählt dabei nicht weiter
        $this->bearbeitung->speichern($jobsuchender, 'Lebenslauf von früher', 'Prioritäten von früher', '');
        $this->em->clear();

        $roh = $this->kandidatenprofilRoh($jobsuchender);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['lebenslauf']);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['prioritaeten']);
        self::assertSame('2026-11-24 10:00:00', $roh['geaendert_am']);
        self::assertSame('Lebenslauf von früher', $this->bearbeitung->laden($this->neuLaden($jobsuchender))?->getLebenslauf());
    }

    public function testNurGeladenerAltbestandWirdNichtGeschrieben(): void
    {
        // Sonst überschriebe z. B. der Worker beim Bewerten eine gleichzeitige Änderung mit seinem älteren Stand
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->kandidatenprofilRohSchreiben($jobsuchender, 'Lebenslauf von früher', 'Prioritäten von früher');
        $vorher = $this->kandidatenprofilRoh($jobsuchender);

        self::assertSame('Lebenslauf von früher', $this->bearbeitung->laden($jobsuchender)?->getLebenslauf());
        $this->em->flush();

        self::assertSame($vorher, $this->kandidatenprofilRoh($jobsuchender));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function nichtEntschluesselbar(): iterable
    {
        yield 'Lebenslauf' => [true, false];
        yield 'Prioritäten' => [false, true];
        yield 'beide' => [true, true];
    }

    #[DataProvider('nichtEntschluesselbar')]
    public function testNichtEntschluesselbaresProfilIstGesperrtUndWirdNichtUeberschrieben(bool $lebenslaufFremd, bool $prioritaetenFremd): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->bearbeitung->speichern($jobsuchender, 'Mein Lebenslauf', 'Meine Prioritäten', '');
        $roh = $this->kandidatenprofilRoh($jobsuchender);
        $this->kandidatenprofilRohSchreiben(
            $jobsuchender,
            $lebenslaufFremd ? self::mitAnderemSchluesselVerschluesselt('Mein Lebenslauf') : $roh['lebenslauf'],
            $prioritaetenFremd ? self::mitAnderemSchluesselVerschluesselt('Meine Prioritäten') : $roh['prioritaeten'],
        );
        $vorher = $this->kandidatenprofilRoh($jobsuchender);
        $this->em->clear();
        $jobsuchender = $this->neuLaden($jobsuchender);

        $profil = $this->bearbeitung->laden($jobsuchender);
        self::assertFalse($profil?->istEntschluesselbar());
        self::assertSame('', $profil->getLebenslauf(), 'nie Geheimtext und nie nur die Hälfte');
        self::assertSame('', $profil->getPrioritaeten());
        self::assertSame(KandidatenprofilSperre::NichtEntschluesselbar, $this->bearbeitung->sperre($jobsuchender));

        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $ergebnis = $this->bearbeitung->speichern($jobsuchender, 'überschrieben', 'überschrieben', 'Penzberg');
        self::assertFalse($ergebnis->inhaltGespeichert);
        self::assertFalse($this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'aus dem PDF'));
        $this->em->flush();
        $this->em->clear();

        self::assertSame($vorher, $this->kandidatenprofilRoh($jobsuchender), 'Gespeichertes bleibt Byte für Byte');
        self::assertSame('Penzberg', $this->neuLaden($jobsuchender)->getWohnortLabel(), 'der Wohnort lässt sich weiter ändern');
    }

    public function testOhneServerSchluesselWirdNichtsGespeichertUndNichtsUeberschrieben(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $ohneSchluessel = $this->ohneServerSchluessel();

        // Noch kein Kandidatenprofil: Es entsteht auch keines
        self::assertSame(KandidatenprofilSperre::SchluesselFehlt, $ohneSchluessel->sperre($jobsuchender));
        $ergebnis = $ohneSchluessel->speichern($jobsuchender, 'Lebenslauf', 'Prioritäten', '');
        self::assertFalse($ergebnis->inhaltGespeichert);
        self::assertFalse($ohneSchluessel->lebenslaufErsetzen($jobsuchender, 'aus dem PDF'));
        self::assertSame(0, $this->repository->count([]));

        // Altbestand im Klartext bleibt lesbar und unberührt
        $this->kandidatenprofilRohSchreiben($jobsuchender, 'Lebenslauf von früher', 'Prioritäten von früher');
        $vorher = $this->kandidatenprofilRoh($jobsuchender);
        self::assertSame(KandidatenprofilSperre::SchluesselFehlt, $ohneSchluessel->sperre($jobsuchender));
        self::assertSame('Lebenslauf von früher', $ohneSchluessel->laden($jobsuchender)?->getLebenslauf());
        self::assertFalse($ohneSchluessel->speichern($jobsuchender, 'überschrieben', 'überschrieben', '')->inhaltGespeichert);
        self::assertSame($vorher, $this->kandidatenprofilRoh($jobsuchender));
    }

    public function testMitServerSchluesselUndLesbaremProfilGibtEsKeineSperre(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        self::assertNull($this->bearbeitung->sperre($jobsuchender));
        self::assertTrue($this->bearbeitung->speichern($jobsuchender, 'Lebenslauf', '', '')->inhaltGespeichert);
        self::assertNull($this->bearbeitung->sperre($jobsuchender));
        self::assertTrue($this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'neu'));
    }

    public function testOhneGespeichertesProfilGibtEsKeines(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        self::assertNull($this->bearbeitung->laden($jobsuchender));
        self::assertSame(0, $this->repository->count([]));
    }

    public function testSpeichertLebenslaufUndPrioritaeten(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->speichern($jobsuchender, 'Fachinformatiker, Symfony', 'Hybrid, Produktfirma', '');
        $this->em->clear();

        $profil = $this->repository->findOneBy(['jobsuchender' => $jobsuchender->getId()]);
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('Fachinformatiker, Symfony', $profil->getLebenslauf());
        self::assertSame('Hybrid, Produktfirma', $profil->getPrioritaeten());
        self::assertSame('2026-11-24 10:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testZweitesSpeichernAendertDasselbeProfil(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->speichern($jobsuchender, 'alt', 'alt', '');
        $this->uhr->modify('+1 hour');
        $this->bearbeitung->speichern($jobsuchender, 'neu', 'neu', '');
        $this->em->clear();

        self::assertSame(1, $this->repository->count([]));
        $profil = $this->bearbeitung->laden($this->neuLaden($jobsuchender));
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('neu', $profil->getLebenslauf());
        self::assertSame('2026-11-24 11:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testGefundenerWohnortWirdMitKoordinatenGespeichert(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', '  Penzberg ');
        $this->em->clear();

        self::assertSame(['Penzberg'], $this->geocoder->anfragen);
        self::assertTrue($ergebnis->wohnort?->istBekannt());
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertSame('Penzberg', $gespeichert->getWohnortLabel());
        self::assertSame(47.7529, $gespeichert->getWohnortLat());
        self::assertSame(11.3766, $gespeichert->getWohnortLon());
        self::assertTrue($gespeichert->istWohnortBekannt());
    }

    public function testWohnortWirdNurInDeutschlandGesucht(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->speichern($jobsuchender, '', '', 'Penzberg');

        self::assertSame(['Penzberg'], $this->geocoder->anfragen);
        self::assertSame([], $this->geocoder->weltweit, 'Der Wohnort sucht nicht weltweit (nur Arbeitnow, #231)');
    }

    public function testNichtGefundenerWohnortBehaeltDieEingabeOhneKoordinaten(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->bearbeitung->speichern($jobsuchender, '', '', 'Penzberg');
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', 'Xyzzy');
        $this->em->clear();

        self::assertFalse($ergebnis->wohnort?->istBekannt());
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertSame('Xyzzy', $gespeichert->getWohnortLabel());
        self::assertNull($gespeichert->getWohnortLat());
        self::assertNull($gespeichert->getWohnortLon());
        self::assertFalse($gespeichert->istWohnortBekannt());
    }

    public function testTechnischerFehlerLaesstDenWohnortUnbekannt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::fehler();

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', 'Penzberg');
        $this->em->clear();

        self::assertTrue($ergebnis->wohnort?->istFehler);
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertSame('Penzberg', $gespeichert->getWohnortLabel());
        self::assertFalse($gespeichert->istWohnortBekannt());
    }

    public function testLeererWohnortLoeschtIhnOhneAnfrage(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->bearbeitung->speichern($jobsuchender, '', '', 'Penzberg');
        $this->geocoder->anfragen = [];

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, '', '', '   ');
        $this->em->clear();

        self::assertNull($ergebnis->wohnort);
        self::assertSame([], $this->geocoder->anfragen);
        $gespeichert = $this->neuLaden($jobsuchender);
        self::assertNull($gespeichert->getWohnortLabel());
        self::assertNull($gespeichert->getWohnortLat());
        self::assertNull($gespeichert->getWohnortLon());
    }

    /**
     * Bewertungen veralten nur, wenn sich Lebenslauf oder Prioritäten ändern (Konzept § 4.6); nur dann zählt
     * „geändert am“ weiter, sonst zeigte die Trefferliste nach jedem Speichern des Wohnorts den Hinweis
     * „Kandidatenprofil seit X Bewertungen geändert“.
     */
    public function testOhneAenderungAnLebenslaufUndPrioritaetenBleibtGeaendertAm(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->bearbeitung->speichern($jobsuchender, 'Lebenslauf', 'Hybrid', '');
        $this->uhr->modify('+1 hour');

        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->bearbeitung->speichern($jobsuchender, 'Lebenslauf', 'Hybrid', 'Penzberg');
        $this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'Lebenslauf');
        $this->em->clear();

        $profil = $this->bearbeitung->laden($this->neuLaden($jobsuchender));
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('2026-11-24 10:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));

        $this->uhr->modify('+1 hour');
        $this->bearbeitung->speichern($jobsuchender, 'Lebenslauf', 'Remote', 'Penzberg');
        $this->em->clear();

        $profil = $this->bearbeitung->laden($this->neuLaden($jobsuchender));
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('2026-11-24 12:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
    }

    public function testLebenslaufErsetzenLaesstPrioritaetenUndWohnortStehen(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->bearbeitung->speichern($jobsuchender, 'alter Lebenslauf', 'Hybrid', 'Penzberg');
        $this->geocoder->anfragen = [];
        $this->uhr->modify('+1 hour');

        $this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'Lebenslauf aus dem PDF');
        $this->em->clear();

        self::assertSame([], $this->geocoder->anfragen);
        self::assertSame(1, $this->repository->count([]));
        $gespeichert = $this->neuLaden($jobsuchender);
        $profil = $this->bearbeitung->laden($gespeichert);
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('Lebenslauf aus dem PDF', $profil->getLebenslauf());
        self::assertSame('Hybrid', $profil->getPrioritaeten());
        self::assertSame('2026-11-24 11:00:00', $profil->getGeaendertAm()->format('Y-m-d H:i:s'));
        self::assertSame('Penzberg', $gespeichert->getWohnortLabel());
        self::assertSame(47.7529, $gespeichert->getWohnortLat());
    }

    public function testLebenslaufErsetzenLegtFehlendesProfilAn(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'Lebenslauf aus dem PDF');
        $this->em->clear();

        $profil = $this->bearbeitung->laden($this->neuLaden($jobsuchender));
        self::assertInstanceOf(Kandidatenprofil::class, $profil);
        self::assertSame('Lebenslauf aus dem PDF', $profil->getLebenslauf());
        self::assertSame('', $profil->getPrioritaeten());
    }

    /**
     * @return iterable<string, array{0: string|null, 1: Geocodierung, 2: string, 3: Geocodierung, 4: bool}>
     */
    public static function wohnortAenderungen(): iterable
    {
        $penzberg = Geocodierung::gefunden(47.7529, 11.3766);
        yield 'erster Wohnort' => [null, $penzberg, 'Penzberg', $penzberg, true];
        yield 'gleicher Wohnort' => ['Penzberg', $penzberg, 'Penzberg', $penzberg, false];
        yield 'gleicher Wohnort mit anderem Leerraum' => ['Penzberg', $penzberg, "  Penzberg\t", $penzberg, false];
        yield 'anderes Label, gleiche Koordinaten' => ['Penzberg', $penzberg, '82377 Penzberg', $penzberg, true];
        yield 'gleiches Label, andere Koordinaten' => ['Penzberg', $penzberg, 'Penzberg', Geocodierung::gefunden(47.76, 11.38), true];
        yield 'gleiches Label, nicht mehr gefunden' => ['Penzberg', $penzberg, 'Penzberg', Geocodierung::fehler(), true];
        yield 'nicht gefundener Wohnort bleibt nicht gefunden' => ['Xyzzy', Geocodierung::keinTreffer(), 'Xyzzy', Geocodierung::keinTreffer(), false];
        yield 'Wohnort gelöscht' => ['Penzberg', $penzberg, '', $penzberg, true];
        yield 'kein Wohnort vorher und nachher' => [null, $penzberg, '', $penzberg, false];
    }

    #[DataProvider('wohnortAenderungen')]
    public function testEinGeaenderterWohnortStoesstNeuesSichtenAn(?string $vorher, Geocodierung $alt, string $eingabe, Geocodierung $neu, bool $geaendert): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->jobsuchendenAnlegen('andere@example.org');
        if (null !== $vorher) {
            $this->geocoder->ergebnis = $alt;
            $this->bearbeitung->speichern($jobsuchender, '', '', $vorher);
        }
        $vorherGeschickt = \count($this->asyncNachrichten(NeuesSichten::class));
        $this->geocoder->ergebnis = $neu;

        $ergebnis = $this->bearbeitung->speichern($jobsuchender, 'neuer Lebenslauf', 'neue Prioritäten', $eingabe);

        self::assertSame($geaendert, $ergebnis->wohnortGeaendert);
        $nachrichten = $this->asyncNachrichten(NeuesSichten::class);
        self::assertCount($vorherGeschickt + ($geaendert ? 1 : 0), $nachrichten);
        foreach ($nachrichten as $nachricht) {
            self::assertSame($jobsuchender->getId(), $nachricht->jobsuchenderId);
        }
    }

    public function testLebenslaufErsetzenStoesstKeinNeuesSichtenAn(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->bearbeitung->lebenslaufErsetzen($jobsuchender, 'aus dem PDF');

        self::assertSame([], $this->asyncNachrichten(NeuesSichten::class));
    }

    private function neuLaden(Jobsuchender $jobsuchender): Jobsuchender
    {
        $geladen = $this->em->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $geladen);

        return $geladen;
    }
}

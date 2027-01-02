<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Datengrundlage;
use App\Entity\GanzeAnzeigeHerkunft;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\TrefferBewerten;
use App\Message\TrefferNeuBewerten;
use App\MessageHandler\TrefferNeuBewertenMessageHandler;
use App\Repository\AnzeigeRepository;
use App\Repository\BewertungRepository;
use App\Repository\SichtungRepository;
use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\AnzeigenAusMail;
use App\Service\AlertMail\AnzeigenAusMailLaufzeit;
use App\Service\AlertMail\GanzeAnzeigeEinfuegen;
use App\Service\Bewertung\Bewertungseingabe;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\Llm;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * „Ganze Anzeige einfügen“ (Konzept § 4.3, #376): Der volle Titel und der Text der Anzeige landen an der vorhandenen
 * Anzeige aus der Mail, ohne zweite Stelle; danach wird für den Empfänger neu gesichtet [V7] und genau einmal neu
 * bewertet. Eine spätere Mail lässt Titel und Text stehen, die Laufzeit von 30 Tagen gilt weiter.
 */
final class GanzeAnzeigeEinfuegenTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2027-01-02 10:00:00';

    /** Gekürzt wie im Textteil einer StepStone-Mail */
    private const string TITEL_GEKUERZT = 'Senior PHP-Entwickler (m/w/d) für unsere Pla...';
    private const string TITEL_VOLL = 'Senior PHP-Entwickler (m/w/d) für unsere Plattform im Gesundheitswesen';
    private const string FIRMA_MAIL = 'Muster Software';

    /** Der Text der ganzen Anzeige nennt die Firma anders als die Mail */
    private const string TEXT = "## Über uns\n\nDie Muster Software Holding AG entwickelt Software für Kliniken.\n\n## Deine Aufgaben\n\n- Symfony und PostgreSQL\n- Code-Reviews";

    private LlmAnbieterAttrappe $anbieter;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(48.137154, 11.576124)));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'score' => 82,
            'begruendung' => 'Passt gut.',
            'pro' => ['Symfony'],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ]);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->em()->persist(new Kandidatenprofil($this->anna, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();
        $this->apiKeyHinterlegen($this->anna);
        // Das Keyword trifft nicht: Treffer nur dank der Keyword-Ausnahme für Anzeigen aus Mails (§ 4.5)
        $this->suchprofil(['Python']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function portale(): iterable
    {
        yield 'LinkedIn' => [Anzeige::QUELLE_LINKEDIN, '4000000001'];
        yield 'StepStone' => [Anzeige::QUELLE_STEPSTONE, AngabenAusMail::kennung(self::FIRMA_MAIL, self::TITEL_GEKUERZT, 'München')];
        yield 'Indeed' => [Anzeige::QUELLE_INDEED, AngabenAusMail::kennung(self::FIRMA_MAIL, self::TITEL_GEKUERZT, 'München')];
    }

    #[DataProvider('portale')]
    public function testLinkUndTextVervollstaendigenDenVorhandenenTrefferOhneZweiteStelle(string $quelle, string $kennung): void
    {
        $this->ausMail($quelle, $kennung);
        $vorher = $this->anzeige($quelle);
        $stelleId = $vorher->getStelle()->getId();
        self::assertTrue($vorher->getStelle()->fuer($this->frisch())->hatNurAngabenAusMails());
        $sichtung = $this->sichtung();

        $ergebnis = $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL, self::TEXT, 'https://karriere.firma.example/jobs/4711');

        self::assertTrue($ergebnis->istTreffer);
        $anzeige = $this->anzeige($quelle);
        self::assertSame($vorher->getId(), $anzeige->getId(), 'dieselbe Anzeige aus der Mail');
        self::assertSame($stelleId, $anzeige->getStelle()->getId(), 'an derselben Stelle');
        self::assertCount(1, $this->em()->getRepository(Stelle::class)->findAll(), 'keine zweite Stelle');
        self::assertSame($vorher->getExterneId(), $anzeige->getExterneId(), 'die Kennung bleibt');
        self::assertSame(self::TITEL_VOLL, $anzeige->getTitel());
        self::assertSame(self::FIRMA_MAIL, $anzeige->getFirma(), 'die Firma aus der Mail bleibt');
        self::assertSame(self::TEXT, $anzeige->getBeschreibung());
        self::assertSame(GanzeAnzeigeHerkunft::Eingefuegt, $anzeige->getGanzeAnzeigeHerkunft());
        self::assertSame('https://karriere.firma.example/jobs/4711', $anzeige->getGanzeAnzeigeLink());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anzeige->getGanzeAnzeigeAm());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anzeige->getZuletztGesehen(), '„zuletzt gesehen“ bleibt die Zeit der Mail');
        self::assertSame(Anzeige::QUELLE_LINKEDIN === $quelle, null === $anzeige->getOriginalLink(), 'der Originallink aus der Mail bleibt');

        $ansicht = $anzeige->getStelle()->fuer($this->frisch());
        self::assertSame(self::TITEL_VOLL, $ansicht->getTitel());
        self::assertSame(self::FIRMA_MAIL, $ansicht->getFirma());
        self::assertSame(self::TEXT, $ansicht->getBeschreibung());
        self::assertFalse($ansicht->istBeschreibungAusMail());
        self::assertCount(1, $this->treffer(), 'weiter genau ein Treffer');
        self::assertNull($this->dienst()->anzeigeAm($this->sichtung()), 'danach fehlt das Angebot');
    }

    /**
     * Der gekürzte Titel hat die Anzeige über seinen Anfang an eine vorhandene Stelle gehängt (§ 4.4 Punkt 2); der volle
     * Titel weicht von deren Titel ab, die Anzeige bleibt trotzdem dort.
     */
    public function testNachEinemGekuerztenTitelBleibtDieAnzeigeAnIhrerStelle(): void
    {
        $vorhandene = new Stelle(self::FIRMA_MAIL, 'Senior PHP-Entwickler (m/w/d) für unsere Plattform', new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($vorhandene);
        $this->em()->flush();
        $stelleId = $vorhandene->getId();
        $this->ausMail(Anzeige::QUELLE_STEPSTONE, 'kennung-1');
        self::assertSame($stelleId, $this->anzeige(Anzeige::QUELLE_STEPSTONE)->getStelle()->getId(), 'über den Titelanfang an der vorhandenen Stelle');
        $sichtung = $this->sichtung();

        $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL, self::TEXT, null);

        self::assertSame($stelleId, $this->anzeige(Anzeige::QUELLE_STEPSTONE)->getStelle()->getId(), 'weiter an derselben Stelle');
        self::assertCount(1, $this->em()->getRepository(Stelle::class)->findAll(), 'keine zweite Stelle');
        self::assertSame('Senior PHP-Entwickler (m/w/d) für unsere Plattform', $this->anzeige(Anzeige::QUELLE_STEPSTONE)->getStelle()->getTitel(), 'die Stelle behält ihren Titel');
        self::assertNull($this->anzeige(Anzeige::QUELLE_STEPSTONE)->getGanzeAnzeigeLink());
    }

    public function testDieDatengrundlageIstDanachNichtMehrFestDuennUndGenauEineBewertungWirdAngestossen(): void
    {
        $sichtung = $this->ausMail(Anzeige::QUELLE_LINKEDIN, '4000000001');
        $vorher = \count($this->asyncNachrichten(TrefferBewerten::class));

        $ergebnis = $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL, self::TEXT, null);

        self::assertTrue($ergebnis->neuBewertet);
        $nachrichten = $this->asyncNachrichten(TrefferNeuBewerten::class);
        self::assertCount(1, $nachrichten, 'genau eine neue Bewertung');
        self::assertSame($sichtung->getId(), $nachrichten[0]->sichtungId);
        self::assertCount($vorher, $this->asyncNachrichten(TrefferBewerten::class), 'keine weitere Erstbewertung');
        self::assertFalse($this->sichtung()->getStellenansicht()->hatNurAngabenAusMails());

        self::getContainer()->get(TrefferNeuBewertenMessageHandler::class)($nachrichten[0]);

        $bewertungen = self::getContainer()->get(BewertungRepository::class)->vonSichtung($this->sichtung());
        self::assertCount(1, $bewertungen);
        self::assertSame(Datengrundlage::Gut, $bewertungen[0]->getDatengrundlage(), 'die Datengrundlage bestimmt jetzt das LLM');
        $eingabe = $this->anbieter->anfragen[0]->eingabe ?? '';
        self::assertStringContainsString('<titel>'.self::TITEL_VOLL.'</titel>', $eingabe);
        self::assertStringContainsString('<quellen>LinkedIn (aus einer Mail, ergänzt um die ganze Anzeige)</quellen>', $eingabe);
        self::assertStringContainsString('Code-Reviews', $eingabe);
        self::assertStringNotContainsString('karriere.firma.example', $eingabe);
    }

    public function testOhneKandidatenprofilWirdNichtNeuBewertet(): void
    {
        $sichtung = $this->ausMail(Anzeige::QUELLE_LINKEDIN, '4000000001');
        $this->em()->remove($this->em()->getRepository(Kandidatenprofil::class)->findOneBy([]) ?? self::fail());
        $this->em()->flush();

        $ergebnis = $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL, self::TEXT, null);

        self::assertTrue($ergebnis->istTreffer);
        self::assertFalse($ergebnis->neuBewertet);
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
        self::assertSame(self::TEXT, $this->anzeige(Anzeige::QUELLE_LINKEDIN)->getBeschreibung());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function spaetereMails(): iterable
    {
        yield 'Job-Alert von StepStone' => [Anzeige::QUELLE_STEPSTONE, ''];
        yield 'Einzelvorschlag von StepStone mit Beschreibung' => [Anzeige::QUELLE_STEPSTONE, 'Die Beschreibung aus dem Einzelvorschlag.'];
        yield 'LinkedIn' => [Anzeige::QUELLE_LINKEDIN, ''];
        yield 'Indeed' => [Anzeige::QUELLE_INDEED, ''];
    }

    #[DataProvider('spaetereMails')]
    public function testEineSpaetereMailLaesstTitelUndTextStehenUndDieLaufzeitGiltWeiter(string $quelle, string $beschreibungDerMail): void
    {
        $sichtung = $this->ausMail($quelle, 'kennung-1');
        $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL, self::TEXT, null);
        self::mockTime(new \DateTimeImmutable('2027-01-10 08:00:00'));

        $this->ausMail($quelle, 'kennung-1', '' === $beschreibungDerMail ? null : $beschreibungDerMail);

        $anzeige = $this->anzeige($quelle);
        self::assertSame(self::TITEL_VOLL, $anzeige->getTitel());
        self::assertSame(self::TEXT, $anzeige->getBeschreibung());
        self::assertTrue($anzeige->hatGanzeAnzeige());
        self::assertEquals(new \DateTimeImmutable('2027-01-10 08:00:00'), $anzeige->getZuletztGesehen(), 'die Mail zählt als gesehen');
        self::assertCount(1, $this->treffer());

        // 30 Tage nach der letzten Mail noch aktiv, danach verschwunden
        self::mockTime(new \DateTimeImmutable('2027-02-09 07:00:00'));
        self::assertSame(0, self::getContainer()->get(AnzeigenAusMailLaufzeit::class)->pruefen());
        self::mockTime(new \DateTimeImmutable('2027-02-09 09:00:00'));
        self::assertSame(1, self::getContainer()->get(AnzeigenAusMailLaufzeit::class)->pruefen());
        self::assertNotNull($this->anzeige($quelle)->getVerschwundenSeit());
        self::assertSame(self::TEXT, $this->anzeige($quelle)->getBeschreibung(), 'der Text bleibt auch danach');
    }

    /**
     * Ein Ausschluss-Keyword prüft das Sichten im Titel (§ 4.5); der volle Titel nennt es, der in der Mail gekürzte nicht.
     */
    public function testEinAusschlussKeywordInDerGanzenAnzeigeNimmtEinenTrefferBeiNeuHeraus(): void
    {
        $this->suchprofilAendern(static fn (SuchprofilAngaben $angaben) => $angaben->ausschlussKeywords = ['Zeitarbeit']);
        $sichtung = $this->ausMail(Anzeige::QUELLE_LINKEDIN, '4000000001');
        self::assertTrue($sichtung->istTreffer());

        $ergebnis = $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL.' in Zeitarbeit', self::TEXT, null);

        self::assertFalse($ergebnis->istTreffer);
        self::assertFalse($this->sichtung()->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $this->sichtung()->getBewerbungsstand(), 'Stand und Verlauf bleiben');
        self::assertSame(['Python: Ausschluss-Keyword „Zeitarbeit“ im Titel'], $ergebnis->gruende());
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class), 'nichts zu bewerten');
        self::assertSame(self::TITEL_VOLL.' in Zeitarbeit', $this->anzeige(Anzeige::QUELLE_LINKEDIN)->getTitel(), 'gespeichert ist trotzdem');
    }

    public function testEinAusschlussKeywordInDerGanzenAnzeigeNimmtEinenGemerktenTrefferNichtHeraus(): void
    {
        $this->suchprofilAendern(static fn (SuchprofilAngaben $angaben) => $angaben->ausschlussKeywords = ['Zeitarbeit']);
        $sichtung = $this->ausMail(Anzeige::QUELLE_LINKEDIN, '4000000001');
        $sichtung->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $ergebnis = $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL.' in Zeitarbeit', self::TEXT, null);

        self::assertTrue($ergebnis->istTreffer);
        self::assertTrue($this->sichtung()->istTreffer());
        self::assertFalse($this->sichtung()->erfuelltSuchprofile(), 'erfüllt die Suchprofile nicht mehr, bleibt aber Treffer');
        self::assertSame(Bewerbungsstand::Interessant, $this->sichtung()->getBewerbungsstand());
        self::assertCount(1, $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    /**
     * Was das Sichten im Text prüft, prüft es auch im Text der ganzen Anzeige: hier ein Vermittler-Textmuster.
     */
    public function testEinVermittlerTextmusterImTextNimmtEinenTrefferBeiNeuHeraus(): void
    {
        $this->suchprofilAendern(static fn (SuchprofilAngaben $angaben) => $angaben->vermittlerAusschliessen = true);
        $sichtung = $this->ausMail(Anzeige::QUELLE_STEPSTONE, 'kennung-1');
        self::assertTrue($sichtung->istTreffer());

        $ergebnis = $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL, self::TEXT."\n\nIm Auftrag unseres Kunden suchen wir Verstärkung.", null);

        self::assertFalse($ergebnis->istTreffer);
        self::assertSame(['Python: Vermittlerstelle (Textmuster „im Auftrag unseres Kunden“)'], $ergebnis->gruende());
    }

    public function testNurDerEmpfaengerKannVervollstaendigenUndNurBeiKurzenAngaben(): void
    {
        $this->ausMail(Anzeige::QUELLE_LINKEDIN, '4000000001');
        $anzeigeId = $this->anzeige(Anzeige::QUELLE_LINKEDIN)->getId();
        $sichtung = $this->sichtung();
        self::assertSame($anzeigeId, $this->dienst()->anzeigeAm($sichtung)?->getId());

        // Ben hat dieselbe Stelle als Treffer ohne eigene Anzeige: nichts zu vervollständigen
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $fremde = new Sichtung($ben, $sichtung->getStelle(), new \DateTimeImmutable(self::JETZT));
        $fremde->manuellAufnehmen(new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($fremde);
        $this->em()->flush();
        self::assertNull($this->dienst()->anzeigeAm($fremde));
        $this->expectException(\LogicException::class);
        $this->dienst()->einfuegen($fremde, self::TITEL_VOLL, self::TEXT, null);
    }

    public function testEinEinzelvorschlagMitBeschreibungBrauchtKeineGanzeAnzeige(): void
    {
        $sichtung = $this->ausMail(Anzeige::QUELLE_STEPSTONE, 'kennung-1', 'Die Beschreibung aus dem Einzelvorschlag.');

        self::assertNull($this->dienst()->anzeigeAm($sichtung));
    }

    public function testDieBewertungseingabeNenntDieQuelleMitGanzerAnzeige(): void
    {
        $sichtung = $this->ausMail(Anzeige::QUELLE_STEPSTONE, 'kennung-1');
        $this->dienst()->einfuegen($sichtung, self::TITEL_VOLL, self::TEXT, null);
        $profil = $this->em()->getRepository(Kandidatenprofil::class)->findOneBy([]) ?? self::fail();

        $eingabe = self::getContainer()->get(Bewertungseingabe::class)->fuer($profil, $this->anzeige(Anzeige::QUELLE_STEPSTONE)->getStelle());

        self::assertStringContainsString('<quellen>StepStone (aus einer Mail, ergänzt um die ganze Anzeige)</quellen>', $eingabe);
    }

    private function ausMail(string $quelle, string $kennung, ?string $beschreibung = null): Sichtung
    {
        $originalLink = match ($quelle) {
            Anzeige::QUELLE_STEPSTONE => 'https://click.stepstone.de/f/a/anonym-001~~/AAAmIhA~/anonym~~',
            Anzeige::QUELLE_INDEED => 'https://cts.indeed.com/v3/anonym-001/anonym',
            default => null,
        };
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->frisch(), $quelle, [
            new AngabenAusMail(
                self::TITEL_GEKUERZT,
                self::FIRMA_MAIL,
                'München',
                Anzeige::QUELLE_LINKEDIN === $quelle ? 'https://www.linkedin.com/jobs/view/4000000001/' : null,
                $kennung,
                ausschnitt: Anzeige::QUELLE_LINKEDIN === $quelle ? [] : ['Feste Anstellung'],
                originalLink: $originalLink,
                beschreibung: $beschreibung,
            ),
        ]);

        return $this->sichtung();
    }

    private function dienst(): GanzeAnzeigeEinfuegen
    {
        return self::getContainer()->get(GanzeAnzeigeEinfuegen::class);
    }

    private function anzeige(string $quelle): Anzeige
    {
        $this->em()->clear();
        $anzeigen = self::getContainer()->get(AnzeigeRepository::class)->findBy(['quelle' => $quelle]);
        self::assertCount(1, $anzeigen);

        return $anzeigen[0];
    }

    private function sichtung(): Sichtung
    {
        $sichtungen = self::getContainer()->get(SichtungRepository::class)->findBy(['jobsuchender' => $this->frisch()]);
        self::assertCount(1, $sichtungen);

        return $sichtungen[0];
    }

    /**
     * @return list<Sichtung>
     */
    private function treffer(): array
    {
        return self::getContainer()->get(SichtungRepository::class)->findBy(['jobsuchender' => $this->frisch(), 'istTreffer' => true]);
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofil(array $keywords): void
    {
        $suchprofil = $this->suchprofilDirektAnlegen($this->anna, 'Python');
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = null;
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
    }

    /**
     * @param callable(SuchprofilAngaben): mixed $aenderung
     */
    private function suchprofilAendern(callable $aenderung): void
    {
        $suchprofil = $this->em()->getRepository(\App\Entity\Suchprofil::class)->findOneBy([]) ?? self::fail();
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $aenderung($angaben);
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
    }

    private function frisch(): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $this->anna->getId()) ?? self::fail();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

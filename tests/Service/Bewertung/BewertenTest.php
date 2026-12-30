<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewertung;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Datengrundlage;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\BewertungRepository;
use App\Repository\KandidatenprofilRepository;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Bewertung\Bewertungseingabe;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\Llm\TageslimitErreicht;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\KandidatenprofilRoh;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class BewertenTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use KandidatenprofilRoh;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-10 14:00:00';

    private LlmAnbieterAttrappe $anbieter;
    private MockClock $uhr;
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->uhr = new MockClock(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::antwort(), inputTokens: 4800, outputTokens: 550);
    }

    public function testSpeichertDieBewertungMitModellUndPromptVersion(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');

        $ergebnis = $this->bewerten()->bewerten($sichtung);

        self::assertSame(Bewertungsausgang::Bewertet, $ergebnis->ausgang);
        self::assertNotNull($ergebnis->verbrauch);
        self::assertSame(4800, $ergebnis->verbrauch->inputTokens);
        self::assertSame(550, $ergebnis->verbrauch->outputTokens);
        $this->em()->clear();
        $bewertungen = self::getContainer()->get(BewertungRepository::class)->findAll();
        self::assertCount(1, $bewertungen);
        $bewertung = $bewertungen[0];
        self::assertSame($sichtung->getId(), $bewertung->getSichtung()->getId());
        self::assertSame(78, $bewertung->getScore());
        self::assertSame('Symfony direkt gefragt.', $bewertung->getBegruendung());
        self::assertSame('claude-haiku-5-5', $bewertung->getModell());
        self::assertSame(self::getContainer()->get(Prompts::class)->laden('bewertung')->version, $bewertung->getPromptVersion());
        self::assertEquals(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')), $bewertung->getErstelltAm());
    }

    /**
     * Von einer Stelle aus einer Mail sind nur Titel, Firma und Ort bekannt: Die Bewertung nennt die Datengrundlage
     * „dünn“, auch wenn das LLM etwas anderes meldet (Konzept § 4.3, #251). Hat die Stelle eine Beschreibung aus einer
     * anderen Quelle, bleibt es bei der Angabe des LLM.
     */
    public function testStelleNurAusEinerMailHatDieDatengrundlageDuenn(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid');
        $ausMail = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler', ausMail: true, beschreibung: null);
        $mitBeschreibung = $this->trefferAnlegen($jobsuchender, 'Symfony-Entwickler', ausMail: true);

        $this->bewerten()->bewerten($ausMail);
        $this->bewerten()->bewerten($mitBeschreibung);

        $this->em()->clear();
        $bewertungen = self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(Datengrundlage::Duenn, $bewertungen[0]->getDatengrundlage());
        self::assertSame(Datengrundlage::Gut, $bewertungen[1]->getDatengrundlage());
        self::assertStringContainsString('<quellen>LinkedIn', $this->anbieter->anfragen[0]->eingabe);
    }

    /**
     * Eine Stelle aus einer StepStone-Mail trägt einen Ausschnitt samt Gehalt (#252): Er geht als Beschreibung an das
     * LLM, die Datengrundlage bleibt „dünn“. Der Originallink geht nicht an das LLM. Gibt es eine Beschreibung aus
     * einer anderen Quelle, zählt sie statt des Ausschnitts.
     */
    public function testStelleAusEinerStepstoneMailSchicktDenAusschnittAberNichtDenLink(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid');
        $ausMail = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler', ausMail: true, beschreibung: null, quelle: Anzeige::QUELLE_STEPSTONE);
        $mitBeschreibung = $this->trefferAnlegen($jobsuchender, 'Symfony-Entwickler', ausMail: true, quelle: Anzeige::QUELLE_STEPSTONE);

        $this->bewerten()->bewerten($ausMail);
        $this->bewerten()->bewerten($mitBeschreibung);

        $this->em()->clear();
        $bewertungen = self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(Datengrundlage::Duenn, $bewertungen[0]->getDatengrundlage());
        self::assertSame(Datengrundlage::Gut, $bewertungen[1]->getDatengrundlage());
        $eingabe = $this->anbieter->anfragen[0]->eingabe;
        self::assertStringContainsString('<quellen>StepStone', $eingabe);
        self::assertStringContainsString("<beschreibung>\n- Feste Anstellung\n- 50.000 - 60.000 €/Jahr\n</beschreibung>", $eingabe);
        self::assertStringNotContainsString('click.stepstone.de', $eingabe);
        self::assertStringNotContainsString('Feste Anstellung', $this->anbieter->anfragen[1]->eingabe);
        self::assertStringContainsString('Wir suchen Verstärkung für Symfony.', $this->anbieter->anfragen[1]->eingabe);
    }

    /**
     * Nennt ein Einzelvorschlag von StepStone die Beschreibung der Stelle (#320), zählt sie wie eine echte: Sie geht an
     * das LLM, und die Datengrundlage bleibt die des LLM statt fest „dünn“.
     */
    public function testStelleAusEinemStepstoneEinzelvorschlagBehaeltDieDatengrundlageDesLlm(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler', ausMail: true, beschreibung: null, quelle: Anzeige::QUELLE_STEPSTONE);
        $anzeige = $sichtung->getStelle()->fuer($jobsuchender)->getAnzeigen()[0] ?? null;
        self::assertInstanceOf(Anzeige::class, $anzeige);
        $anzeige->eigeneAngabenSetzen('Muster GmbH', 'PHP-Entwickler', "- Feste Anstellung\n\nDeine Aufgaben\nWir entwickeln mit Symfony.");
        $anzeige->setRohdaten(['titel' => 'PHP-Entwickler', 'beschreibung' => "Deine Aufgaben\nWir entwickeln mit Symfony."]);
        $this->em()->flush();

        $this->bewerten()->bewerten($sichtung);

        $this->em()->clear();
        $bewertungen = self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(Datengrundlage::Gut, $bewertungen[0]->getDatengrundlage());
        $eingabe = $this->anbieter->anfragen[0]->eingabe;
        self::assertStringContainsString('<quellen>StepStone (aus einer Mail, mit der Beschreibung der Stelle)</quellen>', $eingabe);
        self::assertStringContainsString("Deine Aufgaben\nWir entwickeln mit Symfony.\n</beschreibung>", $eingabe);
        self::assertStringNotContainsString('click.stepstone.de', $eingabe);
    }

    /**
     * Wie bei StepStone (#253): Ausschnitt und Gehalt aus einer Indeed-Mail gehen als Beschreibung an das LLM, die
     * Datengrundlage bleibt „dünn“, der Originallink geht nicht an das LLM.
     */
    public function testStelleAusEinerIndeedMailSchicktDenAusschnittAberNichtDenLink(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid');
        $ausMail = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler', ausMail: true, beschreibung: null, quelle: Anzeige::QUELLE_INDEED);

        $this->bewerten()->bewerten($ausMail);

        $this->em()->clear();
        $bewertungen = self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']);
        self::assertSame(Datengrundlage::Duenn, $bewertungen[0]->getDatengrundlage());
        $eingabe = $this->anbieter->anfragen[0]->eingabe;
        self::assertStringContainsString('<quellen>Indeed (aus einer Mail', $eingabe);
        self::assertStringContainsString("<beschreibung>\n- Feste Anstellung\n- 50.000 - 60.000 €/Jahr\n</beschreibung>", $eingabe);
        self::assertStringNotContainsString('indeed.com', $eingabe);
    }

    public function testSchicktPromptEingabeUndSchemaAlsBewertungDesJobsuchenden(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $profil = $this->profilAnlegen($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');

        $this->bewerten()->bewerten($sichtung);

        self::assertCount(1, $this->anbieter->anfragen);
        $anfrage = $this->anbieter->anfragen[0];
        self::assertSame(self::getContainer()->get(Prompts::class)->laden('bewertung')->text, $anfrage->systemprompt);
        self::assertSame((new Bewertungseingabe())->fuer($profil, $sichtung->getStelle()), $anfrage->eingabe);
        self::assertSame(Bewertungsantwort::SCHEMA, $anfrage->schema);
        self::assertSame(LlmZweck::Bewerten, $anfrage->zweck);
        self::assertSame($jobsuchender->getId(), $anfrage->jobsuchender->getId());

        $verbrauch = self::getContainer()->get(LlmVerbrauchRepository::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmZweck::Bewerten, $verbrauch[0]->getZweck());
    }

    public function testEineZweiteBewertungKommtDazuUndAendertDieErsteNicht(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP', '');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');
        $this->bewerten()->bewerten($sichtung);
        $this->uhr->sleep(3600);
        $this->anbieter->daten = self::antwort(['score' => 91, 'begruendung' => 'Jetzt besser.']);
        $this->anbieter->modell = 'claude-sonnet-5-5';

        $this->bewerten()->bewerten($sichtung);

        $this->em()->clear();
        $repository = self::getContainer()->get(BewertungRepository::class);
        $alle = $repository->findBy([], ['erstelltAm' => 'ASC']);
        self::assertSame([78, 91], array_map(static fn (Bewertung $b): int => $b->getScore(), $alle));
        self::assertSame('Symfony direkt gefragt.', $alle[0]->getBegruendung());
        self::assertSame('claude-haiku-5-5', $alle[0]->getModell());
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);
        self::assertSame(91, $repository->aktuelleVon($geladen)?->getScore());
    }

    public function testUngueltigeAntwortSpeichertKeineBewertungUndWirdGeloggt(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP', '');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');
        $this->anbieter->daten = self::antwort(['score' => 140]);

        $ergebnis = $this->bewerten()->bewerten($sichtung);

        self::assertSame(Bewertungsausgang::Fehler, $ergebnis->ausgang);
        self::assertStringContainsString('score', (string) $ergebnis->fehler);
        self::assertNull($ergebnis->fehlergrund);
        self::assertFalse($ergebnis->istVoruebergehenderFehler());
        self::assertSame(4800, $ergebnis->verbrauch?->inputTokens);
        self::assertSame([], self::getContainer()->get(BewertungRepository::class)->findAll());
        self::assertCount(1, self::getContainer()->get(LlmVerbrauchRepository::class)->findAll());
        self::assertCount(1, $this->log);
        self::assertSame('warning', $this->log[0]['level']);
        self::assertStringContainsString('ungültig', $this->log[0]['message']);
        self::assertSame($sichtung->getId(), $this->log[0]['context']['sichtung']);
        $fehler = $this->log[0]['context']['fehler'];
        self::assertIsString($fehler);
        self::assertStringContainsString('score', $fehler);
    }

    public function testFehlerDesLlmSpeichertKeineBewertung(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP', '');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error');

        $ergebnis = $this->bewerten()->bewerten($sichtung);

        self::assertSame(Bewertungsausgang::Fehler, $ergebnis->ausgang);
        self::assertStringContainsString('HTTP 529', (string) $ergebnis->fehler);
        self::assertSame(LlmFehlergrund::Serverfehler, $ergebnis->fehlergrund);
        self::assertTrue($ergebnis->istVoruebergehenderFehler());
        self::assertSame([], self::getContainer()->get(BewertungRepository::class)->findAll());
    }

    public function testOhneKandidatenprofilKeinCall(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');

        $ergebnis = $this->bewerten()->bewerten($sichtung);

        self::assertSame(Bewertungsausgang::OhneKandidatenprofil, $ergebnis->ausgang);
        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], self::getContainer()->get(BewertungRepository::class)->findAll());
        self::assertSame([], self::getContainer()->get(LlmVerbrauchRepository::class)->findAll());
    }

    public function testMitLeeremLebenslaufKeinCall(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, " \n\t ", 'Hybrid, gerne remote');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');

        $ergebnis = $this->bewerten()->bewerten($sichtung);

        self::assertSame(Bewertungsausgang::OhneKandidatenprofil, $ergebnis->ausgang);
        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], self::getContainer()->get(LlmVerbrauchRepository::class)->findAll());
    }

    public function testMitNichtEntschluesselbaremKandidatenprofilKeinCall(): void
    {
        // #152: Weder Geheimtext noch ein halbes Kandidatenprofil geht ans LLM
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid');
        $this->kandidatenprofilRohSchreiben($jobsuchender, $this->kandidatenprofilRoh($jobsuchender)['lebenslauf'], self::mitAnderemSchluesselVerschluesselt('Hybrid'));
        $this->em()->clear();
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $jobsuchender);
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');

        $ergebnis = $this->bewerten()->bewerten($sichtung);

        self::assertSame(Bewertungsausgang::OhneKandidatenprofil, $ergebnis->ausgang);
        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], self::getContainer()->get(LlmVerbrauchRepository::class)->findAll());
    }

    public function testVerworfeneAbsagenUndSichtungenOhneTrefferWerdenNichtBewertet(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP', '');
        $verworfen = $this->trefferAnlegen($jobsuchender, 'Verworfen', Bewerbungsstand::Verworfen);
        $absage = $this->trefferAnlegen($jobsuchender, 'Absage', Bewerbungsstand::Absage);
        $keinTreffer = $this->sichtungOhneTrefferAnlegen($jobsuchender);

        foreach ([$verworfen, $absage, $keinTreffer] as $sichtung) {
            self::assertSame(Bewertungsausgang::NichtBewertbar, $this->bewerten()->bewerten($sichtung)->ausgang);
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testJederAndereStandWirdBewertet(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP', '');

        foreach ([Bewerbungsstand::Neu, Bewerbungsstand::Interessant, Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Angebot] as $stand) {
            $sichtung = $this->trefferAnlegen($jobsuchender, 'Stand '.$stand->value, $stand);
            self::assertSame(Bewertungsausgang::Bewertet, $this->bewerten()->bewerten($sichtung)->ausgang, $stand->value);
        }
        self::assertCount(5, $this->anbieter->anfragen);
    }

    public function testBeiErreichtemTageslimitKeinCall(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->profilAnlegen($jobsuchender, 'PHP', '');
        $sichtung = $this->trefferAnlegen($jobsuchender, 'PHP-Entwickler');
        $this->em()->persist(new LlmVerbrauch($jobsuchender, LlmZweck::Probe, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('Europe/Berlin'))));
        $this->em()->flush();

        try {
            $this->bewerten(tageslimit: 1)->bewerten($sichtung);
            self::fail('TageslimitErreicht erwartet');
        } catch (TageslimitErreicht) {
        }

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], self::getContainer()->get(BewertungRepository::class)->findAll());
    }

    /**
     * @param array<string, mixed> $ersetzen
     *
     * @return array<string, mixed>
     */
    private static function antwort(array $ersetzen = []): array
    {
        return array_replace([
            'score' => 78,
            'begruendung' => 'Symfony direkt gefragt.',
            'pro' => ['Symfony'],
            'contra' => ['Vor Ort'],
            'datengrundlage' => 'gut',
            'aus_text' => ['tech_stack' => ['PHP', 'Symfony']],
        ], $ersetzen);
    }

    private function bewerten(int $tageslimit = 300): Bewerten
    {
        $container = self::getContainer();
        $test = $this;
        $logger = new class($test) extends AbstractLogger {
            public function __construct(private readonly BewertenTest $test)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->test->protokollieren($level, (string) $message, $context);
            }
        };

        return new Bewerten(
            $this->llmBauen($this->anbieter, $tageslimit, $this->uhr),
            $container->get(Prompts::class),
            $container->get(KandidatenprofilRepository::class),
            new Bewertungseingabe(),
            $this->em(),
            $this->uhr,
            $logger,
        );
    }

    /**
     * @param array<mixed> $context
     */
    public function protokollieren(mixed $level, string $message, array $context): void
    {
        $this->log[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    private function mitKey(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($jobsuchender);

        return $jobsuchender;
    }

    private function profilAnlegen(Jobsuchender $jobsuchender, string $lebenslauf, string $prioritaeten): Kandidatenprofil
    {
        $profil = new Kandidatenprofil($jobsuchender, $lebenslauf, $prioritaeten, new \DateTimeImmutable());
        $this->em()->persist($profil);
        $this->em()->flush();

        return $profil;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel, Bewerbungsstand $stand = Bewerbungsstand::Neu, bool $ausMail = false, ?string $beschreibung = 'Wir suchen Verstärkung für Symfony.', string $quelle = Anzeige::QUELLE_LINKEDIN): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $stelle->setBeschreibung($beschreibung);
        if ($ausMail) {
            $anzeige = new Anzeige($stelle, $quelle, $jobsuchender->getId().':'.random_int(1, 999_999), $am, $jobsuchender);
            if (Anzeige::QUELLE_STEPSTONE === $quelle || Anzeige::QUELLE_INDEED === $quelle) {
                $anzeige->eigeneAngabenSetzen('Muster GmbH', $titel, "- Feste Anstellung\n- 50.000 - 60.000 €/Jahr");
                $link = Anzeige::QUELLE_INDEED === $quelle ? 'https://cts.indeed.com/v3/geheim/anonym' : 'https://click.stepstone.de/f/a/geheim';
                $anzeige->originalLinkSetzen(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln($link));
            } else {
                $anzeige->eigeneAngabenSetzen('Muster GmbH', $titel, null);
            }
            $this->em()->persist($anzeige);
        }
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function sichtungOhneTrefferAnlegen(Jobsuchender $jobsuchender): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'Java-Entwickler', $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], []), $am);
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

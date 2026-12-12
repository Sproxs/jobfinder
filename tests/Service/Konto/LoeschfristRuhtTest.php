<?php

declare(strict_types=1);

namespace App\Tests\Service\Konto;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\NeuesSichten;
use App\MessageHandler\NeuesSichtenMessageHandler;
use App\Repository\JobsuchenderRepository;
use App\Repository\KandidatenprofilRepository;
use App\Repository\SichtungRepository;
use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaAbfragen;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsausgang;
use App\Service\Bewertung\Bewertungseingabe;
use App\Service\Konto\Kontoloeschung;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\Sichtung\Sichten;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Status\Auslastungsabfrage;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\LoeschmailsVerschicken;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * In der Löschfrist ruht das Konto (#139, Konzept § 4.1, ADR 0007 E5): Für das Konto entstehen keine BA-Abfragen,
 * kein Sichten und keine LLM-Calls. Bricht der Link die Löschung ab, ist alles wie vorher.
 */
final class LoeschfristRuhtTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use LoeschmailsVerschicken;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-12 10:00:00';

    private Jobsuchender $anna;
    private Jobsuchender $bert;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));

        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->wohnortSetzen($this->anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($this->bert, 'Köln', 50.94, 6.96);
        $this->suchprofilAnlegen($this->anna, ['PHP', 'Symfony']);
        $this->suchprofilAnlegen($this->bert, ['Symfony', 'Java']);
    }

    public function testInDerLoeschfristEntstehenFuerDasKontoKeineBaAbfragen(): void
    {
        $abfragen = self::getContainer()->get(BaAbfragen::class);
        self::assertSame(['PHP', 'Symfony', 'Java'], $this->keywords($abfragen->fuerAktiveSuchprofile()));

        $token = $this->loeschungBeantragen($this->anna);

        // Die zusammengelegte Abfrage „Symfony“ läuft weiter, weil sie auch aus Berts Suchprofil stammt.
        self::assertSame(['Symfony', 'Java'], $this->keywords($abfragen->fuerAktiveSuchprofile()));
        self::assertSame(1, self::getContainer()->get(Auslastungsabfrage::class)->abfragen(false)->umfang->jobsuchende);
        self::assertSame(2, self::getContainer()->get(Auslastungsabfrage::class)->abfragen(false)->umfang->baAbfragenProLauf);

        self::assertTrue(self::getContainer()->get(Kontoloeschung::class)->abbrechen($token));

        self::assertEqualsCanonicalizing(['PHP', 'Symfony', 'Java'], $this->keywords($abfragen->fuerAktiveSuchprofile()));
        self::assertSame(2, self::getContainer()->get(Auslastungsabfrage::class)->abfragen(false)->umfang->jobsuchende);
    }

    public function testInDerLoeschfristWirdFuerDasKontoNichtGesichtet(): void
    {
        $sichten = self::getContainer()->get(Sichten::class);
        $vorher = $this->stelleAnlegen('Symfony-Entwickler (vorher)');
        $sichten->stellenSichten([(int) $vorher->getId()]);
        self::assertSame(['anna@example.org', 'bert@example.org'], $this->gesichtetVon($vorher));

        $token = $this->loeschungBeantragen($this->anna);
        $waehrend = $this->stelleAnlegen('Symfony-Entwickler (während)');

        // Sichten nach dem Zuordnen: nur für Bert
        $bilanz = $sichten->stellenSichten([(int) $vorher->getId(), (int) $waehrend->getId()]);
        self::assertSame(2, $bilanz->sichtungen);
        self::assertSame(['bert@example.org'], $this->gesichtetVon($waehrend));

        // Neues Sichten: für Anna ändert sich nichts, auch nicht über die Message im Worker
        $bilanz = $sichten->alleSichten($this->geladen('anna@example.org'));
        self::assertSame(0, $bilanz->sichtungen);
        self::getContainer()->get(NeuesSichtenMessageHandler::class)(new NeuesSichten((int) $this->anna->getId()));
        self::assertSame(['bert@example.org'], $this->gesichtetVon($waehrend));

        // Nach dem Abbrechen holt das neue Sichten nach, was in der Löschfrist liegen blieb.
        self::assertTrue(self::getContainer()->get(Kontoloeschung::class)->abbrechen($token));
        self::getContainer()->get(NeuesSichtenMessageHandler::class)(new NeuesSichten((int) $this->anna->getId()));
        self::assertSame(['anna@example.org', 'bert@example.org'], $this->gesichtetVon($waehrend));
    }

    public function testInDerLoeschfristFindetFuerDasKontoKeinLlmCallStatt(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->apiKeyHinterlegen($this->bert);
        $anbieter = new LlmAnbieterAttrappe();
        $llm = $this->llmBauen($anbieter);

        $token = $this->loeschungBeantragen($this->anna);

        try {
            $llm->anfragen($this->anfrage($this->geladen('anna@example.org')));
            self::fail('In der Löschfrist darf kein Call stattfinden.');
        } catch (LlmFehler $fehler) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $fehler->grund);
            self::assertStringContainsString('Löschfrist', $fehler->getMessage());
        }
        self::assertSame([], $anbieter->anfragen);
        self::assertSame(0, $this->em()->getRepository(LlmVerbrauch::class)->count([]));

        // Für den anderen Jobsuchenden gehen Calls weiter.
        $llm->anfragen($this->anfrage($this->geladen('bert@example.org')));
        self::assertCount(1, $anbieter->anfragen);

        self::assertTrue(self::getContainer()->get(Kontoloeschung::class)->abbrechen($token));
        $llm->anfragen($this->anfrage($this->geladen('anna@example.org')));
        self::assertCount(2, $anbieter->anfragen);
    }

    public function testInDerLoeschfristWirdFuerDasKontoNichtBewertetUndNichtsNachgeholt(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->em()->persist(new Kandidatenprofil($this->verwaltet($this->anna), 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable(self::JETZT)));
        $treffer = $this->trefferAnlegen($this->anna, 'PHP-Entwickler');
        self::assertSame($treffer->getId(), $this->naechsterZumNachholen());

        $token = $this->loeschungBeantragen($this->anna);

        // Das stündliche Nachholen überspringt die Treffer des Kontos.
        self::assertNull($this->naechsterZumNachholen());

        // Auch eine Message „Treffer bewerten“, die noch im Worker wartet, führt zu keinem Call.
        $anbieter = new LlmAnbieterAttrappe();
        $container = self::getContainer();
        $bewerten = new Bewerten(
            $this->llmBauen($anbieter),
            $container->get(Prompts::class),
            $container->get(KandidatenprofilRepository::class),
            $container->get(Bewertungseingabe::class),
            $this->em(),
            $container->get(ClockInterface::class),
            new NullLogger(),
        );
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        self::assertSame(Bewertungsausgang::Fehler, $bewerten->bewerten($sichtung)->ausgang);
        self::assertSame([], $anbieter->anfragen);

        self::assertTrue($container->get(Kontoloeschung::class)->abbrechen($token));
        self::assertSame($treffer->getId(), $this->naechsterZumNachholen());
    }

    /**
     * @return string Token aus dem Link „Löschung abbrechen“
     */
    private function loeschungBeantragen(Jobsuchender $jobsuchender): string
    {
        self::assertTrue(self::getContainer()->get(Kontoloeschung::class)->beantragen($jobsuchender, self::TEST_PASSWORT));

        return $this->tokenAusLoeschmail();
    }

    /**
     * @return int|null ID der Sichtung, die das stündliche Nachholen als Nächstes bewerten würde
     */
    private function naechsterZumNachholen(): ?int
    {
        return self::getContainer()->get(SichtungRepository::class)
            ->naechsterTrefferZumNachholen(new \DateTimeImmutable('2026-12-12 00:00:00'), 300)
            ?->getId();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function verwaltet(Jobsuchender $jobsuchender): Jobsuchender
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);

        return $verwaltet;
    }

    private function geladen(string $email): Jobsuchender
    {
        $this->em()->clear();
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return $jobsuchender;
    }

    private function anfrage(Jobsuchender $jobsuchender): LlmAnfrage
    {
        return new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], LlmZweck::Bewerten, $jobsuchender);
    }

    /**
     * @param list<BaAbfrage> $abfragen
     *
     * @return list<string>
     */
    private function keywords(array $abfragen): array
    {
        return array_map(static fn (BaAbfrage $abfrage): string => $abfrage->was, $abfragen);
    }

    /**
     * @return list<string> E-Mails der Jobsuchenden mit einer Sichtung zu dieser Stelle
     */
    private function gesichtetVon(Stelle $stelle): array
    {
        $this->em()->clear();
        $emails = array_map(
            static fn (Sichtung $sichtung): string => $sichtung->getJobsuchender()->getEmail(),
            $this->em()->getRepository(Sichtung::class)->findBy(['stelle' => $stelle->getId()]),
        );
        sort($emails);

        return $emails;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords): void
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->aktiv = true;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($this->verwaltet($jobsuchender), new \DateTimeImmutable(self::JETZT));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    private function stelleAnlegen(string $titel): Stelle
    {
        $am = new \DateTimeImmutable(self::JETZT);
        $stelle = new Stelle('Beispiel GmbH', $titel, $am);
        $this->em()->persist($stelle);
        $this->em()->persist(new Anzeige($stelle, 'ba', 'ba-'.$titel, $am));
        $this->em()->flush();

        return $stelle;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel): Sichtung
    {
        $am = new \DateTimeImmutable(self::JETZT);
        $stelle = $this->stelleAnlegen($titel);
        $sichtung = new Sichtung($this->verwaltet($jobsuchender), $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }
}

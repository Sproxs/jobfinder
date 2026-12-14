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
use App\Service\Konto\Zulassung;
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
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Ein wartendes Konto ruht wie in der Löschfrist (#198, ADR 0009): Für das Konto entstehen keine BA-Abfragen, kein
 * Sichten und keine LLM-Calls. Mit der Zulassung holt ein neues Sichten im Worker nach, was bisher nicht lief.
 * Gegenstück zu LoeschfristRuhtTest, für jede Stelle im Code, die die Löschfrist prüft.
 */
final class WartendesKontoRuhtTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-12 10:00:00';

    private Jobsuchender $anna;
    private Jobsuchender $bert;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));

        $this->anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $this->bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->wohnortSetzen($this->anna, 'Köln', 50.94, 6.96);
        $this->wohnortSetzen($this->bert, 'Köln', 50.94, 6.96);
        $this->suchprofilAnlegen($this->anna, ['PHP', 'Symfony']);
        $this->suchprofilAnlegen($this->bert, ['Symfony', 'Java']);
    }

    public function testFuerEinWartendesKontoEntstehenKeineBaAbfragen(): void
    {
        $abfragen = self::getContainer()->get(BaAbfragen::class);

        // Die zusammengelegte Abfrage „Symfony“ läuft, weil sie auch aus Berts Suchprofil stammt; „PHP“ nicht.
        self::assertSame(['Symfony', 'Java'], $this->keywords($abfragen->fuerAktiveSuchprofile()));
        self::assertSame(2, self::getContainer()->get(Auslastungsabfrage::class)->abfragen(false)->umfang->baAbfragenProLauf);

        self::assertNotNull(self::getContainer()->get(Zulassung::class)->zulassen((int) $this->anna->getId()));

        self::assertEqualsCanonicalizing(['PHP', 'Symfony', 'Java'], $this->keywords($abfragen->fuerAktiveSuchprofile()));
        self::assertSame(3, self::getContainer()->get(Auslastungsabfrage::class)->abfragen(false)->umfang->baAbfragenProLauf);
    }

    /**
     * Ein Admin gilt als zugelassen (#198), auch ohne „zugelassen am“: Seine Suchprofile laufen.
     */
    public function testFuerEinenAdminOhneZulassungEntstehenBaAbfragen(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true, zugelassen: false);
        $this->wohnortSetzen($admin, 'Köln', 50.94, 6.96);
        $this->suchprofilAnlegen($admin, ['Python']);

        self::assertEqualsCanonicalizing(['Symfony', 'Java', 'Python'], $this->keywords(self::getContainer()->get(BaAbfragen::class)->fuerAktiveSuchprofile()));
        self::assertSame(3, self::getContainer()->get(Auslastungsabfrage::class)->abfragen(false)->umfang->baAbfragenProLauf);
    }

    public function testFuerEinWartendesKontoWirdNichtGesichtetBisZurZulassung(): void
    {
        $sichten = self::getContainer()->get(Sichten::class);
        $stelle = $this->stelleAnlegen('Symfony-Entwickler');

        // Sichten nach dem Zuordnen: nur für Bert
        $bilanz = $sichten->stellenSichten([(int) $stelle->getId()]);
        self::assertSame(1, $bilanz->sichtungen);
        self::assertSame(['bert@example.org'], $this->gesichtetVon($stelle));

        // Neues Sichten: für Anna ändert sich nichts, auch nicht über die Message im Worker
        $bilanz = $sichten->alleSichten($this->geladen('anna@example.org'));
        self::assertSame(0, $bilanz->sichtungen);
        self::getContainer()->get(NeuesSichtenMessageHandler::class)(new NeuesSichten((int) $this->anna->getId()));
        self::assertSame(['bert@example.org'], $this->gesichtetVon($stelle));

        // Die Zulassung beauftragt ein neues Sichten im Worker; es holt nach, was bisher nicht lief.
        self::assertNotNull(self::getContainer()->get(Zulassung::class)->zulassen((int) $this->anna->getId()));
        self::assertSame(1, $this->neuesSichtenVerarbeiten());
        self::assertSame(['anna@example.org', 'bert@example.org'], $this->gesichtetVon($stelle));
    }

    /**
     * Spielt den Worker für die wartenden Messages „Neues Sichten“.
     *
     * @return int Zahl der verarbeiteten Messages
     */
    private function neuesSichtenVerarbeiten(): int
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $handler = self::getContainer()->get(NeuesSichtenMessageHandler::class);
        $anzahl = 0;
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof NeuesSichten) {
                $handler($nachricht);
                $async->ack($umschlag);
                ++$anzahl;
            }
        }

        return $anzahl;
    }

    public function testFuerEinWartendesKontoFindetKeinLlmCallStatt(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->apiKeyHinterlegen($this->bert);
        $anbieter = new LlmAnbieterAttrappe();
        $llm = $this->llmBauen($anbieter);

        try {
            $llm->anfragen($this->anfrage($this->geladen('anna@example.org')));
            self::fail('Für ein wartendes Konto darf kein Call stattfinden.');
        } catch (LlmFehler $fehler) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $fehler->grund);
            self::assertStringContainsString('Zulassung', $fehler->getMessage());
        }
        self::assertSame([], $anbieter->anfragen);
        self::assertSame(0, $this->em()->getRepository(LlmVerbrauch::class)->count([]));

        // Für den anderen Jobsuchenden gehen Calls weiter.
        $llm->anfragen($this->anfrage($this->geladen('bert@example.org')));
        self::assertCount(1, $anbieter->anfragen);

        self::assertNotNull(self::getContainer()->get(Zulassung::class)->zulassen((int) $this->anna->getId()));
        $llm->anfragen($this->anfrage($this->geladen('anna@example.org')));
        self::assertCount(2, $anbieter->anfragen);
    }

    public function testFuerEinWartendesKontoWirdNichtBewertetUndNichtsNachgeholt(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->em()->persist(new Kandidatenprofil($this->verwaltet($this->anna), 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable(self::JETZT)));
        $treffer = $this->trefferAnlegen($this->anna, 'PHP-Entwickler');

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

        self::assertNotNull($container->get(Zulassung::class)->zulassen((int) $this->anna->getId()));
        self::assertSame($treffer->getId(), $this->naechsterZumNachholen());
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

<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\OriginalanzeigenAbrufenCommand;
use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\BewertungRepository;
use App\Service\Ansprechpartner\AnsprechpartnerAusAnzeige;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Hostdrossel;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use App\Service\Bewerbungsadresse\Originalanzeigenlauf;
use App\Service\Bewerbungsadresse\RobotsPruefung;
use App\Service\Bewerbungsadresse\Textlesungen;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\AdresswahlAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\TextwahlAttrappe;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:originalanzeigen:abrufen` (#300, Konzept § 4.12): ruft für passende Treffer (neu ab Score 75 oder „Interessant“,
 * freigegebene Konten, die nicht ruhen) die Originalanzeige ab, „Interessant“ zuerst, dann nach Score; höchstens so viele
 * Abrufe wie angegeben, jede Anzeige höchstens einmal. Ohne Netz (SeitenabrufAttrappe).
 */
final class OriginalanzeigenAbrufenCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-29 12:00:00';

    private SeitenabrufAttrappe $seiten;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->seiten = new SeitenabrufAttrappe();
        $this->seiten->seite = new AbgerufeneSeite('<p>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</p>', 'text/html', 'utf-8');
    }

    public function testRuftNurFuerPassendeTrefferAbInDerReihenfolgeAusFestlegung6(): void
    {
        $anna = $this->freigegeben('anna@example.org');
        $neu80 = $this->treffer($anna, 'neu-80', 80);
        $neu90 = $this->treffer($anna, 'neu-90', 90);
        $interessant = $this->treffer($anna, 'interessant', 10, Bewerbungsstand::Interessant);
        $this->treffer($anna, 'neu-74', 74);
        $this->treffer($anna, 'beworben', 95, Bewerbungsstand::Beworben);
        $this->treffer($anna, 'adresse-im-text', 95, text: 'Bitte senden Sie Ihre Bewerbung an bewerbung@firma.example.');
        // Nicht freigegebenes Konto und Konto in der Löschfrist
        $this->treffer($this->jobsuchendenAnlegen('ben@example.org'), 'ben', 95);
        $carla = $this->freigegeben('carla@example.org');
        $carla->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $this->treffer($carla, 'carla', 95);
        $this->em()->flush();

        $tester = new CommandTester(new OriginalanzeigenAbrufenCommand($this->lauf()));
        self::assertSame(Command::SUCCESS, $tester->execute([]));

        $seiten = array_values(array_filter($this->seiten->urls, static fn (string $url): bool => !str_ends_with($url, '/robots.txt')));
        self::assertSame([
            'https://interessant.firma.example/stelle',
            'https://neu-90.firma.example/stelle',
            'https://neu-80.firma.example/stelle',
        ], $seiten);
        $ausgabe = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Originalanzeige abgerufen und durchsucht 3', $ausgabe);
        self::assertStringContainsString('Bewerbungsadresse schon im Anzeigentext 1', $ausgabe);
        self::assertStringNotContainsString('@', $ausgabe);
        self::assertStringNotContainsString('firma.example', $ausgabe);

        $this->em()->clear();
        foreach ([$neu80, $neu90, $interessant] as $anzeige) {
            self::assertNotNull($this->em()->find(Anzeige::class, $anzeige->getId())?->getOriginalanzeigeAbgerufenAm());
        }

        // Ein zweiter Lauf ruft nichts mehr ab.
        $this->seiten->urls = [];
        $tester = new CommandTester(new OriginalanzeigenAbrufenCommand($this->lauf()));
        $tester->execute([]);
        self::assertSame([], $this->seiten->urls);
        self::assertStringContainsString('schon abgerufen 3', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testHoechstensSovieleAbrufe(): void
    {
        $anna = $this->freigegeben('anna@example.org');
        $this->treffer($anna, 'a', 90);
        $this->treffer($anna, 'b', 85);
        $this->treffer($anna, 'c', 80);
        $this->seiten->proUrl['https://b.firma.example/stelle'] = SeitenabrufFehlgeschlagen::nichtErreichbar();
        $this->em()->flush();

        $tester = new CommandTester(new OriginalanzeigenAbrufenCommand($this->lauf()));
        $tester->execute(['--hoechstens' => '2']);

        $ausgabe = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Originalanzeige abgerufen und durchsucht 1', $ausgabe);
        self::assertStringContainsString('Abruf gescheitert 1', $ausgabe);
        self::assertNotContains('https://c.firma.example/stelle', $this->seiten->urls);

        self::assertSame(Command::INVALID, (new CommandTester(new OriginalanzeigenAbrufenCommand($this->lauf())))->execute(['--hoechstens' => '0']));
    }

    private function lauf(): Originalanzeigenlauf
    {
        $container = self::getContainer();
        $uhr = new MockClock(self::JETZT);
        $drossel = new Hostdrossel($uhr);
        $this->seiten->proUrl += array_fill_keys(array_map(static fn (string $host): string => 'https://'.$host.'.firma.example/robots.txt', ['interessant', 'neu-90', 'neu-80', 'neu-74', 'a', 'b', 'c']), SeitenabrufFehlgeschlagen::httpStatus(404));
        $abruf = new Originalanzeigenabruf(
            $this->seiten,
            new RobotsPruefung($this->seiten, $drossel),
            $drossel,
            new Bewerbungsadresssuche(),
            $container->get(Bewerbungsadressenablage::class),
            $container->get(Originalanzeigenablage::class),
            new AdresswahlAttrappe(),
            new Textlesungen(new TextwahlAttrappe(), $container->get(Textlesungsablage::class), $container->get(OffeneAdressauswahlen::class), $container->get(Bewerbungsadressenablage::class), $container->get(AnsprechpartnerAusAnzeige::class), new NullLogger()),
            $uhr,
            new NullLogger(),
        );

        return new Originalanzeigenlauf($abruf, $this->em(), $container->get(BewertungRepository::class));
    }

    private function freigegeben(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function treffer(Jobsuchender $jobsuchender, string $name, int $score, Bewerbungsstand $stand = Bewerbungsstand::Neu, string $text = 'Wir freuen uns auf dich.'): Anzeige
    {
        $am = new \DateTimeImmutable(self::JETZT);
        $stelle = new Stelle('Firma '.$name, 'PHP-Entwickler', $am);
        $stelle->setBeschreibung($text, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ba-'.$name.'-'.uniqid(), $am);
        $anzeige->setUrl('https://'.$name.'.firma.example/stelle');
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        // „Gemerkt“ allein zählt seit #344 nur ab der Schwelle; Vorrang und kein Mindest-Score gelten mit dem Wunsch „Bewerben“
        if (Bewerbungsstand::Interessant === $stand) {
            $sichtung->bewerbenWuenschen($am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->persist(new Bewertung($sichtung, Bewertungsantwort::pruefen([
            'score' => $score, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => [],
        ]), 'claude-haiku-5-5', 1, $am));
        $this->em()->flush();

        return $anzeige;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Arbeitsmodell;
use App\Entity\Bewertung;
use App\Entity\Datengrundlage;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\BewertungRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BewertungRepositoryTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testSpeichertAlleFelderDerBewertung(): void
    {
        $sichtung = $this->trefferAnlegen($this->jobsuchendenAnlegen('a@example.org'));
        $this->bewertungAnlegen($sichtung, 78, '2026-12-10 10:00:00', 'claude-haiku-5-5', 1);
        $this->em()->clear();

        $bewertung = $this->repository()->findAll()[0];

        self::assertSame($sichtung->getId(), $bewertung->getSichtung()->getId());
        self::assertSame(78, $bewertung->getScore());
        self::assertSame('Bewertung mit 78', $bewertung->getBegruendung());
        self::assertSame(['Symfony', 'Hybrid'], $bewertung->getPro());
        self::assertSame(['5 Jahre Erfahrung gefordert'], $bewertung->getContra());
        self::assertSame(Datengrundlage::Mittel, $bewertung->getDatengrundlage());
        self::assertSame(55000, $bewertung->getAusText()->gehaltMin);
        self::assertSame(65000, $bewertung->getAusText()->gehaltMax);
        self::assertSame(Arbeitsmodell::Hybrid, $bewertung->getAusText()->arbeitsmodell);
        self::assertSame(['Symfony', 'Docker'], $bewertung->getAusText()->techStack);
        self::assertSame('senior', $bewertung->getAusText()->seniority);
        self::assertSame('claude-haiku-5-5', $bewertung->getModell());
        self::assertSame(1, $bewertung->getPromptVersion());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 10:00:00'), $bewertung->getErstelltAm());
    }

    public function testLeereAngabenAusDemTextBleibenLeer(): void
    {
        $sichtung = $this->trefferAnlegen($this->jobsuchendenAnlegen('a@example.org'));
        $antwort = Bewertungsantwort::pruefen(['score' => 10, 'begruendung' => 'Passt nicht.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'duenn']);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable()));
        $this->em()->flush();
        $this->em()->clear();

        $bewertung = $this->repository()->findAll()[0];

        self::assertTrue($bewertung->getAusText()->istLeer());
        self::assertSame([], $bewertung->getPro());
    }

    public function testEineNeueBewertungKommtDazuUndDieNeuesteIstAktuell(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $sichtung = $this->trefferAnlegen($jobsuchender);
        $andere = $this->trefferAnlegen($jobsuchender);
        $this->bewertungAnlegen($sichtung, 40, '2026-12-10 10:00:00', 'claude-haiku-5-5', 1);
        $this->bewertungAnlegen($sichtung, 85, '2026-12-11 10:00:00', 'claude-sonnet-5-5', 2);
        $this->bewertungAnlegen($sichtung, 60, '2026-12-09 10:00:00', 'claude-haiku-5-5', 1);
        $this->bewertungAnlegen($andere, 20, '2026-12-12 10:00:00', 'claude-haiku-5-5', 1);
        $this->em()->clear();

        $aktuelle = $this->repository()->aktuelleVon($this->sichtung($sichtung));

        self::assertNotNull($aktuelle);
        self::assertSame(85, $aktuelle->getScore());
        self::assertSame('claude-sonnet-5-5', $aktuelle->getModell());
        self::assertSame(2, $aktuelle->getPromptVersion());

        $alle = $this->repository()->findBy(['sichtung' => $sichtung->getId()], ['erstelltAm' => 'ASC']);
        self::assertSame([60, 40, 85], array_map(static fn (Bewertung $b): int => $b->getScore(), $alle));
    }

    public function testBeiGleichemZeitpunktIstDieZuletztAngelegteAktuell(): void
    {
        $sichtung = $this->trefferAnlegen($this->jobsuchendenAnlegen('a@example.org'));
        $this->bewertungAnlegen($sichtung, 40, '2026-12-10 10:00:00', 'claude-haiku-5-5', 1);
        $this->bewertungAnlegen($sichtung, 70, '2026-12-10 10:00:00', 'claude-haiku-5-5', 1);
        $this->em()->clear();

        self::assertSame(70, $this->repository()->aktuelleVon($this->sichtung($sichtung))?->getScore());
    }

    public function testOhneBewertungGibtEsKeineAktuelle(): void
    {
        $sichtung = $this->trefferAnlegen($this->jobsuchendenAnlegen('a@example.org'));

        self::assertNull($this->repository()->aktuelleVon($sichtung));
    }

    public function testEineBewertungLaesstSichNichtAendern(): void
    {
        $klasse = new \ReflectionClass(Bewertung::class);

        foreach ($klasse->getProperties() as $eigenschaft) {
            if ('id' === $eigenschaft->getName()) {
                continue;
            }
            self::assertTrue($eigenschaft->isReadOnly(), \sprintf('Bewertung::$%s muss readonly sein.', $eigenschaft->getName()));
        }
        foreach ($klasse->getMethods(\ReflectionMethod::IS_PUBLIC) as $methode) {
            if ('__construct' === $methode->getName()) {
                continue;
            }
            self::assertMatchesRegularExpression('/^get[A-Z]/', $methode->getName(), 'Bewertung hat nur Getter.');
        }
    }

    public function testWirdMitDerSichtungGeloescht(): void
    {
        $sichtung = $this->trefferAnlegen($this->jobsuchendenAnlegen('a@example.org'));
        $this->bewertungAnlegen($sichtung, 50, '2026-12-10 10:00:00', 'claude-haiku-5-5', 1);

        $this->em()->getConnection()->executeStatement('DELETE FROM sichtung WHERE id = ?', [$sichtung->getId()]);

        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM bewertung'));
    }

    private function bewertungAnlegen(Sichtung $sichtung, int $score, string $am, string $modell, int $promptVersion): void
    {
        $antwort = Bewertungsantwort::pruefen([
            'score' => $score,
            'begruendung' => 'Bewertung mit '.$score,
            'pro' => ['Symfony', 'Hybrid'],
            'contra' => ['5 Jahre Erfahrung gefordert'],
            'datengrundlage' => 'mittel',
            'aus_text' => ['gehalt_min' => 55000, 'gehalt_max' => 65000, 'arbeitsmodell' => 'hybrid', 'tech_stack' => ['Symfony', 'Docker'], 'seniority' => 'senior'],
        ]);
        $this->em()->persist(new Bewertung($this->sichtung($sichtung), $antwort, $modell, $promptVersion, new \DateTimeImmutable($am)));
        $this->em()->flush();
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler', $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function sichtung(Sichtung $sichtung): Sichtung
    {
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);

        return $geladen;
    }

    private function repository(): BewertungRepository
    {
        return self::getContainer()->get(BewertungRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

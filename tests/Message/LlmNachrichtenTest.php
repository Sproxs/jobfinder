<?php

declare(strict_types=1);

namespace App\Tests\Message;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\BewertungenNachholen;
use App\Message\TrefferBewerten;
use App\Message\TrefferNeuBewerten;
use App\MessageHandler\BewertungenNachholenMessageHandler;
use App\Service\Bewertung\BewertungAnstossen;
use App\Service\Bewertung\NeuBewerten;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Messages zum Bewerten tragen nie den API-Key, nur IDs (ADR 0006, #118): Der Key wird erst im Worker unmittelbar
 * vor dem Call aus dem Jobsuchenden gelesen und entschlüsselt.
 */
final class LlmNachrichtenTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string KEY = 'sk-ant-api03-geheim-0123456789abcdefghijklmnopqrstuvwxyz';

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function nachrichten(): iterable
    {
        yield 'TrefferBewerten' => [TrefferBewerten::class];
        yield 'BewertungenNachholen' => [BewertungenNachholen::class];
        yield 'TrefferNeuBewerten' => [TrefferNeuBewerten::class];
    }

    /**
     * @param class-string $klasse
     */
    #[DataProvider('nachrichten')]
    public function testDieNachrichtHatNurIdsUndZeitpunkte(string $klasse): void
    {
        $eigenschaften = (new \ReflectionClass($klasse))->getProperties();
        self::assertNotSame([], $eigenschaften);

        foreach ($eigenschaften as $eigenschaft) {
            $typ = $eigenschaft->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $typ, $eigenschaft->getName());
            self::assertContains($typ->getName(), ['int', \DateTimeImmutable::class], \sprintf('%s::$%s darf weder Key noch Text tragen', $klasse, $eigenschaft->getName()));
        }
    }

    public function testImTransportStehtWederDerKeyNochSeinGeheimtext(): void
    {
        $container = self::getContainer();
        $container->set(Llm::class, $this->llmBauen(new LlmAnbieterAttrappe(daten: ['score' => 1])));
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($jobsuchender, self::KEY);
        $em = $container->get(EntityManagerInterface::class);
        $em->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony', 'Hybrid', new \DateTimeImmutable('2026-12-01')));
        $treffer = [$this->trefferAnlegen($jobsuchender, 'Erster'), $this->trefferAnlegen($jobsuchender, 'Zweiter')];

        // Alle Wege, auf denen eine Message zum Bewerten entsteht
        $container->get(BewertungAnstossen::class)->fuerNeueTreffer($treffer);
        $container->get(NeuBewerten::class)->alleOffenen($jobsuchender);
        $container->get(BewertungenNachholenMessageHandler::class)(new BewertungenNachholen());

        $inhalte = $container->get(Connection::class)->fetchFirstColumn('SELECT body || headers FROM messenger_messages');
        self::assertGreaterThanOrEqual(5, \count($inhalte), 'TrefferBewerten, TrefferNeuBewerten und der nächste Schritt des Nachholens');
        $geheimtext = $jobsuchender->getApiKeyVerschluesselt();
        self::assertNotNull($geheimtext);
        foreach ($inhalte as $inhalt) {
            self::assertIsString($inhalt);
            self::assertStringNotContainsString(self::KEY, $inhalt);
            self::assertStringNotContainsString('sk-ant-', $inhalt);
            self::assertStringNotContainsString($geheimtext, $inhalt);
            self::assertStringNotContainsString('apiKey', $inhalt, 'auch kein serialisierter Jobsuchender');
        }
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-02 10:00:00');
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($stelle);
        $em->persist($sichtung);
        $em->flush();

        return $sichtung;
    }
}

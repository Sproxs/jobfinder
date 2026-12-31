<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\LlmTextwahl;
use App\Service\ClaudeAbo\AboAufgabeAnstossen;
use App\Service\Llm\Prompts;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;

/**
 * Die typischen Fehlschläge der festen Regeln (tests/Fixtures/bewerbungsadresse-ki/README.md, #326): Die Regeln erkennen
 * keine Bewerbungsadresse; mit der Antwort der KI (Attrappe, ohne Netz) gilt die Adresse, als Wahl der KI kenntlich.
 */
final class TextlesungFixturesTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function fehlschlaege(): iterable
    {
        // Echte BA-Anzeige, anonymisiert (#299, tests/Fixtures/bewerbungsadresse/README.md)
        yield 'Adresse nach der Anschrift' => ['bewerbungsadresse/freemail-3-unklar.json', 'erika.muster.nicht-echt@gmx.at', 'E-Mail: erika.muster.nicht-echt@gmx.at'];
        yield 'Schick uns eine E-Mail' => ['bewerbungsadresse-ki/schick-uns-eine-mail.md', 'team@example.org', 'Kein langes Anschreiben, kein Online-Formular: Schick uns einfach eine E-Mail an team@example.org mit deinem Lebenslauf und wir melden uns innerhalb einer Woche.'];
        yield 'Rückfragen und Bewerbungen an' => ['bewerbungsadresse-ki/rueckfragen-und-bewerbungen.md', 'erika.muster@example.org', 'erika.muster@example.org'];
    }

    #[DataProvider('fehlschlaege')]
    public function testDieRegelnScheiternDieKiFindetDieAdresse(string $datei, string $adresse, string $fundstelle): void
    {
        self::bootKernel();
        $text = self::text(__DIR__.'/../../Fixtures/'.$datei);
        $regeln = (new Bewerbungsadresssuche())->imText($text);
        self::assertNotSame(Adressstand::Bewerbungsadresse, $regeln->stand(), 'ein Fehlschlag der festen Regeln');
        self::assertFalse($regeln->portalVerlangt);

        $anbieter = new LlmAnbieterAttrappe(daten: ['bewerbungsadresse' => $adresse, 'mail_ausgeschlossen' => false, 'begruendung' => 'Die Anzeige bittet um Bewerbungen an diese Adresse.']);
        $container = self::getContainer();
        $wahl = new LlmTextwahl($this->llmBauen($anbieter), $container->get(Prompts::class), $container->get(Bewerbungsadressenablage::class), $container->get(ClockInterface::class), new NullLogger(), $container->get(AboAufgabeAnstossen::class));
        $sichtung = $this->treffer($text);

        $auswahl = $wahl->waehlen($sichtung);
        $ergebnis = $auswahl->anwendenImText($regeln)->bewerbungsadresse();

        self::assertNotNull($ergebnis);
        self::assertSame($adresse, $ergebnis->adresse);
        self::assertTrue($ergebnis->vonKi);
        self::assertSame($fundstelle, $ergebnis->fundstelle);
        self::assertStringContainsString(json_encode($text, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG), $anbieter->anfragen[0]->eingabe, 'der ganze Text');
    }

    /**
     * Der Anzeigentext: bei einer gespeicherten BA-Antwort ihre Beschreibung, sonst die Datei selbst.
     */
    private static function text(string $pfad): string
    {
        $inhalt = (string) file_get_contents($pfad);
        if (!str_ends_with($pfad, '.json')) {
            return $inhalt;
        }
        $daten = json_decode($inhalt, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);
        self::assertIsString($daten['stellenangebotsBeschreibung']);

        return $daten['stellenangebotsBeschreibung'];
    }

    private function treffer(string $text): Sichtung
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $this->jobsuchenderAendern($jobsuchender, static fn (Jobsuchender $j) => $j->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-29 09:00:00')));
        $verwaltet = $em->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'Stelle', $am);
        $stelle->setBeschreibung($text, $am);
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $em->persist($stelle);
        $em->persist(new Anzeige($stelle, 'ba', 'ref-fixture', $am));
        $em->persist($sichtung);
        $em->flush();

        return $sichtung;
    }
}

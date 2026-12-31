<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Ansprechpartner\GelesenerAnsprechpartner;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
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
 * Ansprechpartner in anonymisierten Anzeigentexten (tests/Fixtures/ansprechpartner-ki/README.md, #331): Recruiting-Kontakt,
 * nur fachlicher Kontakt, mehrere Personen, ohne Person. Die Antwort der KI ist eine Attrappe (ohne Netz), so wie eine
 * richtige Antwort aussähe; geprüft wird, was der Jobfinder davon übernimmt.
 */
final class AnsprechpartnerFixturesTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    /**
     * @return iterable<string, array{string, list<array<string, string>>, list<array{name: string, rolle: ?string, email: ?string, telefon: ?string}>}>
     */
    public static function texte(): iterable
    {
        yield 'Recruiting-Kontakt' => [
            'bewerbungsadresse-ki/rueckfragen-und-bewerbungen.json',
            [['name' => 'Erika Muster', 'rolle' => '', 'email' => 'muster@example.org', 'telefon' => '00000/000000']],
            [['name' => 'Erika Muster', 'rolle' => null, 'email' => 'muster@example.org', 'telefon' => '00000/000000']],
        ];
        yield 'nur fachlicher Kontakt' => [
            'bewerbungsadresse/unklar-3.json',
            [['name' => 'Erika Muster', 'rolle' => 'Einrichtungsleitung', 'email' => '', 'telefon' => '+49 000 0000000']],
            [['name' => 'Erika Muster', 'rolle' => 'Einrichtungsleitung', 'email' => null, 'telefon' => '+49 000 0000000']],
        ];
        yield 'mehrere Personen' => [
            'ansprechpartner-ki/mehrere-personen.json',
            [
                ['name' => 'Frau Erika Beispiel', 'rolle' => 'Personalabteilung', 'email' => 'personal@example.org', 'telefon' => '+49 000 0000001'],
                ['name' => 'Herr Muster', 'rolle' => 'inhaltliche Fragen', 'email' => 'muster@example.org', 'telefon' => '+49 000 0000000'],
                ['name' => 'Lisa Vertretung', 'rolle' => 'Schwerbehindertenvertretung', 'email' => 'sbv@example.org', 'telefon' => ''],
            ],
            [
                ['name' => 'Frau Erika Beispiel', 'rolle' => 'Personalabteilung', 'email' => 'personal@example.org', 'telefon' => '+49 000 0000001'],
                ['name' => 'Herr Muster', 'rolle' => 'inhaltliche Fragen', 'email' => 'muster@example.org', 'telefon' => '+49 000 0000000'],
            ],
        ];
        yield 'ohne Person' => ['bewerbungsadresse-ki/schick-uns-eine-mail.json', [], []];
        yield 'ohne Person, KI erfindet eine' => [
            'bewerbungsadresse-ki/schick-uns-eine-mail.json',
            [['name' => 'Max Mustermann', 'rolle' => 'Recruiting', 'email' => 'jobs@example.org', 'telefon' => '']],
            [],
        ];
    }

    /**
     * @param list<array<string, string>>                                                 $antwort
     * @param list<array{name: string, rolle: ?string, email: ?string, telefon: ?string}> $erwartet
     */
    #[DataProvider('texte')]
    public function testUebernimmtNurWasImTextSteht(string $datei, array $antwort, array $erwartet): void
    {
        self::bootKernel();
        $text = self::text(__DIR__.'/../../Fixtures/'.$datei);
        $anbieter = new LlmAnbieterAttrappe(daten: ['bewerbungsadresse' => '', 'mail_ausgeschlossen' => false, 'begruendung' => 'Gelesen.', 'ansprechpartner' => $antwort]);
        $container = self::getContainer();
        $wahl = new LlmTextwahl($this->llmBauen($anbieter), $container->get(Prompts::class), $container->get(Bewerbungsadressenablage::class), $container->get(ClockInterface::class), new NullLogger(), $container->get(AboAufgabeAnstossen::class));

        $auswahl = $wahl->waehlen($this->treffer($text));

        self::assertSame($erwartet, array_map(static fn (GelesenerAnsprechpartner $person): array => $person->alsArray(), $auswahl->personen ?? []));
    }

    private static function text(string $pfad): string
    {
        $daten = json_decode((string) file_get_contents($pfad), true, 512, \JSON_THROW_ON_ERROR);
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

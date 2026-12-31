<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\LlmWebseitenwahl;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitensuche;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Was der Jobfinder von der Wahl der KI auf der Webseite der Firma übernimmt (#327, E1, E7, F3): nur Adressen, die
 * auf den abgerufenen Seiten stehen, keine für einen anderen Zweck und info@ oder kontakt@ nur, wenn die Seite
 * ausdrücklich um Bewerbungen dorthin bittet.
 */
final class LlmWebseitenwahlTest extends KernelTestCase
{
    private const string SEITE = "Bewerbungen bitte an personal@muster-gmbh.example senden.\n\nImpressum: Muster GmbH, info@muster-gmbh.example\n\nFragen zum Datenschutz: datenschutz@muster-gmbh.example";

    #[TestWith(['personal@muster-gmbh.example', 'personal@muster-gmbh.example'])]
    #[TestWith(['PERSONAL@muster-gmbh.example ', 'personal@muster-gmbh.example'])]
    #[TestWith(['', null])]
    #[TestWith(['bewerbung@muster-gmbh.example', null])]
    #[TestWith(['info@muster-gmbh.example', null])]
    #[TestWith(['datenschutz@muster-gmbh.example', null])]
    public function testUebernimmtNurAdressenVonDenSeitenDieInFrageKommen(string $antwort, ?string $gilt): void
    {
        $auswahl = $this->wahl()->auswerten($this->suche(self::SEITE), ['bewerbungsadresse' => $antwort, 'begruendung' => 'Begründung.']);

        self::assertSame($gilt, $auswahl->adresse);
    }

    public function testInfoNurWennDieSeiteAusdruecklichUmBewerbungenDorthinBittet(): void
    {
        $suche = $this->suche('Ihre Bewerbung senden Sie bitte an info@muster-gmbh.example.');

        self::assertSame('info@muster-gmbh.example', $this->wahl()->auswerten($suche, ['bewerbungsadresse' => 'info@muster-gmbh.example', 'begruendung' => 'Die Seite bittet darum.'])->adresse);
    }

    public function testEineAntwortOhneSchemaIstGescheitert(): void
    {
        $auswahl = $this->wahl()->auswerten($this->suche(self::SEITE), ['adresse' => 'personal@muster-gmbh.example']);

        self::assertNull($auswahl->adresse);
        self::assertFalse($auswahl->istOffen());
    }

    /**
     * Kriterium 2: Aus der Antwort auf den Suchauftrag übernimmt der Jobfinder höchstens 3 Links, nur solche, die er
     * abrufen darf; keiner ist eine gültige Antwort, eine ohne Liste nicht.
     */
    public function testAusDerSucheHoechstensDreiLinksOderKeiner(): void
    {
        $wahl = $this->wahl();

        self::assertSame(
            ['https://a.example/', 'https://b.example/', 'https://c.example/'],
            $wahl->sucheAuswerten(['links' => ['https://www.stepstone.de/cmp/muster', 'https://a.example/', 'https://a.example/', 'https://b.example/', 'https://c.example/', 'https://d.example/'], 'begruendung' => 'Gefunden.']),
        );
        self::assertSame([], $wahl->sucheAuswerten(['links' => [], 'begruendung' => 'Keine Webseite gefunden.']));
        self::assertNull($wahl->sucheAuswerten(['begruendung' => 'Ohne Liste.']));
    }

    private function suche(string $text): Webseitensuche
    {
        $seite = 'https://www.muster-gmbh.example/karriere';
        $adressen = (new Bewerbungsadresssuche())->imText($text);
        $fundseiten = [];
        foreach ($adressen->funde as $fund) {
            $fundseiten[$fund->adresse] = $seite;
        }

        return Webseitensuche::abrufOffen(1, new \DateTimeImmutable('2026-12-31 10:00:00'), [$seite], true)
            ->abgerufen(new \DateTimeImmutable('2026-12-31 10:00:00'), [new Webseite($seite, Abrufergebnis::Gelesen, true)], $adressen, $fundseiten);
    }

    private function wahl(): LlmWebseitenwahl
    {
        self::bootKernel();

        return self::getContainer()->get(LlmWebseitenwahl::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\AnschreibenUeber;
use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresstext;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\LlmAdresswahl;
use App\Service\Bewerbungsadresse\LlmWebseitenwahl;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Bewerbungsadresse\Webseitensuche;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\Prompts;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Die Seite der Stelle für die KI (#364): Die Anfrage zur Auswahl der Bewerbungsadresse in der Originalanzeige und auf
 * der Webseite der Firma enthält je Adresse Überschrift und höchstens 300 Zeichen Umgebung je Seite, nicht mehr und
 * nichts aus dem Konto (Regel 3); Bewerbungs- und Personaladressen nur für Fragen zur Bewerbung kann die KI wählen, info@,
 * Datenschutz und bei ausgeschlossener Mail nicht (Regel 4, K5). Überschrift und Umgebung bleiben wie die Zeile dauerhaft
 * an der Anzeige gespeichert, auch nach der Auswahl, bis die Anzeige gelöscht wird.
 */
final class SeiteDerStelleKiTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string LINK = 'https://www.muster-gmbh.example/karriere/stellen/buchhalter';

    private const string LEBENSLAUF = 'Lebenslauf: zehn Jahre Kreditorenbuchhaltung';

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testAnfrageInDerOriginalanzeigeMitUeberschriftUndUmgebung(): void
    {
        $sichtung = $this->treffer();
        $originalanzeige = new Originalanzeige(self::LINK, new \DateTimeImmutable('2027-01-01 10:00:00'), Abrufergebnis::Gelesen, $this->adressenDerSeite()->ausOriginalanzeige(self::LINK));

        $anfrage = self::getContainer()->get(LlmAdresswahl::class)->anfrage($sichtung, $originalanzeige);

        $this->pruefeAnfrage($anfrage);
    }

    public function testAnfrageAufDerWebseiteMitUeberschriftUndUmgebung(): void
    {
        $sichtung = $this->treffer();

        $anfrage = self::getContainer()->get(LlmWebseitenwahl::class)->anfrage($sichtung, $this->webseitensuche($this->adressenDerSeite()));

        $this->pruefeAnfrage($anfrage);
        self::assertStringContainsString('"seite":"'.self::LINK.'"', (string) $anfrage?->eingabe);
    }

    public function testBeidePromptsNennenUmgebungUndPersonaladressenFuerFragen(): void
    {
        $prompts = self::getContainer()->get(Prompts::class);
        foreach ([LlmAdresswahl::PROMPT, LlmWebseitenwahl::PROMPT_AUSWAHL] as $name) {
            $prompt = $prompts->laden($name);
            self::assertSame(2, $prompt->version, $name);
            foreach (['`ueberschrift`', '`davor`', '`danach`', 'nur für Fragen zur Bewerbung', 'Formular', 'fachliche Fragen'] as $teil) {
                self::assertStringContainsString($teil, $prompt->text, $name.': '.$teil);
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function faelle(): iterable
    {
        $formular = '<form><button>Jetzt online bewerben</button></form>';
        yield 'jobs@ für Fragen neben einem Formular' => [$formular.'<p>Fragen zur Bewerbung? jobs@muster.example</p>', 'jobs@muster.example', 'jobs@muster.example'];
        yield 'ausgeschlossene Mail' => ['<p>Bitte keine Bewerbungen per E-Mail.</p>'.$formular.'<p>Fragen zur Bewerbung? jobs@muster.example</p>', 'jobs@muster.example', null];
        yield 'Datenschutz' => [$formular.'<p>Fragen zum Datenschutz? jobs@muster.example</p>', 'jobs@muster.example', null];
        yield 'Datenschutz-Adresse' => [$formular.'<p>Fragen zur Bewerbung? datenschutz@muster.example</p>', 'datenschutz@muster.example', null];
        yield 'info@ für Fragen' => [$formular.'<p>Fragen zur Bewerbung? info@muster.example</p>', 'info@muster.example', null];
    }

    /**
     * K5 je Fall, für Webseite und Originalanzeige: Was die KI wählt, übernimmt der Jobfinder nur bei jobs@ für Fragen;
     * bei ausgeschlossener Mail fragt er die KI gar nicht.
     */
    #[DataProvider('faelle')]
    public function testPersonaladresseFuerFragenKannGewaehltWerden(string $html, string $antwort, ?string $gilt): void
    {
        $adressen = (new Bewerbungsadresssuche())->imAdresstext(Adresstext::ausHtml('<h1>Buchhalter (m/w/d) bei der Muster GmbH</h1>'.$html));
        $suche = $this->webseitensuche($adressen);
        $originalanzeige = new Originalanzeige(self::LINK, new \DateTimeImmutable('2027-01-01 10:00:00'), Abrufergebnis::Gelesen, $adressen->ausOriginalanzeige(self::LINK));
        $daten = ['bewerbungsadresse' => $antwort, 'begruendung' => 'Die Seite nennt sie für Fragen zur Bewerbung.'];
        $sichtung = $this->treffer();
        $webseitenwahl = self::getContainer()->get(LlmWebseitenwahl::class);
        $adresswahl = self::getContainer()->get(LlmAdresswahl::class);

        if ($adressen->portalVerlangt) {
            self::assertNull($gilt);
            self::assertNull($webseitenwahl->anfrage($sichtung, $suche), 'Mail ausgeschlossen: keine Auswahl');
            self::assertNull($adresswahl->anfrage($sichtung, $originalanzeige));

            return;
        }
        $aufDerWebseite = $suche->mitAuswahl($webseitenwahl->auswerten($suche, $daten));
        $inDerOriginalanzeige = $originalanzeige->mitAuswahl($adresswahl->auswerten($originalanzeige, $daten));

        self::assertSame($gilt, $aufDerWebseite->bewerbungsadresse()?->adresse, 'Webseite');
        self::assertSame($gilt, $inDerOriginalanzeige->adressen->nachAuswahl($inDerOriginalanzeige->auswahl->adresse)->bewerbungsadresse()?->adresse, 'Originalanzeige');
    }

    public function testUmgebungBleibtWieDieZeileAuchNachDerAuswahl(): void
    {
        $stelle = new Stelle('Muster GmbH', 'Buchhalter (m/w/d)', new \DateTimeImmutable('2027-01-01'));
        $anzeige = new Anzeige($stelle, 'ba', '10000-364', new \DateTimeImmutable('2027-01-01'));
        $originalanzeigen = self::getContainer()->get(Originalanzeigenablage::class);
        $webseiten = self::getContainer()->get(Webseitenablage::class);
        $adressen = $this->adressenDerSeite();
        $originalanzeige = new Originalanzeige(self::LINK, new \DateTimeImmutable('2027-01-01 10:00:00'), Abrufergebnis::Gelesen, $adressen->ausOriginalanzeige(self::LINK));
        $suche = $this->webseitensuche($adressen);
        $offen = Adressauswahl::offen(7, new \DateTimeImmutable('2027-01-01 10:00:00'));
        $gewaehlt = Adressauswahl::gewaehlt('jobs@muster-gmbh.example', 'Für Fragen zur Bewerbung genannt.');

        $originalanzeigen->speichern($anzeige, $originalanzeige->mitAuswahl($offen));
        $webseiten->speichern($anzeige, $suche->mitAuswahl($offen));
        $offeneOriginalanzeige = $originalanzeigen->lesen($anzeige);
        $offeneSuche = $webseiten->lesen($anzeige);
        $originalanzeigen->aktualisieren($anzeige, $originalanzeige->mitAuswahl($gewaehlt));
        $webseiten->speichern($anzeige, $suche->mitAuswahl($gewaehlt));

        self::assertNotNull($offeneOriginalanzeige);
        self::assertNotNull($offeneSuche);
        self::assertSame('Ihr Kontakt', $offeneOriginalanzeige->adressen->funde[0]->ueberschrift);
        self::assertStringContainsString('Erika Beispiel', $offeneOriginalanzeige->adressen->funde[0]->davor);
        self::assertSame('Ihr Kontakt', $offeneSuche->adressen->funde[0]->ueberschrift);
        self::assertStringContainsString('Telefon', $offeneSuche->adressen->funde[0]->danach);
        foreach ([$originalanzeigen->lesen($anzeige)?->adressen->funde[0], $webseiten->lesen($anzeige)?->adressen->funde[0]] as $fund) {
            self::assertNotNull($fund);
            self::assertSame('Fragen zur Bewerbung? jobs@muster-gmbh.example', $fund->fundstelle, 'die Zeile bleibt');
            self::assertSame('Ihr Kontakt', $fund->ueberschrift, 'nach der Auswahl weiter gespeichert');
            self::assertStringContainsString('Erika Beispiel', $fund->davor, 'nach der Auswahl weiter gespeichert');
            self::assertStringContainsString('Telefon', $fund->danach, 'nach der Auswahl weiter gespeichert');
        }
    }

    private function pruefeAnfrage(?LlmAnfrage $anfrage): void
    {
        self::assertNotNull($anfrage);
        $eingabe = $anfrage->eingabe;
        $json = substr($eingabe, (int) strpos($eingabe, '<adressen>') + \strlen('<adressen>'), -\strlen('</adressen>'));
        $funde = json_decode(trim($json), true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($funde);
        self::assertCount(1, $funde);
        $fund = $funde[0];
        self::assertIsArray($fund);
        self::assertSame('jobs@muster-gmbh.example', $fund['adresse']);
        self::assertSame('Fragen zur Bewerbung? jobs@muster-gmbh.example', $fund['zeile']);
        self::assertSame('Ihr Kontakt', $fund['ueberschrift']);
        self::assertIsString($fund['davor']);
        self::assertIsString($fund['danach']);
        self::assertLessThanOrEqual(300, mb_strlen($fund['davor']));
        self::assertLessThanOrEqual(300, mb_strlen($fund['danach']));
        self::assertStringEndsWith("Ihr Kontakt\nErika Beispiel, Personalreferentin", $fund['davor']);
        self::assertStringStartsWith('Telefon 0000 000000', $fund['danach']);
        // Nicht die ganze Seite: Anfang und Ende der Seite fehlen
        self::assertStringNotContainsString('Seitenanfang', $eingabe);
        self::assertStringNotContainsString('Seitenende', $eingabe);
        // Nichts aus dem Konto
        self::assertStringNotContainsString('anna@example.org', $eingabe);
        self::assertStringNotContainsString(self::LEBENSLAUF, $eingabe);
        self::assertStringNotContainsString('Hybrid', $eingabe);
    }

    private function adressenDerSeite(): \App\Service\Bewerbungsadresse\Adressergebnis
    {
        $fuell = str_repeat('Wir sind ein Team aus Menschen, die gern zusammen arbeiten. ', 10);
        $html = '<h1>Buchhalter (m/w/d) bei der Muster GmbH</h1><p>Seitenanfang. '.$fuell.'</p><h2>Ihr Kontakt</h2>'
            .'<p>Erika Beispiel, Personalreferentin</p><form><button>Jetzt online bewerben</button></form>'
            .'<p>Fragen zur Bewerbung? jobs@muster-gmbh.example</p><p>Telefon 0000 000000</p><p>'.$fuell.' Seitenende.</p>';

        return (new Bewerbungsadresssuche())->imAdresstext(Adresstext::ausHtml($html));
    }

    private function webseitensuche(\App\Service\Bewerbungsadresse\Adressergebnis $adressen): Webseitensuche
    {
        $fundseiten = [];
        foreach ($adressen->funde as $fund) {
            $fundseiten[$fund->adresse] = self::LINK;
        }
        $am = new \DateTimeImmutable('2027-01-01 10:00:00');

        return Webseitensuche::abrufOffen(1, $am, [self::LINK], true)->abgerufen($am, [new Webseite(self::LINK, Abrufergebnis::Gelesen, true)], $adressen, $fundseiten);
    }

    private function treffer(): Sichtung
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->jobsuchenderAendern($jobsuchender, static function (Jobsuchender $j): void {
            $j->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-29 09:00:00'));
            $j->anschreibenUeberAendern(AnschreibenUeber::ApiKey);
        });
        $verwaltet = $em->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $em->persist(new Kandidatenprofil($verwaltet, self::LEBENSLAUF, 'Hybrid', $am));
        $stelle = new Stelle('Muster GmbH', 'Buchhalter (m/w/d)', $am);
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $em->persist($stelle);
        $em->persist($sichtung);
        $em->flush();

        return $sichtung;
    }
}

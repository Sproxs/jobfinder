<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Suchprofil;
use App\Service\Ba\BaAbfrage;
use App\Service\Llm\LlmAnbieter;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Übersicht zum eigenen Konto in den Einstellungen (Konzept § 4.1, ADR 0007, E4): eigene LLM-Calls und die
 * Quellenläufe der eigenen Abfragen, nie die anderer Jobsuchender.
 */
final class EinstellungenKontouebersichtTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // jetzt: 25.11.2026 10:00 in Berlin
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:00:00', new \DateTimeZone('Europe/Berlin')));
    }

    public function testOhneKeyUndOhneSuchprofilSagtDieUebersichtWasFehlt(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#konto h2', 'Übersicht zu deinem Konto');
        self::assertSelectorTextContains('#konto-llm .api-key-zustand', 'API-Key: fehlt');
        self::assertSelectorTextContains('#konto-llm .nicht-eingerichtet', 'LLM nicht eingerichtet');
        self::assertSelectorTextContains('#konto-llm .nicht-eingerichtet', 'Kein API-Key hinterlegt');
        self::assertSelectorTextContains('#konto-llm .limit', 'Heute 0 von 300 Calls');
        self::assertSelectorNotExists('#konto-llm .modell');
        self::assertSelectorTextContains('#konto-llm', 'Keine LLM-Calls in den letzten 30 Tagen');
        self::assertSelectorTextContains('#konto-quellenlaeufe', 'Du hast kein aktives Suchprofil');
        self::assertSelectorNotExists('#konto table');
    }

    public function testMitGueltigemKeyIstErHinterlegt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .api-key-zustand', 'API-Key: hinterlegt');
        self::assertSelectorNotExists('#konto-llm .nicht-eingerichtet');
    }

    public function testMitAbgewiesenemKeyIstErUngueltig(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $this->apiKeyAlsUngueltigMarkieren($jobsuchender, new \DateTimeImmutable('2026-11-24 10:00:00'));
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .api-key-zustand', 'API-Key: ungültig');
        self::assertSelectorTextContains('#konto-llm .nicht-eingerichtet', 'Anthropic hat ihn abgewiesen');
    }

    public function testEinNichtEntschluesselbarerKeyIstUngueltig(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyNichtEntschluesselbar($jobsuchender);
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .api-key-zustand', 'API-Key: ungültig');
        self::assertSelectorTextContains('#konto-llm .nicht-eingerichtet', 'neu eingeben');
    }

    public function testZeigtNurDenEigenenVerbrauchJeZweckUndModellMitLimit(): void
    {
        // Eingestellt ist inzwischen ein anderes Modell als das, mit dem die Calls stattfanden
        self::getContainer()->set(LlmAnbieter::class, new LlmAnbieterAttrappe(modell: 'claude-opus-5-5'));
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender->setTageslimit(40);
        $andere = $this->jobsuchendenAnlegen('andere@example.org');
        $this->apiKeyHinterlegen($andere);
        // Eigene Calls: heute 2, in den letzten 30 Tagen 4 (der vom 26.10. liegt davor), dazu eine Testanfrage.
        // LLM_MODELL hat in den 30 Tagen gewechselt: Bewerten lief erst mit Haiku, dann mit Sonnet.
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 5000, 600, $jobsuchender, 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-11-25 00:05:00', LlmZweck::Bewerten, 4000, 500, $jobsuchender, 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-11-24 23:55:00', LlmZweck::Bewerten, 3000, 400, $jobsuchender, 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-10-27 00:00:00', LlmZweck::Bewerten, 2000, 300, $jobsuchender, 'claude-haiku-5-5');
        $this->llmCallAnlegen('2026-10-26 23:59:00', LlmZweck::Bewerten, 99999, 9999, $jobsuchender, 'claude-haiku-5-5');
        $this->llmCallAnlegen('2026-11-20 12:00:00', LlmZweck::Probe, 60, 15, $jobsuchender, 'claude-haiku-5-5');
        // Calls der anderen: dürfen nirgends mitzählen, auch ihr Modell erscheint nicht
        $this->llmCallAnlegen('2026-11-25 09:30:00', LlmZweck::Bewerten, 700000, 70000, $andere, 'claude-fremd-1');
        $this->llmCallAnlegen('2026-11-25 09:31:00', LlmZweck::Vorausfuellen, 800000, 80000, $andere);
        $this->llmCallAnlegen('2026-11-10 09:31:00', LlmZweck::Probe, 900000, 90000, $andere);
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .api-key-zustand', 'API-Key: hinterlegt');
        self::assertSelectorTextContains('#konto-llm .limit', 'Heute 2 von 40 Calls');
        self::assertSelectorNotExists('#konto-llm .fehler');

        self::assertSame(
            ['Zweck', 'Modell', 'Calls heute', 'Tokens heute (Input / Output)', 'Calls 30 Tage', 'Tokens 30 Tage (Input / Output)'],
            $crawler->filter('#konto-llm thead th')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        $zeilen = $crawler->filter('#konto-llm tbody tr');
        self::assertCount(3, $zeilen, 'Je Zweck und Modell eine Zeile; Vorausfüllen hat nur die andere genutzt');
        self::assertSame(
            ['Bewerten', 'claude-haiku-5-5', '0', '0 / 0', '1', '2.000 / 300'],
            $zeilen->eq(0)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['Bewerten', 'claude-sonnet-5-5', '2', '9.000 / 1.100', '3', '12.000 / 1.500'],
            $zeilen->eq(1)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['Testanfrage', 'claude-haiku-5-5', '0', '0 / 0', '1', '60 / 15'],
            $zeilen->eq(2)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['2', '9.000 / 1.100', '5', '14.060 / 1.815'],
            $crawler->filter('#konto-llm tfoot td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSelectorTextNotContains('#konto', 'Vorausfüllen');
        self::assertSelectorTextNotContains('#konto', 'claude-fremd-1');
        // Das Modell kommt aus den protokollierten Calls, nicht aus der aktuellen Einstellung LLM_MODELL
        self::assertSelectorTextNotContains('#konto', 'claude-opus-5-5');
    }

    /**
     * Wegen Guthaben abgelehnte Calls stehen in den Summen je Zweck, gekennzeichnet, zählen aber nicht in „heute X von Y“
     * (#285).
     */
    public function testWegenGuthabenAbgelehnteCallsSindGekennzeichnetUndZaehlenNichtFuersLimit(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender->setTageslimit(2);
        $jobsuchender->setTageslimitAnschreiben(1);
        $this->llmCallAnlegen('2026-11-25 08:00:00', LlmZweck::Bewerten, 1000, 100, $jobsuchender);
        $this->llmCallAnlegen('2026-11-25 08:30:00', LlmZweck::Bewerten, 0, 0, $jobsuchender, abgelehnt: true);
        $this->llmCallAnlegen('2026-11-25 08:40:00', LlmZweck::Anschreiben, 0, 0, $jobsuchender, 'claude-sonnet-5-5', abgelehnt: true);
        $this->llmCallAnlegen('2026-11-20 08:30:00', LlmZweck::Bewerten, 0, 0, $jobsuchender, abgelehnt: true);
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .limit', 'Heute 1 von 2 Calls');
        self::assertSelectorTextContains('#konto-llm .limit-anschreiben', 'Anschreiben: heute 0 von 1 Calls');
        self::assertSelectorNotExists('#konto-llm .fehler');
        $zeilen = $crawler->filter('#konto-llm tbody tr');
        self::assertSame(
            ['Bewerten', 'claude-haiku-5-5', '2 (davon 1 wegen Guthaben abgelehnt)', '1.000 / 100', '3 (davon 2 wegen Guthaben abgelehnt)', '1.000 / 100'],
            $zeilen->eq(0)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['Anschreiben', 'claude-sonnet-5-5', '1 (davon 1 wegen Guthaben abgelehnt)', '0 / 0', '1 (davon 1 wegen Guthaben abgelehnt)', '0 / 0'],
            $zeilen->eq(1)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['3 (davon 2 wegen Guthaben abgelehnt)', '1.000 / 100', '4 (davon 3 wegen Guthaben abgelehnt)', '1.000 / 100'],
            $crawler->filter('#konto-llm tfoot td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
    }

    public function testWarntWennDasEigeneTageslimitErreichtIst(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender->setTageslimit(2);
        $this->llmCallAnlegen('2026-11-25 08:00:00', LlmZweck::Bewerten, 1, 1, $jobsuchender);
        $this->llmCallAnlegen('2026-11-25 08:01:00', LlmZweck::Bewerten, 1, 1, $jobsuchender);
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .limit', 'Heute 2 von 2 Calls');
        self::assertSelectorTextContains('#konto-llm .fehler', 'Tageslimit erreicht');
    }

    public function testZeigtAnschreibenGetrenntMitEigenemTageslimitUndModell(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender->setTageslimit(2);
        $jobsuchender->setTageslimitAnschreiben(3);
        $this->llmCallAnlegen('2026-11-25 08:00:00', LlmZweck::Bewerten, 1, 1, $jobsuchender);
        $this->llmCallAnlegen('2026-11-25 08:01:00', LlmZweck::Anschreiben, 2000, 700, $jobsuchender, modell: 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-11-25 08:02:00', LlmZweck::Anschreiben, 2000, 700, $jobsuchender, modell: 'claude-sonnet-5-5');
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/einstellungen');

        // Anschreiben zählen nicht für das Tageslimit des Bewertens
        self::assertSelectorTextContains('#konto-llm .limit', 'Heute 1 von 2 Calls');
        self::assertSelectorTextContains('#konto-llm .limit-anschreiben', 'Anschreiben: heute 2 von 3 Calls für Entwürfe und Überarbeitungen');
        self::assertSelectorTextContains('#konto-llm .limit-anschreiben', 'claude-sonnet-5-5');
        self::assertSelectorNotExists('#konto-llm .fehler');
        $zweck = $crawler->filter('#konto-llm tbody tr')->each(static fn ($zeile): string => trim($zeile->filter('td')->first()->text()));
        self::assertSame(['Bewerten', 'Anschreiben'], $zweck);
    }

    public function testWarntWennDasTageslimitFuerAnschreibenErreichtIst(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender->setTageslimitAnschreiben(1);
        $this->llmCallAnlegen('2026-11-25 08:01:00', LlmZweck::Anschreiben, 2000, 700, $jobsuchender, modell: 'claude-sonnet-5-5');
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .fehler', 'Tageslimit für Anschreiben erreicht');
        self::assertSelectorTextNotContains('#konto-llm', 'unbewertete Treffer werden morgen nachgeholt');
    }

    public function testZeigtDieQuellenlaeufeDerEigenenAbfragenMitAllenAngaben(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->wohnortSetzen($jobsuchender, 'München', 48.137, 11.575);
        $this->suchprofilAnlegen($jobsuchender, ['PHP', 'Symfony'], 25);
        $php = new BaAbfrage('PHP', 'München', 25, false);
        $symfony = new BaAbfrage('Symfony', 'München', 25, false);
        $this->laufAnlegen($php, '2026-11-25 04:30:00', QuellenLaufArt::Regulaer, abgerufen: 120, neu: 7, vollstaendig: true);
        $this->laufAnlegen($symfony, '2026-11-25 04:31:00', QuellenLaufArt::Regulaer, abgerufen: 3, neu: 0, vollstaendig: false, fehler: 'HTTP 503');
        $this->laufAnlegen($php, '2026-11-21 03:00:00', QuellenLaufArt::VollAbgleich, abgerufen: 950, neu: 12, vollstaendig: true);
        $this->laufAnlegen($php, '2026-11-25 08:30:00', QuellenLaufArt::Regulaer, beendet: false);
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertSame(
            ['Quelle', 'Art', 'Suchbegriff', 'Gestartet', 'Abgerufen', 'Neu', 'Vollständig', 'Fehler'],
            $crawler->filter('#konto-quellenlaeufe thead th')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        $zeilen = $crawler->filter('#konto-quellenlaeufe tbody tr');
        self::assertCount(4, $zeilen);
        $zellen = static fn (int $zeile): array => $zeilen->eq($zeile)->filter('td')->each(static fn ($zelle): string => trim($zelle->text()));

        // neueste zuerst
        self::assertSame(['ba', 'regulär', '„PHP“ in München (25 km)', '25.11.2026 08:30', 'läuft oder abgebrochen', ''], $zellen(0));
        self::assertSame(['ba', 'regulär', '„Symfony“ in München (25 km)', '25.11.2026 04:31', '3', '0', 'nein', 'HTTP 503'], $zellen(1));
        self::assertSame(['ba', 'regulär', '„PHP“ in München (25 km)', '25.11.2026 04:30', '120', '7', 'ja', ''], $zellen(2));
        self::assertSame(['ba', 'Voll-Abgleich', '„PHP“ in München (25 km)', '21.11.2026 03:00', '950', '12', 'ja', ''], $zellen(3));

        self::assertSelectorTextContains('#konto-quellenlaeufe .zusammengelegt', 'zusammengelegt');
        self::assertSelectorTextContains('#konto-quellenlaeufe .zusammengelegt', 'pro Abfrage');
    }

    /**
     * Abnahmekriterium „bei 390 px ohne seitliches Scrollen“: Die Inhaltsspalte ist für acht Spalten nebeneinander
     * zu schmal. Beide Tabellen der Übersicht sind deshalb gestapelt ausgezeichnet, und jede Zelle trägt ihren
     * Spaltennamen; was die Klasse bewirkt, hält `GestapelteTabellenTest` fest.
     */
    public function testBeideTabellenDerUebersichtStehenGestapeltFuerSchmaleBildschirme(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $this->wohnortSetzen($jobsuchender, 'München', 48.137, 11.575);
        $this->suchprofilAnlegen($jobsuchender, ['PHP'], 25);
        $php = new BaAbfrage('PHP', 'München', 25, false);
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 5000, 600, $jobsuchender);
        $this->llmCallAnlegen('2026-11-24 09:00:00', LlmZweck::Probe, 60, 15, $jobsuchender, 'claude-sonnet-5-5');
        $this->laufAnlegen($php, '2026-11-25 04:30:00', QuellenLaufArt::Regulaer, abgerufen: 3, neu: 0, vollstaendig: false, fehler: 'HTTP 503');
        $this->laufAnlegen($php, '2026-11-25 08:30:00', QuellenLaufArt::Regulaer, beendet: false);
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/einstellungen');

        $tabellen = $crawler->filter('#konto table');
        self::assertCount(2, $tabellen, 'LLM-Calls und Quellenläufe');
        self::assertCount(2, $crawler->filter('#konto .tabelle-rahmen > table.tabelle.gestapelt'));
        $zellen = $crawler->filter('#konto tbody td, #konto tfoot td');
        self::assertGreaterThan(20, $zellen->count());
        foreach ($zellen as $zelle) {
            self::assertInstanceOf(\DOMElement::class, $zelle);
            self::assertNotSame('', $zelle->getAttribute('data-spalte'), 'Zelle ohne Spaltennamen: '.trim($zelle->textContent));
        }
        self::assertCount(0, $crawler->filter('#konto [style]'), 'Keine Breiten oder Umbruchregeln am Element');
    }

    public function testLaeufeVonAbfragenAndererJobsuchenderErscheinenNicht(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->wohnortSetzen($jobsuchender, 'München', 48.137, 11.575);
        $this->suchprofilAnlegen($jobsuchender, ['PHP'], 25);
        // Ein inaktives Suchprofil ergibt keine Abfrage, auch wenn es früher Läufe dazu gab
        $this->suchprofilAnlegen($jobsuchender, ['Rust'], 25, aktiv: false);
        $andere = $this->jobsuchendenAnlegen('andere@example.org');
        $this->wohnortSetzen($andere, 'Hamburg', 53.551, 9.993);
        $this->suchprofilAnlegen($andere, ['Pflegefachkraft', 'PHP'], 40);
        // Dieselbe Abfrage wie die eigene, nur anders geschrieben: zusammengelegt, zählt also auch als eigene
        $dritter = $this->jobsuchendenAnlegen('dritter@example.org');
        $this->wohnortSetzen($dritter, 'münchen', 48.137, 11.575);
        $this->suchprofilAnlegen($dritter, ['php'], 25);

        $this->laufAnlegen(new BaAbfrage('php', 'münchen', 25, false), '2026-11-25 04:30:00', abgerufen: 120, neu: 7, vollstaendig: true);
        $this->laufAnlegen(new BaAbfrage('Pflegefachkraft', 'Hamburg', 40, false), '2026-11-25 04:31:00', abgerufen: 55, neu: 5, vollstaendig: true);
        $this->laufAnlegen(new BaAbfrage('PHP', 'Hamburg', 40, false), '2026-11-25 04:32:00', abgerufen: 66, neu: 6, vollstaendig: true);
        $this->laufAnlegen(new BaAbfrage('Rust', 'München', 25, false), '2026-11-20 04:30:00', abgerufen: 77, neu: 1, vollstaendig: true);
        // anderer Umkreis und ohne Vermittler: andere Abfragen als die eigene
        $this->laufAnlegen(new BaAbfrage('PHP', 'München', 50, false), '2026-11-25 04:33:00', abgerufen: 88, neu: 8, vollstaendig: true);
        $this->laufAnlegen(new BaAbfrage('PHP', 'München', 25, true), '2026-11-25 04:34:00', abgerufen: 99, neu: 9, vollstaendig: true);
        // Läufe ohne Abfrage (Feed) gehören niemandem
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new QuellenLauf('arbeitnow', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-11-25 05:00:00')));
        $em->flush();
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/einstellungen');

        $zeilen = $crawler->filter('#konto-quellenlaeufe tbody tr');
        self::assertCount(1, $zeilen);
        // Der Suchbegriff erscheint in der eigenen Schreibweise, nicht in der des Dritten
        self::assertSame(
            ['ba', 'regulär', '„PHP“ in München (25 km)', '25.11.2026 04:30', '120', '7', 'ja', ''],
            $zeilen->eq(0)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        $seite = $crawler->filter('main')->text();
        foreach (['Pflegefachkraft', 'Hamburg', 'Rust', 'münchen', '50 km', 'ohne Vermittler', 'arbeitnow'] as $fremd) {
            self::assertStringNotContainsString($fremd, $seite);
        }
    }

    public function testMitSuchprofilAberOhneLaufGibtEsEinenHinweis(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->suchprofilAnlegen($jobsuchender, ['PHP'], 25);
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-quellenlaeufe', 'Noch kein Quellenlauf');
        self::assertSelectorNotExists('#konto-quellenlaeufe table');
    }

    public function testZeigtHoechstensDieLetztenZwanzigLaeufe(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->suchprofilAnlegen($jobsuchender, ['PHP'], 25);
        // ohne gefundenen Wohnort wird deutschlandweit abgefragt
        $abfrage = BaAbfrage::deutschlandweit('PHP', false);
        for ($i = 1; $i <= 22; ++$i) {
            $this->laufAnlegen($abfrage, \sprintf('2026-11-%02d 04:30:00', $i), abgerufen: $i, neu: 0, vollstaendig: true, flush: false);
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/einstellungen');

        $zeilen = $crawler->filter('#konto-quellenlaeufe tbody tr');
        self::assertCount(20, $zeilen);
        self::assertStringContainsString('22.11.2026 04:30', $zeilen->eq(0)->text());
        self::assertStringContainsString('„PHP“ deutschlandweit', $zeilen->eq(0)->text());
        self::assertStringContainsString('03.11.2026 04:30', $zeilen->eq(19)->text());
    }

    private function llmCallAnlegen(string $berlinerZeit, LlmZweck $zweck, int $input, int $output, Jobsuchender $jobsuchender, string $modell = 'claude-haiku-5-5', bool $abgelehnt = false): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new LlmVerbrauch($jobsuchender, $zweck, $modell, $input, $output, new \DateTimeImmutable($berlinerZeit, new \DateTimeZone('Europe/Berlin')), wegenGuthabenAbgelehnt: $abgelehnt));
        $em->flush();
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords, int $umkreisKm, bool $aktiv = true): void
    {
        $am = new \DateTimeImmutable('2026-11-01 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }

    private function laufAnlegen(
        BaAbfrage $abfrage,
        string $gestartet,
        QuellenLaufArt $art = QuellenLaufArt::Regulaer,
        int $abgerufen = 0,
        int $neu = 0,
        bool $vollstaendig = false,
        ?string $fehler = null,
        bool $beendet = true,
        bool $flush = true,
    ): void {
        $start = new \DateTimeImmutable($gestartet);
        $lauf = new QuellenLauf('ba', $art, $abfrage->bezeichnung(), $start, $abfrage->schluessel());
        if ($beendet) {
            $lauf->beenden($start->modify('+2 minutes'), $abgerufen, $neu, $abgerufen - $neu, $vollstaendig, $fehler);
        }
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($lauf);
        if ($flush) {
            $em->flush();
        }
    }
}

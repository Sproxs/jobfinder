<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Bewerbungsansicht;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Datum einer Bewerbung ändern (#330, Konzept § 4.11): „Beworben am“ in der Detailansicht jeder Bewerbung mit Feld zum
 * Ändern; ein eigenes Datum geht in Tabelle und Sortierung vor, Funkstille und Verlauf bleiben (F7).
 */
final class BeworbenAmAendernTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-15 12:30:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
    }

    public function testDieDetailansichtZeigtBeworbenAmNurBeiBewerbungen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->treffer($anna, 'Beworben', [[Bewerbungsstand::Beworben, '2026-12-03 10:00']]);
        $abgesagt = $this->treffer($anna, 'Abgesagt', [[Bewerbungsstand::Beworben, '2026-11-20 10:00'], [Bewerbungsstand::Absage, '2026-12-01 10:00']]);
        $neu = $this->treffer($anna, 'Neu', []);
        $verworfen = $this->treffer($anna, 'Verworfen', [[Bewerbungsstand::Interessant, '2026-12-01 10:00'], [Bewerbungsstand::Verworfen, '2026-12-02 10:00']]);
        // Zurück auf „Neu“ oder „Interessant“: keine Bewerbung mehr, die Tabelle führt sie nicht
        $zurueckNeu = $this->treffer($anna, 'Zurück auf Neu', [[Bewerbungsstand::Beworben, '2026-12-01 10:00'], [Bewerbungsstand::Neu, '2026-12-02 10:00']]);
        $zurueckInteressant = $this->treffer($anna, 'Zurück auf Interessant', [[Bewerbungsstand::Gespraech, '2026-12-01 10:00'], [Bewerbungsstand::Interessant, '2026-12-02 10:00']]);
        // Verworfen nach einer laufenden Bewerbung, auch über „Interessant“: steht in der Tabelle, also mit Datum
        $spaeterVerworfen = $this->treffer($anna, 'Später verworfen', [[Bewerbungsstand::Beworben, '2026-11-25 10:00'], [Bewerbungsstand::Interessant, '2026-12-01 10:00'], [Bewerbungsstand::Verworfen, '2026-12-02 10:00']]);

        $crawler = $this->client->request('GET', '/treffer/'.$bewerbung->getId());
        self::assertResponseIsSuccessful();
        self::assertSame('03.12.2026', $crawler->filter('.detail-beworben-am-datum')->text());
        self::assertStringContainsString('(automatisch)', $crawler->filter('form.detail-beworben-am')->text());
        self::assertSame('', $crawler->filter('input#beworben_am')->attr('value'));
        self::assertSame('date', $crawler->filter('input#beworben_am')->attr('type'));
        self::assertSame('2026-12-15', $crawler->filter('input#beworben_am')->attr('max'));
        self::assertSame('2000-01-01', $crawler->filter('input#beworben_am')->attr('min'));

        $crawler = $this->client->request('GET', '/treffer/'.$abgesagt->getId());
        self::assertSame('20.11.2026', $crawler->filter('.detail-beworben-am-datum')->text(), 'auch abgeschlossene Bewerbungen');
        $crawler = $this->client->request('GET', '/treffer/'.$spaeterVerworfen->getId());
        self::assertSame('25.11.2026', $crawler->filter('.detail-beworben-am-datum')->text(), 'verworfen nach laufender Bewerbung');

        foreach ([$neu, $verworfen, $zurueckNeu, $zurueckInteressant] as $keineBewerbung) {
            $crawler = $this->client->request('GET', '/treffer/'.$keineBewerbung->getId());
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('form.detail-beworben-am'), (string) $keineBewerbung->getStelle()->getTitel());
            self::assertCount(0, $crawler->filter('input#beworben_am'));
        }
    }

    public function testEinEigenesDatumGehtInTabelleUndSortierungVorLeerenStelltDasAutomatischeWiederHer(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $spaeter = $this->treffer($anna, 'Später beworben', [[Bewerbungsstand::Beworben, '2026-12-10 09:00']]);
        $nachgetragen = $this->treffer($anna, 'Nachgetragen', [[Bewerbungsstand::Beworben, '2026-12-12 09:00']]);
        self::assertSame(['Nachgetragen', 'Später beworben'], $this->taetigkeiten($this->client->request('GET', '/bewerbungen')));

        $this->datumSpeichern($nachgetragen, '2026-11-25');

        self::assertResponseRedirects('/treffer/'.$nachgetragen->getId());
        $crawler = $this->client->followRedirect();
        self::assertSame('„Beworben am“ ist jetzt der 25.11.2026.', $crawler->filter('.hinweis.erfolg')->text());
        self::assertSame('25.11.2026', $crawler->filter('.detail-beworben-am-datum')->text());
        self::assertSame('12.12.2026', $crawler->filter('.detail-beworben-am-automatisch')->text());
        self::assertSame('2026-11-25', $crawler->filter('input#beworben_am')->attr('value'));
        self::assertSame('2026-11-25', $this->neuGeladen($nachgetragen)->getBeworbenAmEigen()?->format('Y-m-d'));

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertSame(['Später beworben', 'Nachgetragen'], $this->taetigkeiten($crawler));
        $zelle = $crawler->filter('#bewerbungszeile-'.$nachgetragen->getId().' .spalte-beworben');
        self::assertSame('25.11.2026', trim($zelle->text()));
        self::assertSame('2026-11-25 00:00:00', $zelle->attr('data-wert'), 'sortiert im Browser nach dem eigenen Datum');

        $this->datumSpeichern($nachgetragen, '');

        $crawler = $this->client->followRedirect();
        self::assertSame('„Beworben am“ ist wieder automatisch.', $crawler->filter('.hinweis.erfolg')->text());
        self::assertSame('12.12.2026', $crawler->filter('.detail-beworben-am-datum')->text());
        self::assertNull($this->neuGeladen($nachgetragen)->getBeworbenAmEigen());
        self::assertSame(['Nachgetragen', 'Später beworben'], $this->taetigkeiten($this->client->request('GET', '/bewerbungen')));
        self::assertNotNull($spaeter->getId());
    }

    public function testEinDatumInDerZukunftOderEinUngueltigesWirdMitHinweisAbgelehnt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->treffer($anna, 'Beworben', [[Bewerbungsstand::Beworben, '2026-12-03 10:00']]);
        $this->datumSpeichern($bewerbung, '2026-12-01');

        foreach (['2026-12-16' => 'Das Datum liegt in der Zukunft', '2026-02-30' => 'kein gültiges Datum', 'gestern' => 'kein gültiges Datum', '0000-01-01' => 'kein gültiges Datum'] as $eingabe => $hinweis) {
            $this->datumSpeichern($bewerbung, $eingabe);

            self::assertResponseRedirects('/treffer/'.$bewerbung->getId());
            $crawler = $this->client->followRedirect();
            self::assertStringContainsString($hinweis, $crawler->filter('.hinweis.fehler')->text(), $eingabe);
            self::assertSame('2026-12-01', $this->neuGeladen($bewerbung)->getBeworbenAmEigen()?->format('Y-m-d'), $eingabe.': unverändert');
        }

        $this->datumSpeichern($bewerbung, '2026-12-15');
        self::assertSame('2026-12-15', $this->neuGeladen($bewerbung)->getBeworbenAmEigen()?->format('Y-m-d'), 'heute geht');
    }

    public function testHeuteGiltNachEuropeBerlin(): void
    {
        // 23:30 UTC am 15.12. ist in Berlin schon der 16.12.
        self::mockTime(new \DateTimeImmutable('2026-12-15 23:30:00', new \DateTimeZone('UTC')));
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->treffer($anna, 'Beworben', [[Bewerbungsstand::Beworben, '2026-12-03 10:00']]);

        $crawler = $this->client->request('GET', '/treffer/'.$bewerbung->getId());
        self::assertSame('2026-12-16', $crawler->filter('input#beworben_am')->attr('max'));

        $this->datumSpeichern($bewerbung, '2026-12-16');
        self::assertSame('2026-12-16', $this->neuGeladen($bewerbung)->getBeworbenAmEigen()?->format('Y-m-d'));

        $this->datumSpeichern($bewerbung, '2026-12-17');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Das Datum liegt in der Zukunft', $crawler->filter('.hinweis.fehler')->text());
        self::assertSame('2026-12-16', $this->neuGeladen($bewerbung)->getBeworbenAmEigen()?->format('Y-m-d'));
    }

    public function testWirdDerTrefferNachNeuOderInteressantErneutZurBewerbungEntfaelltDasEigeneDatum(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $bewerbung = $this->treffer($anna, 'Wieder beworben', [[Bewerbungsstand::Beworben, '2026-12-03 10:00']]);
        $this->datumSpeichern($bewerbung, '2026-11-20');

        $this->standWaehlen($bewerbung, Bewerbungsstand::Interessant);
        self::assertSame('2026-11-20', $this->neuGeladen($bewerbung)->getBeworbenAmEigen()?->format('Y-m-d'));
        $this->standWaehlen($bewerbung, Bewerbungsstand::Beworben);

        self::assertNull($this->neuGeladen($bewerbung)->getBeworbenAmEigen());
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertSame('15.12.2026', trim($crawler->filter('#bewerbungszeile-'.$bewerbung->getId().' .spalte-beworben')->text()));
    }

    public function testFunkstilleUndVerlaufBleibenUnveraendert(): void
    {
        $anna = $this->anmelden('anna@example.org');
        // Seit dem 01.11. kein Standwechsel: Funkstille
        $bewerbung = $this->treffer($anna, 'Funkstille', [[Bewerbungsstand::Beworben, '2026-11-01 10:00']]);
        $verlaufVorher = $this->verlauf($bewerbung);
        $crawler = $this->client->request('GET', '/treffer/'.$bewerbung->getId());
        self::assertCount(1, $crawler->filter('.funkstille'));

        $this->datumSpeichern($bewerbung, '2026-12-14');

        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('.funkstille'), 'Funkstille rechnet weiter mit dem Standwechsel');
        self::assertCount(2, $crawler->filter('table.detail-verlauf tbody tr'));
        $gespeichert = $this->neuGeladen($bewerbung);
        self::assertSame($verlaufVorher, $this->verlauf($gespeichert));
        self::assertSame('2026-11-01 10:00:00', $gespeichert->getStandGeaendertAm()?->format('Y-m-d H:i:s'));
        self::assertSame(Bewerbungsstand::Beworben, $gespeichert->getBewerbungsstand());
    }

    public function testFremderTrefferErgibt404UngueltigesTokenWirdAbgewiesen(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsBewerbung = $this->treffer($bernd, 'Bernds Bewerbung', [[Bewerbungsstand::Beworben, '2026-12-03 10:00']]);
        $anna = $this->anmelden('anna@example.org');
        $annasBewerbung = $this->treffer($anna, 'Annas Bewerbung', [[Bewerbungsstand::Beworben, '2026-12-03 10:00']]);
        $token = $this->token($annasBewerbung);
        $notizenToken = (string) $this->client->request('GET', '/treffer/'.$annasBewerbung->getId())->filter('form.detail-notizen input[name="_token"]')->attr('value');

        $this->client->request('POST', '/treffer/'.$berndsBewerbung->getId().'/beworben-am', ['_token' => $token, 'beworben_am' => '2026-12-01']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/999999/beworben-am', ['_token' => $token, 'beworben_am' => '2026-12-01']);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/treffer/'.$annasBewerbung->getId().'/beworben-am', ['_token' => 'falsch', 'beworben_am' => '2026-12-01']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$annasBewerbung->getId().'/beworben-am', ['beworben_am' => '2026-12-01']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$annasBewerbung->getId().'/beworben-am', ['_token' => $notizenToken, 'beworben_am' => '2026-12-01']);
        self::assertResponseStatusCodeSame(403, 'das Token der Notizen gilt nicht');

        self::assertNull($this->neuGeladen($berndsBewerbung)->getBeworbenAmEigen());
        self::assertNull($this->neuGeladen($annasBewerbung)->getBeworbenAmEigen());
    }

    public function testZurueckAufNeuOderInteressantErgibt400(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $trefferJeStand = [];
        foreach ([Bewerbungsstand::Neu, Bewerbungsstand::Interessant] as $zurueck) {
            $trefferJeStand[] = [$zurueck, $this->treffer($anna, 'Zurück auf '.$zurueck->value, [[Bewerbungsstand::Beworben, '2026-12-03 10:00']])];
        }

        foreach ($trefferJeStand as [$zurueck, $treffer]) {
            // Gültiges Token, solange der Treffer eine Bewerbung war
            $token = $this->token($treffer);
            $this->standWaehlen($treffer, $zurueck);

            $this->client->request('POST', '/treffer/'.$treffer->getId().'/beworben-am', ['_token' => $token, 'beworben_am' => '2026-12-01']);

            self::assertResponseStatusCodeSame(400, $zurueck->value);
            self::assertNull($this->neuGeladen($treffer)->getBeworbenAmEigen(), $zurueck->value);
        }
    }

    private function datumSpeichern(Sichtung $sichtung, string $datum): void
    {
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/beworben-am', ['_token' => $this->token($sichtung), 'beworben_am' => $datum]);
    }

    private function token(Sichtung $sichtung): string
    {
        return (string) $this->client->request('GET', '/treffer/'.$sichtung->getId())->filter('form.detail-beworben-am input[name="_token"]')->attr('value');
    }

    private function standWaehlen(Sichtung $sichtung, Bewerbungsstand $stand): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $this->client->submit($crawler->filter('form.detail-stand')->form(), ['stand' => $stand->value]);
        self::assertResponseRedirects('/treffer/'.$sichtung->getId());
    }

    /**
     * @return list<string>
     */
    private function taetigkeiten(Crawler $crawler): array
    {
        return $crawler->filter('#bewerbungstabelle tr.bewerbungszeile .spalte-taetigkeit')->each(static fn (Crawler $zelle): string => trim($zelle->text()));
    }

    /**
     * @return list<string>
     */
    private function verlauf(Sichtung $sichtung): array
    {
        return array_map(
            static fn (StandVerlauf $v): string => \sprintf('%s→%s@%s', $v->getVon()?->value, $v->getNach()->value, $v->getAm()->format('Y-m-d H:i:s')),
            $sichtung->getVerlauf(),
        );
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function tabelleWaehlen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $jobsuchender->bewerbungsansichtWaehlen(Bewerbungsansicht::Tabelle);
        $this->em()->flush();

        return $jobsuchender;
    }

    /**
     * Ein Treffer, der am 1.11.2026 um 08:00 zum Treffer wurde und dann die Stände zu den angegebenen Zeitpunkten
     * durchläuft.
     *
     * @param list<array{Bewerbungsstand, string}> $wechsel
     */
    private function treffer(Jobsuchender $jobsuchender, string $titel, array $wechsel): Sichtung
    {
        $am = new \DateTimeImmutable('2026-11-01 08:00:00');
        $stelle = new Stelle('Beispiel GmbH', $titel, $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        foreach ($wechsel as [$stand, $zeitpunkt]) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable($zeitpunkt));
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function neuGeladen(Sichtung $sichtung): Sichtung
    {
        $this->em()->clear();
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertNotNull($geladen);

        return $geladen;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

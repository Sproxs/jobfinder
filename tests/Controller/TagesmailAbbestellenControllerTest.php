<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Repository\JobsuchenderRepository;
use App\Service\Tagesmail\TagesmailAbbestellung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Tagesmail ohne Anmeldung abbestellen (#262, Konzept § 4.8): Der signierte Link aus der Mail zeigt eine Seite mit
 * einem Knopf, erst der Knopf schaltet aus. Der POST nach RFC 8058 (List-Unsubscribe-Post) braucht kein CSRF-Token,
 * wirkt aber nur mit gültiger Signatur.
 */
final class TagesmailAbbestellenControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string EINGESCHALTET = '2026-12-20 10:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-25 09:30:00'));
    }

    public function testDerLinkZeigtEineSeiteMitKnopfUndAendertNichts(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');

        $this->client->request('GET', $this->pfad($anna));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Tagesmail abbestellen');
        self::assertSelectorExists('form[method="post"] button:contains("Tagesmail abbestellen")');
        self::assertTrue($this->neuGeladen($anna)->istTagesmailEingeschaltet(), 'der Abruf allein schaltet nichts aus');
    }

    public function testErstDerKnopfSchaltetAusOhneAnzumelden(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');
        $this->client->request('GET', $this->pfad($anna));

        $this->client->submitForm('Tagesmail abbestellen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Die Tagesmail ist abbestellt');
        self::assertFalse($this->neuGeladen($anna)->istTagesmailEingeschaltet());

        $this->client->request('GET', '/einstellungen');
        self::assertResponseRedirects('/anmelden', message: 'der Link meldet nicht an');
    }

    public function testDieSeitenZeigenKeineDatenDesKontos(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');
        $this->wohnortSetzen($anna, 'Musterstadt', 52.5, 13.4);

        $this->client->request('GET', $this->pfad($anna));
        $seite = (string) $this->client->getResponse()->getContent();
        $this->client->submitForm('Tagesmail abbestellen');
        $danach = (string) $this->client->getResponse()->getContent();

        foreach ([$seite, $danach] as $inhalt) {
            self::assertStringNotContainsString('anna@example.org', $inhalt);
            self::assertStringNotContainsString('anna', $inhalt);
            self::assertStringNotContainsString('Musterstadt', $inhalt);
        }
    }

    public function testEinZweitesMalOhneFehler(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');

        $this->client->request('POST', $this->pfad($anna));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->pfad($anna));
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Tagesmail abbestellen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Die Tagesmail ist abbestellt');
        self::assertFalse($this->neuGeladen($anna)->istTagesmailEingeschaltet());
    }

    /**
     * Der Link hängt nur am Konto, nicht am Zeitpunkt der Mail oder am Einschalten: Ein Link aus einer Mail von vor
     * einer Pause wirkt auch nach dem erneuten Einschalten, Wochen später.
     */
    public function testDerLinkFunktioniertAuchInAelterenMails(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');
        $alterPfad = $this->pfad($anna);
        $anna->tagesmailAusschalten();
        self::mockTime(new \DateTimeImmutable('2027-03-01 08:00:00'));
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2027-03-01 08:00:00'));
        $this->em()->flush();

        $this->client->request('POST', $alterPfad);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->neuGeladen($anna)->istTagesmailEingeschaltet());
    }

    /**
     * RFC 8058: Das Mailprogramm schickt `List-Unsubscribe=One-Click` per POST an den Link, ohne Cookie und ohne
     * CSRF-Token.
     */
    public function testEinKlickAbbestellenNachRfc8058OhneCsrfToken(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');

        $this->client->request('POST', $this->pfad($anna), ['List-Unsubscribe' => 'One-Click']);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->neuGeladen($anna)->istTagesmailEingeschaltet());
    }

    /**
     * @return iterable<string, array{\Closure(string, string): string}>
     */
    public static function veraenderteLinks(): iterable
    {
        yield 'andere Konto-ID' => [static fn (string $pfad, string $fremd): string => preg_replace('~/(\d+)\.~', '/9$1.', $pfad) ?? ''];
        yield 'Signatur verändert' => [static fn (string $pfad, string $fremd): string => substr($pfad, 0, -1).('A' === substr($pfad, -1) ? 'B' : 'A')];
        yield 'Signatur gekürzt' => [static fn (string $pfad, string $fremd): string => substr($pfad, 0, -2)];
        yield 'ohne Signatur' => [static fn (string $pfad, string $fremd): string => preg_replace('~\.[^/]*$~', '.', $pfad) ?? ''];
        yield 'nur die ID' => [static fn (string $pfad, string $fremd): string => preg_replace('~\.[^/]*$~', '', $pfad) ?? ''];
        yield 'Signatur eines anderen Kontos' => [static fn (string $pfad, string $fremd): string => preg_replace('~\.[^/]*$~', substr($fremd, (int) strrpos($fremd, '.')), $pfad) ?? ''];
        yield 'Unsinn' => [static fn (string $pfad, string $fremd): string => '/tagesmail-abbestellen/unsinn'];
    }

    /**
     * @param \Closure(string, string): string $veraendern
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('veraenderteLinks')]
    public function testEinVeraenderterLinkErgibtDieFehlerseiteUndAendertNichts(\Closure $veraendern): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');
        $bernd = $this->kontoMitTagesmail('bernd@example.org');
        $pfad = $veraendern($this->pfad($anna), $this->pfad($bernd));
        self::assertNotSame($this->pfad($anna), $pfad);

        $this->client->request('GET', $pfad);
        $this->assertFehlerseite();

        $this->client->request('POST', $pfad, ['List-Unsubscribe' => 'One-Click']);
        $this->assertFehlerseite();

        self::assertTrue($this->neuGeladen($anna)->istTagesmailEingeschaltet());
        self::assertTrue($this->neuGeladen($bernd)->istTagesmailEingeschaltet());
    }

    /**
     * Ein gelöschtes Konto sieht aus wie ein ungültiger Link: gleiche Seite, gleicher Status. So verrät der Link nicht,
     * ob es das Konto gibt.
     */
    public function testBeiGeloeschtemKontoSiehtDieSeiteAusWieBeiEinemUngueltigenLink(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');
        $pfad = $this->pfad($anna);
        $this->client->request('GET', '/tagesmail-abbestellen/unsinn');
        $ungueltig = $this->client->getResponse();

        $this->em()->remove($anna);
        $this->em()->flush();

        $this->client->request('GET', $pfad);
        $geloescht = $this->client->getResponse();
        self::assertSame($ungueltig->getStatusCode(), $geloescht->getStatusCode());
        self::assertSame($ungueltig->getContent(), $geloescht->getContent());

        $this->client->request('POST', $pfad);
        self::assertSame($ungueltig->getStatusCode(), $this->client->getResponse()->getStatusCode());
        self::assertSame($ungueltig->getContent(), $this->client->getResponse()->getContent());
    }

    /**
     * Der Link kann nur die Tagesmail ausschalten: Stunde, Wochentage, Mindest-Score und alles andere bleiben, und
     * andere Konten ändert er nicht.
     */
    public function testDerLinkSchaltetNurDieTagesmailDiesesKontosAus(): void
    {
        $anna = $this->kontoMitTagesmail('anna@example.org');
        $anna->tagesmailEinstellen(9, [1, 3, 5], 80);
        $bernd = $this->kontoMitTagesmail('bernd@example.org');
        $this->em()->flush();

        $this->client->request('POST', $this->pfad($anna), ['stunde' => '3', 'mindest_score' => '0', 'email' => 'x@example.org']);

        $anna = $this->neuGeladen($anna);
        self::assertFalse($anna->istTagesmailEingeschaltet());
        self::assertSame(9, $anna->getTagesmailStunde());
        self::assertSame([1, 3, 5], $anna->getTagesmailWochentage());
        self::assertSame(80, $anna->getTagesmailMindestScore());
        self::assertSame('anna@example.org', $anna->getEmail());
        self::assertTrue($this->neuGeladen($bernd)->istTagesmailEingeschaltet());
    }

    private function assertFehlerseite(): void
    {
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h2', 'Dieser Link gilt nicht');
        self::assertSelectorNotExists('form button');
        $inhalt = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('anna', $inhalt);
        self::assertStringNotContainsString('bernd', $inhalt);
    }

    private function kontoMitTagesmail(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $jobsuchender->tagesmailEinschalten(new \DateTimeImmutable(self::EINGESCHALTET));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function pfad(Jobsuchender $jobsuchender): string
    {
        $link = self::getContainer()->get(TagesmailAbbestellung::class)->link($jobsuchender);
        $pfad = parse_url($link, \PHP_URL_PATH);
        self::assertIsString($pfad);

        return $pfad;
    }

    private function neuGeladen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $id = $jobsuchender->getId();
        $this->em()->clear();
        $neu = self::getContainer()->get(JobsuchenderRepository::class)->find($id);
        self::assertNotNull($neu);

        return $neu;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

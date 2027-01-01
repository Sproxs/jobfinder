<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

/**
 * Hinweise und Meldungen des Rahmens (#346): Was `base.html.twig` heute auf jeder Seite zeigt, zeigt auch
 * `neu/base.html.twig`. Gerendert ohne Schalter, weil ein wartendes Konto kein Admin ist und das neue Design bis zum
 * Umschalten (#361) nicht sieht.
 */
final class NeuerRahmenTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private Session $session;

    protected function setUp(): void
    {
        self::bootKernel();
        $request = new Request();
        $this->session = new Session(new MockArraySessionStorage());
        $request->setSession($this->session);
        self::getContainer()->get(RequestStack::class)->push($request);
    }

    public function testEinWartendesKontoSiehtDenHinweis(): void
    {
        $this->anmelden('wartend@example.org', zugelassen: false);

        $hinweis = $this->rahmen()->filter('#zulassung-wartet');

        self::assertSame('Dein Konto wartet auf die Zulassung durch den Admin. Bis dahin werden keine Stellen gesucht und bewertet.', $hinweis->text());
        self::assertSame('status', $hinweis->attr('role'));
    }

    public function testEinZugelassenesKontoSiehtKeinenHinweis(): void
    {
        $this->anmelden('anna@example.org');

        self::assertCount(0, $this->rahmen()->filter('#zulassung-wartet'));
    }

    public function testFehlerStehenObenUndErfolgeAlsMeldungUnten(): void
    {
        $this->anmelden('anna@example.org');
        $this->session->getFlashBag()->add('fehler', 'Der Key ist ungültig.');
        $this->session->getFlashBag()->add('erfolg', 'Gespeichert.');

        $rahmen = $this->rahmen();

        $fehler = $rahmen->filter('main .hinweis.fehler');
        self::assertSame('Der Key ist ungültig.', $fehler->text());
        self::assertSame('alert', $fehler->attr('role'));
        self::assertSame('status', $rahmen->filter('.meldungen')->attr('role'));
        self::assertStringContainsString('Gespeichert.', $rahmen->filter('.meldungen .meldung')->text());
    }

    public function testOhneMeldungKeinBereichFuerMeldungen(): void
    {
        $this->anmelden('anna@example.org');

        self::assertCount(0, $this->rahmen()->filter('.meldungen'));
    }

    public function testOhneAnmeldungLogoUndDatenschutz(): void
    {
        $rahmen = $this->rahmen();

        self::assertSame('neu tuer', $rahmen->filter('body')->attr('class'));
        self::assertSame('Jobfinder', trim($rahmen->filter('.logo')->text()));
        self::assertSame('Anbieter und Datenschutz', $rahmen->filter('.fuss-neu a')->text());
        self::assertCount(0, $rahmen->filter('.navigation-neu, .kontomenue'));
    }

    private function anmelden(string $email, bool $zugelassen = true): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email, zugelassen: $zugelassen);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($jobsuchender, 'main', $jobsuchender->getRoles()));
    }

    private function rahmen(): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render('neu/base.html.twig'));
    }
}

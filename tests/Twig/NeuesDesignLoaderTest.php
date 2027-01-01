<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Service\Design\NeuesDesign;
use App\Twig\NeuesDesignLoader;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Vorlagen des neuen Designs (#346): Ohne eigene Vorlage unter `neu/` erscheint die alte Seite im neuen Rahmen, mit
 * ihr die neue. Ohne Schalter bleibt alles beim Alten, auch wenn beide Fassungen im selben Twig-Cache liegen.
 */
final class NeuesDesignLoaderTest extends KernelTestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        self::bootKernel();
        $loader = new NeuesDesignLoader(new ArrayLoader([
            'base.html.twig' => 'alter Rahmen: {% block body %}{% endblock %}',
            'neu/base.html.twig' => 'neuer Rahmen: {% block body %}{% endblock %}',
            'seite/ohne_neue.html.twig' => "{% extends 'base.html.twig' %}{% block body %}alte Seite{% endblock %}",
            'seite/mit_neuer.html.twig' => "{% extends 'base.html.twig' %}{% block body %}alte Fassung{% endblock %}",
            'neu/seite/mit_neuer.html.twig' => "{% extends 'base.html.twig' %}{% block body %}neue Fassung{% endblock %}",
        ]), self::getContainer()->get(NeuesDesign::class));
        $this->twig = new Environment($loader, ['cache' => false]);
    }

    public function testOhneNeueVorlageErscheintDieAlteSeiteImNeuenRahmen(): void
    {
        $this->anfrage(mitSchalter: true);

        self::assertSame('neuer Rahmen: alte Seite', $this->twig->render('seite/ohne_neue.html.twig'));
    }

    public function testMitNeuerVorlageErscheintDieNeue(): void
    {
        $this->anfrage(mitSchalter: true);

        self::assertSame('neuer Rahmen: neue Fassung', $this->twig->render('seite/mit_neuer.html.twig'));
    }

    public function testOhneSchalterBleibtAllesAlt(): void
    {
        $this->anfrage(mitSchalter: false);

        self::assertSame('alter Rahmen: alte Seite', $this->twig->render('seite/ohne_neue.html.twig'));
        self::assertSame('alter Rahmen: alte Fassung', $this->twig->render('seite/mit_neuer.html.twig'));
    }

    public function testBeideFassungenLiegenGetrenntImCache(): void
    {
        $this->anfrage(mitSchalter: true);
        self::assertSame('neuer Rahmen: neue Fassung', $this->twig->render('seite/mit_neuer.html.twig'));

        $this->anfrage(mitSchalter: false);
        self::assertSame('alter Rahmen: alte Fassung', $this->twig->render('seite/mit_neuer.html.twig'));

        $this->anfrage(mitSchalter: true);
        self::assertSame('neuer Rahmen: neue Fassung', $this->twig->render('seite/mit_neuer.html.twig'));
    }

    public function testOhneAnfrageBleibtAllesAlt(): void
    {
        // Konsolenbefehle und Worker (Tagesmail, Mails) haben keine Anfrage.
        self::assertSame('alter Rahmen: alte Fassung', $this->twig->render('seite/mit_neuer.html.twig'));
    }

    public function testEinGefaelschtesCookieWirktNicht(): void
    {
        $request = new Request(cookies: [NeuesDesign::COOKIE => 'an.gefaelscht']);
        $this->requestStack()->push($request);

        self::assertSame('alter Rahmen: alte Seite', $this->twig->render('seite/ohne_neue.html.twig'));
    }

    private function anfrage(bool $mitSchalter): void
    {
        $stack = $this->requestStack();
        while (null !== $stack->pop()) {
        }

        $cookies = [];
        if ($mitSchalter) {
            $antwort = new Response();
            self::getContainer()->get(NeuesDesign::class)->einschalten(new Request(), $antwort);
            $cookies[NeuesDesign::COOKIE] = (string) $antwort->headers->getCookies()[0]->getValue();
        }
        $stack->push(new Request(cookies: $cookies));
    }

    private function requestStack(): RequestStack
    {
        return self::getContainer()->get(RequestStack::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Entity\Arbeitsmodell;
use App\Twig\NeuesDesignExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\Environment;

/**
 * Bausteine des neuen Designs (#346, `templates/neu/_bausteine.html.twig`): Passungszeichen nach
 * `docs/design/regeln.md` § 1, Reiter, Schalter, Dialog und Meldung ohne JavaScript.
 */
final class BausteineTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{?int, ?Arbeitsmodell, string, string, string}>
     */
    public static function zeichen(): iterable
    {
        yield 'Remote mit Score' => [91, Arbeitsmodell::Remote, 'Score 91 von 100', '0.09', 'rund'];
        yield 'Hybrid mit Score' => [75, Arbeitsmodell::Hybrid, 'Score 75 von 100', '0.25', 'bogen'];
        yield 'Vor Ort mit Score' => [50, Arbeitsmodell::VorOrt, 'Score 50 von 100', '0.50', 'eckig'];
        yield 'Homeoffice möglich wie Hybrid' => [68, Arbeitsmodell::HomeofficeMoeglich, 'Score 68 von 100', '0.32', 'bogen'];
        yield 'unbekanntes Arbeitsmodell eckig' => [30, Arbeitsmodell::Unbekannt, 'Score 30 von 100', '0.70', 'eckig'];
        yield 'ohne Arbeitsmodell eckig' => [100, null, 'Score 100 von 100', '0.00', 'eckig'];
        yield 'Score 0' => [0, Arbeitsmodell::Remote, 'Score 0 von 100', '1.00', 'rund'];
        yield 'ohne Score' => [null, Arbeitsmodell::Hybrid, 'Noch nicht bewertet', '0.45', 'bogen'];
    }

    #[DataProvider('zeichen')]
    public function testPassungszeichen(?int $score, ?Arbeitsmodell $arbeitsmodell, string $text, string $verschiebung, string $form): void
    {
        $zeichen = $this->rendern('{{ b.passungszeichen(score, arbeitsmodell) }}', ['score' => $score, 'arbeitsmodell' => $arbeitsmodell])->filter('.zeichen');

        self::assertCount(1, $zeichen);
        // Für Screenreader ein Bild mit Text, die Zahl selbst ist ausgeblendet
        self::assertSame('img', $zeichen->attr('role'));
        self::assertSame($text, $zeichen->attr('aria-label'));
        self::assertSame('--d: '.$verschiebung, $zeichen->attr('style'));
        self::assertSame($form, $zeichen->attr('data-form'));
        self::assertCount(2, $zeichen->filter('.stelle-form.form-'.$form));
        if (null === $score) {
            self::assertCount(0, $zeichen->filter('b'), 'Ohne Score keine Zahl');
        } else {
            self::assertSame((string) $score, $zeichen->filter('b')->text());
            self::assertSame('true', $zeichen->filter('b')->attr('aria-hidden'));
        }
    }

    public function testPassungszeichenBegrenztDenScoreAuf0Bis100(): void
    {
        $zeichen = $this->rendern('{{ b.passungszeichen(130, null) }}')->filter('.zeichen');

        self::assertSame('Score 100 von 100', $zeichen->attr('aria-label'));
        self::assertSame('--d: 0.00', $zeichen->attr('style'));
    }

    public function testPassungszeichenInDerGewuenschtenGroesse(): void
    {
        $zeichen = $this->rendern("{{ b.passungszeichen(80, null, 'kachel', true) }}")->filter('.zeichen');

        self::assertSame('zeichen kachel auftritt', $zeichen->attr('class'));
    }

    public function testReiterSindLinksUndMarkierenDenAktuellen(): void
    {
        $crawler = $this->rendern("{{ b.reiter([{text: 'Treffer', href: '/', aktuell: true, zahl: 12}, {text: 'Aussortiert', href: '/sichtungen', aktuell: false}], 'Stellen') }}");

        self::assertSame('Stellen', $crawler->filter('nav')->attr('aria-label'));
        self::assertSame(['/', '/sichtungen'], $crawler->filter('.reiter a')->each(static fn (Crawler $a): string => (string) $a->attr('href')));
        self::assertSame('Treffer12', $crawler->filter('[aria-current="page"]')->text());
        self::assertSame('12', $crawler->filter('[aria-current="page"] sup')->text());
    }

    public function testSchalterIstEinKontrollkaestchenMitRolleSwitch(): void
    {
        $crawler = $this->rendern("{{ b.schalter('tagesmail', 'Tagesmail', true, 'Jeden Morgen um 7 Uhr') }}");

        $eingabe = $crawler->filter('label.schalter input');
        self::assertSame('checkbox', $eingabe->attr('type'));
        self::assertSame('switch', $eingabe->attr('role'));
        self::assertNotNull($eingabe->attr('checked'));
        self::assertStringContainsString('Tagesmail', $crawler->filter('label.schalter')->text());
    }

    public function testDialogHatOhneJavaScriptEineEigeneSeiteUndSchliesstOhneSkript(): void
    {
        $crawler = $this->rendern(
            "{{ b.dialog_ausloeser('postfach-loeschen', 'Postfach löschen', '/einstellungen/postfach/loeschen') }}"
            ."{% embed 'neu/_dialog.html.twig' with {id: 'postfach-loeschen', titel: 'Postfach löschen?'} %}{% block inhalt %}<p>Danach kann der Jobfinder keine Bewerbungen mehr verschicken.</p>{% endblock %}{% endembed %}",
        );

        $ausloeser = $crawler->filter('a[aria-haspopup="dialog"]');
        self::assertSame('/einstellungen/postfach/loeschen', $ausloeser->attr('href'));
        self::assertSame('postfach-loeschen', $ausloeser->attr('data-dialog-ziel-param'));
        $dialog = $crawler->filter('dialog#postfach-loeschen');
        self::assertSame('Postfach löschen?', $dialog->filter('h2')->text());
        self::assertSame('postfach-loeschen-titel', $dialog->attr('aria-labelledby'));
        self::assertCount(1, $dialog->filter('form[method="dialog"] button[aria-label="Schließen"]'));
    }

    /**
     * Tastatur (Kriterium 9): Der Auslöser ist ein Link, also mit Tab erreichbar und mit Enter auszulösen. Der Dialog
     * ist ein natives <dialog>, das mit showModal() aufgeht: Der Browser setzt den Fokus hinein, hält ihn dort, schließt
     * mit Escape und gibt den Fokus danach an den Auslöser zurück. „Schließen“ ist ein echter Knopf, der ohne Skript
     * schließt. Im Browser geprüft (Screenshots im PR #373).
     */
    public function testDialogLaesstSichMitDerTastaturBedienen(): void
    {
        $crawler = $this->rendern(
            "{{ b.dialog_ausloeser('postfach-loeschen', 'Postfach löschen', '/einstellungen/postfach/loeschen') }}"
            ."{% embed 'neu/_dialog.html.twig' with {id: 'postfach-loeschen', titel: 'Postfach löschen?'} %}{% block inhalt %}<p>Text</p>{% endblock %}{% endembed %}",
        );

        $ausloeser = $crawler->filter('a[aria-haspopup="dialog"]');
        self::assertNotSame('', (string) $ausloeser->attr('href'), 'ein Link ohne href ist nicht fokussierbar');
        self::assertNull($ausloeser->attr('tabindex'));
        self::assertSame('dialog#oeffnen', $ausloeser->attr('data-action'), 'Stimulus hört bei einem Link auf click, und Enter auf einem Link löst click aus');
        self::assertSame('DIALOG', strtoupper($crawler->filter('#postfach-loeschen')->nodeName()));
        $schliessen = $crawler->filter('dialog#postfach-loeschen form[method="dialog"] button');
        self::assertSame('submit', $schliessen->attr('type'));
        self::assertNull($schliessen->attr('tabindex'));

        $controller = (string) file_get_contents(\dirname(__DIR__, 2).'/assets/controllers/dialog_controller.js');
        self::assertStringContainsString('dialog.showModal()', $controller, 'nur showModal() fängt den Fokus und schließt mit Escape');
        self::assertStringNotContainsString('.show()', $controller);
    }

    public function testMeldungMitRueckgaengig(): void
    {
        $crawler = $this->rendern("{{ b.meldung('Stelle verworfen', {url: '/treffer/1/zurueckholen', token: 'zurueckholen'}) }}");

        $meldung = $crawler->filter('.meldung');
        self::assertStringContainsString('Stelle verworfen', $meldung->text());
        self::assertSame('/treffer/1/zurueckholen', $meldung->filter('form')->attr('action'));
        self::assertSame('post', $meldung->filter('form')->attr('method'));
        self::assertSame('Rückgängig', $meldung->filter('form button')->text());
        self::assertNotSame('', (string) $meldung->filter('input[name="_token"]')->attr('value'));
        // „Schließen“ braucht JavaScript und ist ohne es versteckt
        self::assertNotNull($meldung->filter('[data-meldung-target="schliessen"]')->attr('hidden'));
    }

    public function testMeldungOhneRueckgaengig(): void
    {
        $meldung = $this->rendern("{{ b.meldung('Gespeichert') }}")->filter('.meldung');

        self::assertCount(0, $meldung->filter('form'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function adressen(): iterable
    {
        yield 'Vor- und Nachname mit Punkt' => ['erika.beispiel@example.org', 'EB'];
        yield 'ein Teil' => ['erika@example.org', 'E'];
        yield 'Bindestrich und Ziffern' => ['max-muster2@example.org', 'MM'];
        yield 'nur Ziffern' => ['12345@example.org', '?'];
        yield 'Umlaut' => ['öko.übung@example.org', 'ÖÜ'];
    }

    #[DataProvider('adressen')]
    public function testInitialenFuerDenKontoKnopf(string $email, string $initialen): void
    {
        self::bootKernel();

        self::assertSame($initialen, self::getContainer()->get(NeuesDesignExtension::class)->initialen($email));
    }

    /**
     * @param array<string, mixed> $kontext
     */
    private function rendern(string $vorlage, array $kontext = []): Crawler
    {
        self::bootKernel();
        // csrf_token() in der Meldung braucht eine Sitzung
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get(RequestStack::class)->push($request);
        $twig = self::getContainer()->get(Environment::class);
        $html = $twig->createTemplate("{% import 'neu/_bausteine.html.twig' as b %}".$vorlage)->render($kontext);

        return new Crawler('<!DOCTYPE html><html><body>'.$html.'</body></html>');
    }
}

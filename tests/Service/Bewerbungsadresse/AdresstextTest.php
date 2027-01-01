<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Adresstext;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Der Text für die Adresssuche (#363, Konzept § 4.12): Die ganze Seite wird gelesen, Linkziele und der Spamschutz von
 * Cloudflare zählen, versteckte Teile nicht. Jede Zeile der Befundtabelle aus #363: Die Adresse wird gefunden und so
 * eingeordnet wie im gleichen Satz ohne Link oder Schutz.
 */
final class AdresstextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}> HTML, derselbe Satz als Text, Adresse
     */
    public static function befund(): iterable
    {
        $satz = 'Bitte senden Sie Ihre Bewerbung an jobs@muster.example.';
        yield 'sichtbar im Text' => ['<p>Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</p>', $satz, 'jobs@muster.example'];
        yield 'sichtbar mit &#64;' => ['<p>Bitte senden Sie Ihre Bewerbung an jobs&#64;muster.example.</p>', $satz, 'jobs@muster.example'];
        yield 'sichtbar mit (at)' => ['<p>Bitte senden Sie Ihre Bewerbung an jobs (at) muster.example.</p>', 'Bitte senden Sie Ihre Bewerbung an jobs (at) muster.example.', 'jobs@muster.example'];
        yield 'mailto mit anderem Linktext' => ['<p>Bitte senden Sie Ihre Bewerbung <a href="mailto:jobs@muster.example">per E-Mail</a>.</p>', 'Bitte senden Sie Ihre Bewerbung per E-Mail an jobs@muster.example.', 'jobs@muster.example'];
        yield 'mailto mit subject' => ['<p>Bitte senden Sie Ihre Bewerbung <a href="mailto:jobs@muster.example?subject=Bewerbung%20als%20Entwickler">per E-Mail</a>.</p>', 'Bitte senden Sie Ihre Bewerbung per E-Mail an jobs@muster.example.', 'jobs@muster.example'];
        yield 'mailto, nur Rückfragen' => ['<p>Bei Fragen <a href="mailto:fachbereich@muster.example">schreiben Sie uns</a>.</p>', 'Bei Fragen schreiben Sie uns an fachbereich@muster.example.', 'fachbereich@muster.example'];
        yield 'im footer' => ['<main><p>Wir suchen dich.</p></main><footer><p>Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</p></footer>', $satz, 'jobs@muster.example'];
        yield 'im form' => ['<form action="/suche"><p>Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</p><input name="q"></form>', $satz, 'jobs@muster.example'];
        yield 'im button' => ['<button type="button">Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</button>', $satz, 'jobs@muster.example'];
        yield 'in nav' => ['<nav><a href="/">Start</a></nav><nav>Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</nav>', $satz, 'jobs@muster.example'];
        yield 'Cloudflare-Spamschutz (Span)' => ['<p>Bitte senden Sie Ihre Bewerbung an <span class="__cf_email__" data-cfemail="'.self::cloudflare('jobs@muster.example').'">[email&#160;protected]</span>.</p>', $satz, 'jobs@muster.example'];
        yield 'Cloudflare-Spamschutz (Link)' => ['<p>Bitte senden Sie Ihre Bewerbung <a href="/cdn-cgi/l/email-protection#'.self::cloudflare('jobs@muster.example').'">per E-Mail</a>.</p>', 'Bitte senden Sie Ihre Bewerbung per E-Mail an jobs@muster.example.', 'jobs@muster.example'];
        yield 'noscript' => ['<noscript><p>Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</p></noscript>', $satz, 'jobs@muster.example'];
    }

    #[DataProvider('befund')]
    public function testJedeZeileDerBefundtabelle(string $html, string $ohneLink, string $adresse): void
    {
        $suche = new Bewerbungsadresssuche();
        $erwartet = self::fund($suche->imText($ohneLink)->funde, $adresse);

        $fund = self::fund($suche->imText(Adresstext::ausHtml($html)->text)->funde, $adresse);

        self::assertSame($erwartet->einordnung, $fund->einordnung, 'eingeordnet wie im gleichen Satz ohne Link oder Schutz');
    }

    public function testVersteckteTeileBleibenDraussen(): void
    {
        $suche = new Bewerbungsadresssuche();
        foreach ([
            '<p>Bitte senden Sie Ihre Bewerbung an jobs@<span style="display:none">null</span>muster.example.</p>',
            '<p>Bitte senden Sie Ihre Bewerbung an jobs@<span style="color: red; visibility: hidden">null</span>muster.example.</p>',
            '<p>Bitte senden Sie Ihre Bewerbung an jobs@<span hidden>null</span>muster.example.</p>',
        ] as $html) {
            $funde = $suche->imText(Adresstext::ausHtml($html)->text)->funde;

            self::assertSame(['jobs@muster.example'], array_map(static fn (Adressfund $fund): string => $fund->adresse, $funde), $html);
            self::assertSame(Adresseinordnung::ZumBewerben, $funde[0]->einordnung);
        }
    }

    public function testSkripteStileUndSichtbareStileIrrelevant(): void
    {
        $text = Adresstext::ausHtml('<script>var a = "x@skript.example";</script><style>.a{}</style><p style="color: red">Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</p>')->text;

        self::assertSame('Bitte senden Sie Ihre Bewerbung an jobs@muster.example.', $text, 'ein sichtbarer Stil lässt das Element stehen, Skripte führt der Jobfinder nicht aus');
    }

    public function testDieFundstelleNenntLinktextUndAdresse(): void
    {
        $suche = new Bewerbungsadresssuche();

        $mailto = $suche->imText(Adresstext::ausHtml('<p>Bitte senden Sie Ihre Bewerbung <a href="mailto:jobs@muster.example?subject=Bewerbung">per E-Mail</a>.</p>')->text)->funde[0];
        $geschuetzt = $suche->imText(Adresstext::ausHtml('<p>Bitte bewerben Sie sich <a href="/cdn-cgi/l/email-protection#'.self::cloudflare('jobs@muster.example').'">bei unserem Team</a> oder an <a href="/cdn-cgi/l/email-protection#'.self::cloudflare('karriere@muster.example').'"><span class="__cf_email__" data-cfemail="'.self::cloudflare('karriere@muster.example').'">[email&#160;protected]</span></a>.</p>')->text)->funde;

        self::assertSame('Bitte senden Sie Ihre Bewerbung per E-Mail (jobs@muster.example).', $mailto->fundstelle);
        self::assertSame('Bitte bewerben Sie sich bei unserem Team (jobs@muster.example) oder an karriere@muster.example.', $geschuetzt[0]->fundstelle);
    }

    public function testLinksZumTeilenUndDatenschutzImFussSindNieBewerbungsadressen(): void
    {
        $html = '<main><h1>Entwickler (m/w/d)</h1><p>Wir freuen uns auf dich.</p>'
            .'<p><a href="mailto:?subject=Stelle&amp;body=https%3A%2F%2Fmuster.example%2Fjobs%2F1">Stelle teilen</a>'
            .' <a href="mailto:freund@muster.example?subject=Stelle&amp;body=Schau%20mal">Per Mail empfehlen</a></p></main>'
            .'<footer><p>Muster GmbH · Musterweg 1 · 12345 Musterstadt · info@muster.example</p>'
            .'<p><a href="mailto:datenschutz@muster.example">Datenschutz</a></p></footer>';
        $suche = new Bewerbungsadresssuche();

        $ergebnis = $suche->imText(Adresstext::ausHtml($html)->text);

        self::assertNull($ergebnis->bewerbungsadresse());
        $einordnung = [];
        foreach ($ergebnis->funde as $fund) {
            $einordnung[$fund->adresse] = $fund->einordnung;
        }
        self::assertSame(Adresseinordnung::AndererZweck, $einordnung['freund@muster.example'], 'mailto mit vorgegebenem Text: Teilen der Stelle');
        self::assertSame(Adresseinordnung::AndererZweck, $einordnung['datenschutz@muster.example']);
        self::assertNotSame(Adresseinordnung::ZumBewerben, $einordnung['info@muster.example']);
        self::assertCount(3, $einordnung, 'ein Link zum Teilen ohne Empfänger ergibt keine Adresse');
    }

    /**
     * Browser nehmen Leerzeichen und Klammern im Ziel eines Links auch unkodiert hin; der Link zum Teilen bleibt trotzdem
     * einer (Regel 3 der Regeln zum Lesen, Mängelliste PR #367).
     */
    public function testLinkZumTeilenMitUnkodiertenZeichenImZiel(): void
    {
        $suche = new Bewerbungsadresssuche();
        foreach ([
            'mailto:freund@muster.example?subject=Tolle Stelle&amp;body=Schau mal',
            'mailto:freund@muster.example?subject=Stelle (m/w/d)&amp;body=Schau mal <https://muster.example/jobs/1>',
            'mailto:freund@muster.example?subject=[Job]&amp;body=Schau%20mal',
        ] as $ziel) {
            $html = '<main><h1>Entwickler (m/w/d)</h1><p>Wir freuen uns auf dich.</p><p><a href="'.$ziel.'">Per Mail empfehlen</a></p></main>';

            $funde = $suche->imText(Adresstext::ausHtml($html)->text)->funde;

            self::assertCount(1, $funde, $ziel);
            self::assertSame('freund@muster.example', $funde[0]->adresse, $ziel);
            self::assertSame(Adresseinordnung::AndererZweck, $funde[0]->einordnung, $ziel);
        }
    }

    /**
     * @return iterable<string, array{string, string}> HTML mit Link zum Teilen, dasselbe HTML ohne ihn
     */
    public static function teilenDaneben(): iterable
    {
        $bewerben = '<a href="mailto:jobs@muster.example?subject=Bewerbung">Per E-Mail bewerben</a>';
        yield 'mailto-Bewerben neben mailto-Teilen' => [
            '<p>'.$bewerben.' <a href="mailto:freund@muster.example?subject=Job&amp;body=Schau%20mal">Stelle teilen</a></p>',
            '<p>'.$bewerben.'</p>',
        ];
        yield 'mailto-Bewerben neben mailto-Teilen ohne Empfänger' => [
            '<p>'.$bewerben.' <a href="mailto:?subject=Job&amp;body=https%3A%2F%2Fmuster.example%2Fjobs%2F1">Stelle teilen</a></p>',
            '<p>'.$bewerben.'</p>',
        ];
        yield 'neben einem Teilen-Link ohne Mail, ohne Leerraum dazwischen' => [
            '<p><span><a href="mailto:jobs@muster.example">Jetzt bewerben</a></span><span><a href="https://teilen.example/share?u=1">Auf Facebook teilen</a></span></p>',
            '<p><span><a href="mailto:jobs@muster.example">Jetzt bewerben</a></span></p>',
        ];
        yield 'im Fuß' => [
            '<footer><p>Bewerbungen an <a href="mailto:jobs@muster.example">jobs@muster.example</a> · <a href="https://teilen.example/share?u=1">Seite teilen</a></p></footer>',
            '<footer><p>Bewerbungen an <a href="mailto:jobs@muster.example">jobs@muster.example</a></p></footer>',
        ];
        yield 'Teilen-Link davor' => [
            '<p><a href="https://teilen.example/share?u=1">Stelle teilen</a> '.$bewerben.'</p>',
            '<p>'.$bewerben.'</p>',
        ];
    }

    /**
     * Mängelliste PR #367: Ein Link zum Teilen steht mit seiner Adresse für sich und färbt die Einordnung benachbarter
     * Adressen nicht (Regel 3 der Regeln zum Lesen).
     */
    #[DataProvider('teilenDaneben')]
    public function testLinkZumTeilenFaerbtBenachbarteAdressenNicht(string $mitTeilen, string $ohneTeilen): void
    {
        $suche = new Bewerbungsadresssuche();

        $mit = $suche->imText(Adresstext::ausHtml($mitTeilen)->text)->funde;
        $ohne = self::fund($suche->imText(Adresstext::ausHtml($ohneTeilen)->text)->funde, 'jobs@muster.example');

        self::assertSame($ohne->einordnung, self::fund($mit, 'jobs@muster.example')->einordnung, 'wie ohne den Link zum Teilen');
        self::assertSame($ohne->fundstelle, self::fund($mit, 'jobs@muster.example')->fundstelle, 'die Fundstelle ohne den Link zum Teilen');
        foreach ($mit as $fund) {
            if ('jobs@muster.example' !== $fund->adresse) {
                self::assertSame(Adresseinordnung::AndererZweck, $fund->einordnung, 'die Adresse des Links zum Teilen bleibt anderer Zweck');
            }
        }
    }

    public function testImFussWirdDieAdresseNebenDemTeilenLinkZurBewerbungsadresse(): void
    {
        $html = '<main><h1>Entwickler (m/w/d)</h1><p>Wir freuen uns auf dich.</p></main>'
            .'<footer><p>Bewerbungen an <a href="mailto:jobs@muster.example">jobs@muster.example</a> · <a href="https://teilen.example/share?u=1">Seite teilen</a></p></footer>';

        $ergebnis = (new Bewerbungsadresssuche())->imText(Adresstext::ausHtml($html)->text);

        self::assertSame('jobs@muster.example', $ergebnis->bewerbungsadresse()?->adresse);
    }

    public function testZwischenNachbarElementenStehtEinLeerzeichen(): void
    {
        self::assertSame('Jetzt bewerben Mehr erfahren', Adresstext::ausHtml('<p><span>Jetzt bewerben</span><span>Mehr erfahren</span></p>')->text);
        self::assertSame('Jetzt bewerben (jobs@muster.example) Mehr erfahren', Adresstext::ausHtml('<p><a href="mailto:jobs@muster.example">Jetzt bewerben</a><span>Mehr erfahren</span></p>')->text);
    }

    /**
     * @return iterable<string, array{string}> Fuß, Navigation oder Knopfleiste nach dem Hauptteil
     */
    public static function linkleisten(): iterable
    {
        yield 'Fuß mit Trennpunkten' => ['<footer><a href="/karriere">Jetzt bewerben</a> · <a href="/impressum">Impressum</a> · <a href="mailto:info@muster.example">Kontakt</a></footer>'];
        yield 'Navigation' => ['<nav><a href="/bewerben">Jetzt bewerben</a> <a href="mailto:info@muster.example">Kontakt</a></nav>'];
        yield 'Navigation als Liste' => ['<nav><ul><li><a href="/bewerben">Jetzt bewerben</a></li><li><a href="mailto:info@muster.example">Kontakt</a></li></ul></nav>'];
        yield 'Fuß als Liste mit Trennstrichen' => ['<footer><ul><li><a href="/karriere">Jetzt bewerben</a> |</li><li><a href="mailto:info@muster.example">Kontakt</a></li></ul></footer>'];
        yield 'Knopfleiste' => ['<div class="aktionen"><button type="button">Jetzt bewerben</button> <a href="mailto:info@muster.example">Kontakt</a></div>'];
        yield 'Links in Spans ohne Leerraum' => ['<footer><span><a href="/karriere">Jetzt bewerben</a></span><span><a href="mailto:info@muster.example">Kontakt</a></span></footer>'];
        yield 'Kontakt vor dem Link' => ['<footer><a href="mailto:info@muster.example">Kontakt</a> · <a href="/karriere">Jetzt bewerben</a></footer>'];
        yield 'Text vor der Leiste' => ['<footer><p>© 2026 Muster GmbH <a href="/karriere">Jetzt bewerben</a> · <a href="mailto:info@muster.example">Kontakt</a></p></footer>'];
        yield 'Bezeichnung vor der Leiste' => ['<footer><p>Folgen Sie uns: <a href="/karriere">Jetzt bewerben</a> <a href="mailto:info@muster.example">Kontakt</a></p></footer>'];
        yield 'Frage vor der Leiste' => ['<footer><p>Noch Fragen? <a href="/karriere">Jetzt bewerben</a> <a href="mailto:info@muster.example">Kontakt</a></p></footer>'];
        yield 'Knopf allein vor dem Fuß' => ['<p><a class="knopf" href="/karriere">Jetzt bewerben</a></p><footer><p>E-Mail: <a href="mailto:info@muster.example">info@muster.example</a></p></footer>'];
        yield 'Knopf ohne Absatz vor dem Fuß' => ['<a class="knopf" href="/karriere">Jetzt bewerben</a><footer><p>Kontakt: <a href="mailto:info@muster.example">info@muster.example</a></p></footer>'];
    }

    /**
     * Mängelliste PR #367 (3. Prüfung): Nebeneinander stehende Links in Fuß, Navigation oder Knopfleisten färben die
     * Einordnung einer Adresse nicht. Links ohne Mailadresse, die nicht in einem Satz stehen, zählen nicht zum Text.
     */
    #[DataProvider('linkleisten')]
    public function testLinkleisteFaerbtBenachbarteAdresseNicht(string $leiste): void
    {
        $html = '<main><h1>PHP-Entwickler (m/w/d)</h1><p>Wir suchen Verstärkung für unser Team in Musterstadt.</p></main>'.$leiste;

        $ergebnis = (new Bewerbungsadresssuche())->imText(Adresstext::ausHtml($html)->text);

        self::assertNotSame(Adresseinordnung::ZumBewerben, self::fund($ergebnis->funde, 'info@muster.example')->einordnung);
        self::assertNull($ergebnis->bewerbungsadresse());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mailLinksNebeneinander(): iterable
    {
        yield 'Fuß, Kontakt zuerst' => ['<footer><a href="mailto:info@muster.example">Kontakt</a> · <a href="mailto:jobs@muster.example">Jetzt bewerben</a></footer>'];
        yield 'Fuß, Bewerben zuerst' => ['<footer><a href="mailto:jobs@muster.example">Jetzt bewerben</a> · <a href="mailto:info@muster.example">Kontakt</a></footer>'];
        yield 'Liste, Bewerben zuerst' => ['<nav><ul><li><a href="mailto:jobs@muster.example">Jetzt bewerben</a></li><li><a href="mailto:info@muster.example">Kontakt</a></li></ul></nav>'];
        yield 'Liste, Kontakt zuerst' => ['<nav><ul><li><a href="mailto:info@muster.example">Kontakt</a></li><li><a href="mailto:jobs@muster.example">Jetzt bewerben</a></li></ul></nav>'];
    }

    /**
     * Zwei Mail-Links nebeneinander: Der Linktext zählt für die eigene Adresse, nicht für die daneben.
     */
    #[DataProvider('mailLinksNebeneinander')]
    public function testMailLinksNebeneinanderFaerbenSichNicht(string $leiste): void
    {
        $html = '<main><h1>PHP-Entwickler (m/w/d)</h1><p>Wir suchen Verstärkung für unser Team in Musterstadt.</p></main>'.$leiste;

        $ergebnis = (new Bewerbungsadresssuche())->imText(Adresstext::ausHtml($html)->text);

        self::assertNotSame(Adresseinordnung::ZumBewerben, self::fund($ergebnis->funde, 'info@muster.example')->einordnung);
        self::assertSame('jobs@muster.example', $ergebnis->bewerbungsadresse()?->adresse);
    }

    /**
     * Ein Link in einem Satz bleibt Teil des Satzes: „Portal verlangt“ greift weiter, wie im gleichen Text ohne HTML.
     */
    public function testLinkImSatzBleibtImText(): void
    {
        $suche = new Bewerbungsadresssuche();
        $html = '<main><h1>Entwickler (m/w/d)</h1><p>Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</p></main>'
            .'<footer><p>Bewerbungen nehmen wir ausschließlich über unser <a href="/portal">Bewerberportal</a> entgegen.</p></footer>';

        $text = Adresstext::ausHtml($html)->text;

        self::assertStringContainsString('ausschließlich über unser Bewerberportal entgegen.', $text);
        self::assertTrue($suche->imText($text)->portalVerlangt);
    }

    /**
     * Weggelassene Linktexte (etwa das Logo als Link mit dem Firmennamen) zählen weiter für den Firmennamen und dafür, ob die
     * Seite lesbar ist.
     */
    public function testWeggelasseneLinktexteZaehlenFuerFirmaUndLesbarkeit(): void
    {
        $navigation = '<nav>'.str_repeat('<a href="/seite">Unsere Leistungen im Überblick</a> ', 8).'</nav>';
        $seite = Adresstext::ausHtml('<header><a href="/">Muster GmbH</a></header>'.$navigation.'<main><p>Kurz.</p></main>');

        self::assertStringNotContainsString('Muster GmbH', $seite->text);
        self::assertStringContainsString('Muster GmbH', $seite->mitTitel());
        self::assertTrue($seite->istLesbar(), 'mit den Linktexten über 200 Zeichen');
    }

    /**
     * Regel 7 der Regeln zum Lesen: „Portal verlangt“ bleibt, wie es ist. Weil Fuß und Navigation jetzt mitgelesen werden,
     * greift es auch durch einen Satz dort, so wie im gleichen Text ohne HTML.
     */
    public function testPortalVerlangtDurchFussUndNavigationWieImText(): void
    {
        $suche = new Bewerbungsadresssuche();
        $satz = 'Bewerbungen nehmen wir ausschließlich über unser Bewerberportal entgegen.';
        $haupt = '<main><h1>Entwickler (m/w/d)</h1><p>Bitte senden Sie Ihre Bewerbung an jobs@muster.example.</p></main>';

        self::assertTrue($suche->imText("Bitte senden Sie Ihre Bewerbung an jobs@muster.example.\n\n".$satz)->portalVerlangt);
        foreach (['<footer><p>'.$satz.'</p></footer>', '<nav>'.$satz.'</nav>'] as $teil) {
            $ergebnis = $suche->imText(Adresstext::ausHtml($haupt.$teil)->text);

            self::assertTrue($ergebnis->portalVerlangt, $teil);
            self::assertNull($ergebnis->bewerbungsadresse(), $teil);
        }
        self::assertFalse($suche->imText(Adresstext::ausHtml($haupt.'<footer><p>Alle Stellen finden Sie in unserem Karriereportal.</p></footer>')->text)->portalVerlangt, 'ein bloßer Hinweis aufs Portal im Fuß genügt nicht');
    }

    public function testInfoImImpressumIstNieBewerbungsadresse(): void
    {
        $suche = new Bewerbungsadresssuche();
        $absaetze = '<h1>Impressum</h1><p>Muster GmbH, Musterweg 1, 12345 Musterstadt</p><p>Handelsregister: Amtsgericht Musterstadt, HRB 1</p>'
            .'<p>E-Mail: <a href="mailto:info@muster.example">Schreiben Sie uns</a></p>';
        $block = '<footer><address>Muster GmbH<br>Handelsregister: Amtsgericht Musterstadt, HRB 1<br>E-Mail: <a href="mailto:info@muster.example">Schreiben Sie uns</a></address></footer>';

        $inAbsaetzen = $suche->imText(Adresstext::ausHtml($absaetze)->text);
        $imBlock = $suche->imText(Adresstext::ausHtml($block)->text);

        self::assertNull($inAbsaetzen->bewerbungsadresse());
        self::assertNotSame(Adresseinordnung::ZumBewerben, $inAbsaetzen->funde[0]->einordnung);
        self::assertSame($suche->imText("# Impressum\n\nMuster GmbH, Musterweg 1, 12345 Musterstadt\n\nHandelsregister: Amtsgericht Musterstadt, HRB 1\n\nE-Mail: Schreiben Sie uns an info@muster.example")->funde[0]->einordnung, $inAbsaetzen->funde[0]->einordnung, 'wie im gleichen Text ohne Link');
        self::assertSame(Adresseinordnung::AndererZweck, $imBlock->funde[0]->einordnung, 'info@ im Impressum des Fußes');
    }

    public function testTitelUndLesbarkeit(): void
    {
        $seite = Adresstext::aus(new AbgerufeneSeite('<html><head><title>Karriere | Muster GmbH</title></head><body><h1>Karriere</h1><p>Kurz.</p></body></html>', 'text/html', 'utf-8'));

        self::assertSame('Karriere | Muster GmbH', $seite->titel);
        self::assertStringNotContainsString('Muster GmbH', $seite->text, 'mit h1 steht der Titel nicht im Text, wie im Seitentext');
        self::assertStringContainsString('Muster GmbH', $seite->mitTitel());
        self::assertFalse($seite->istLesbar(), 'unter 200 Zeichen');
        self::assertTrue(Adresstext::aus(new AbgerufeneSeite(str_repeat('Wir suchen Verstärkung. ', 10), 'text/plain', 'utf-8'))->istLesbar());
    }

    public function testCloudflareOhneGueltigeAdresse(): void
    {
        self::assertSame('jobs@muster.example', Adresstext::cloudflare(self::cloudflare('jobs@muster.example')));
        self::assertNull(Adresstext::cloudflare('zz'));
        self::assertNull(Adresstext::cloudflare(self::cloudflare('keine adresse')));
        self::assertSame('Schreiben Sie uns: [email protected]', Adresstext::ausHtml('<p>Schreiben Sie uns: <span data-cfemail="zz">[email&#160;protected]</span></p>')->text);
    }

    /**
     * @param list<Adressfund> $funde
     */
    private static function fund(array $funde, string $adresse): Adressfund
    {
        foreach ($funde as $fund) {
            if ($fund->adresse === $adresse) {
                return $fund;
            }
        }
        self::fail($adresse.' nicht gefunden');
    }

    /** Verschlüsselt wie der Spamschutz von Cloudflare, mit Schlüssel 0x5a */
    private static function cloudflare(string $adresse): string
    {
        $hex = '5a';
        foreach (str_split($adresse) as $zeichen) {
            $hex .= \sprintf('%02x', \ord($zeichen) ^ 0x5A);
        }

        return $hex;
    }
}

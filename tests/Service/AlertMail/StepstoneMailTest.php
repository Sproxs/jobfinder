<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Arbeitsmodell;
use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\Mailinhalt;
use App\Service\AlertMail\StepstoneMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Liest Stellen aus StepStone-Mails (#252) gegen echte, anonymisierte Mails aus tests/Fixtures/stepstone/.
 */
final class StepstoneMailTest extends TestCase
{
    public function testAlertMitAusschnittGehaltUndAbgeschnittenenTiteln(): void
    {
        $stellen = self::stellen('alert');

        self::assertSame(
            [
                ['IT Spezialist Softwareentwicklung (m/w/d)', 'Verlagsgruppe Muster Beispiel GmbH', 'München'],
                ['Softwareentwickler C++ (gn) mit Embedded L...', 'Ingenics Digital GmbH', 'Gräfelfing bei München'],
                ['Lead Developer / Software Architect - Hybr...', 'Randstad Digital Germany AG', 'Düsseldorf, Eschborn, Hamburg, Münche...'],
                ['UX-Designer (m/w/d) befristet für 2 Jahre', 'Lebensversicherung von 1871 a. G.', 'München'],
                ['Full-Stack Software Engineer (m/w/d)', 'einwert GmbH', '81671 München'],
                ['Frontend Entwickler (m/w/d) - ReactJS / Ty...', 'HENSOLDT', 'Fürstenfeldbruck, Koblenz'],
                ['Backend Entwicklerin (m/w/d)', 'BIZ Factory GmbH', 'München'],
                ['Bauleiter Elektrotechnik m/w/d', 'SPIE SAG GmbH GB City Networks & Grids', 'Garching'],
                ['Referent (m/w/d) Bereichsleitung Fertigung...', 'KNDS Deutschland', 'München'],
            ],
            array_map(static fn (AngabenAusMail $a): array => [$a->titel, $a->firma, $a->ort], $stellen),
        );

        $erste = $stellen[0];
        self::assertNull($erste->link, 'Ein StepStone-Link lässt sich nicht kürzen; er steht nur verschlüsselt in der Datenbank.');
        self::assertSame('https://click.stepstone.de/f/a/anonym-alert-001~~/AAAmIhA~/anonym~~', $erste->originalLink);
        self::assertSame(['München'], $erste->orte);
        self::assertSame(['Feste Anstellung', 'Homeoffice möglich, Vollzeit'], $erste->ausschnitt);
        self::assertSame('61.000 - 80.000 €/Jahr (geschätzt für Vollzeit)', $erste->gehalt);

        self::assertSame(['51-250 Mitarbeiter', 'Feste Anstellung', 'Homeoffice möglich, Vollzeit'], $stellen[1]->ausschnitt);
        self::assertSame('55.000 - 85.000 €/Jahr (geschätzt für Vollzeit)', $stellen[1]->gehalt);

        // Mehrere Orte; ein abgeschnittener am Ende fällt weg
        self::assertSame(['Düsseldorf', 'Eschborn', 'Hamburg'], $stellen[2]->orte);
        self::assertSame(['Fürstenfeldbruck', 'Koblenz'], $stellen[5]->orte);

        // Ohne Gehalt
        self::assertSame(['251-1000 Mitarbeiter', 'Befristeter Vertrag', 'Homeoffice möglich, Teilzeit, Vo...'], $stellen[3]->ausschnitt);
        self::assertNull($stellen[3]->gehalt);
        // Ohne Ausschnitt und ohne Gehalt
        self::assertSame([], $stellen[7]->ausschnitt);
        self::assertNull($stellen[7]->gehalt);
        self::assertSame(['10000+ Mitarbeiter'], $stellen[8]->ausschnitt);
    }

    /**
     * „Homeoffice möglich“ in den Angaben nach dem Ort wird zum Arbeitsmodell (#293); die Zeile bleibt im Ausschnitt.
     */
    public function testHomeofficeMoeglichWirdZumArbeitsmodell(): void
    {
        $stellen = self::stellen('alert');

        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $stellen[0]->arbeitsmodell);
        self::assertSame(['Feste Anstellung', 'Homeoffice möglich, Vollzeit'], $stellen[0]->ausschnitt);
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $stellen[1]->arbeitsmodell);
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $stellen[3]->arbeitsmodell, 'auch mit abgeschnittenem Rest der Zeile');
        self::assertSame(Arbeitsmodell::Unbekannt, $stellen[7]->arbeitsmodell, 'ohne Angaben');
        self::assertSame(Arbeitsmodell::Unbekannt, $stellen[8]->arbeitsmodell, 'nur die Firmengröße');
    }

    public function testNurHomeofficeMoeglichAlsEigeneAngabeZaehlt(): void
    {
        $block = static fn (string $titel, string $angaben): string => "{$titel}\nhttps://click.stepstone.de/f/a/".rawurlencode($titel)."\nFirma\nBerlin\n\n{$angaben}\n\n-----\n\n";

        $stellen = StepstoneMail::stellen(
            $block('A', 'Homeoffice möglich')
            .$block('B', 'Vollzeit, homeoffice MÖGLICH')
            .$block('C', 'Homeoffice mögl...')
            .$block('D', 'Kein Homeoffice möglich, Vollzeit')
            .$block('Homeoffice möglich', 'Vollzeit'),
        );

        self::assertSame(
            [Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::HomeofficeMoeglich, Arbeitsmodell::Unbekannt, Arbeitsmodell::Unbekannt, Arbeitsmodell::Unbekannt],
            array_map(static fn (AngabenAusMail $a): Arbeitsmodell => $a->arbeitsmodell, $stellen),
        );
    }

    public function testDieselbeStelleZweimalInDerMailZaehltEinmal(): void
    {
        $stellen = self::stellen('alert-doppelt-1');

        self::assertCount(8, $stellen);
        $neocosmo = array_values(array_filter($stellen, static fn (AngabenAusMail $a): bool => 'NEOCOSMO GmbH' === $a->firma));
        self::assertCount(1, $neocosmo);
        self::assertSame('Frontend-Entwickler:in (m/w/d)', $neocosmo[0]->titel);
        self::assertSame('66123 Saarbrücken', $neocosmo[0]->ort);
        self::assertSame('https://click.stepstone.de/f/a/anonym-alert-doppelt-1-001~~/AAAmIhA~/anonym~~', $neocosmo[0]->originalLink, 'Der erste Link zählt.');
    }

    public function testDieKennungBleibtVonMailZuMailGleichObwohlDieLinksWechseln(): void
    {
        $erste = self::stellen('alert-doppelt-1');
        $zweite = self::stellen('alert-doppelt-2');

        self::assertCount(8, $zweite);
        self::assertSame(
            array_map(static fn (AngabenAusMail $a): string => $a->externeId, $erste),
            array_map(static fn (AngabenAusMail $a): string => $a->externeId, $zweite),
        );
        self::assertNotSame($erste[0]->originalLink, $zweite[0]->originalLink);
        self::assertCount(8, array_unique(array_map(static fn (AngabenAusMail $a): string => $a->externeId, $erste)));
    }

    public function testDieKennungErgibtSichAusFirmaTitelUndOrt(): void
    {
        $text = static fn (string $titel, string $firma, string $ort, string $link): string => "{$titel}\n{$link}\n{$firma}\n{$ort}\n\n\n";

        $stellen = StepstoneMail::stellen(
            $text('PHP Entwickler (m/w/d)', 'Muster GmbH', 'Berlin', 'https://click.stepstone.de/f/a/1')
            .$text('PHP Entwickler (w/m/d)', 'Muster', ' Berlin ', 'https://click.stepstone.de/f/a/2')
            .$text('PHP Entwickler (m/w/d)', 'Muster GmbH', 'Hamburg', 'https://click.stepstone.de/f/a/3')
            .$text('PHP Entwickler (m/w/d)', 'Andere GmbH', 'Berlin', 'https://click.stepstone.de/f/a/4')
            .$text('Java Entwickler (m/w/d)', 'Muster GmbH', 'Berlin', 'https://click.stepstone.de/f/a/5'),
        );

        self::assertSame(
            ['https://click.stepstone.de/f/a/1', 'https://click.stepstone.de/f/a/3', 'https://click.stepstone.de/f/a/4', 'https://click.stepstone.de/f/a/5'],
            array_map(static fn (AngabenAusMail $a): ?string => $a->originalLink, $stellen),
            'Gleiche Firma, gleicher Titel und gleicher Ort nach dem Normalisieren sind dieselbe Stelle.',
        );
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stellen[0]->externeId);
    }

    public function testMailOhneStelle(): void
    {
        self::assertSame([], self::stellen('ohne-stelle'));
    }

    /**
     * Alle echten Mails mit Stellen werden vollständig gelesen (#292): Keine Stelle bleibt ungelesen, auch nicht die
     * doppelt genannte oder „Weitere passende Jobs anzeigen“ und die Links der Fußzeile.
     */
    #[DataProvider('fixtures')]
    public function testEchteMailsHabenKeineNichtGelesenenStellen(string $name): void
    {
        $gelesen = StepstoneMail::lesen(self::text($name));

        self::assertNotSame([], $gelesen->stellen);
        self::assertSame(0, $gelesen->nichtGelesen);
    }

    public function testEinBlockOhneOrtZaehltAlsNichtGelesen(): void
    {
        $text = str_replace("Verlagsgruppe Muster Beispiel GmbH\nMünchen\n", "Verlagsgruppe Muster Beispiel GmbH\n", self::textMitLf('alert'), $ersetzt);
        self::assertSame(1, $ersetzt);

        $gelesen = StepstoneMail::lesen($text);

        self::assertCount(8, $gelesen->stellen);
        self::assertSame(1, $gelesen->nichtGelesen);
        self::assertSame(9, $gelesen->gesamt());
    }

    /**
     * StepStone nennt eine Stelle manchmal zweimal (docs/quellen.md), jedes Mal mit anderem Link. Auch eine unlesbare
     * Stelle zählt dann nur einmal als nicht gelesen, abgeglichen über Titel und Firma; gar nicht, wenn sie an anderer
     * Stelle der Mail gelesen ist.
     */
    public function testEineDoppeltGenannteUnlesbareStelleZaehltEinmal(): void
    {
        $ohneOrt = static fn (int $nr): string => "PHP-Entwickler (m/w/d)\nhttps://click.stepstone.de/f/a/{$nr}\nBeispiel GmbH\n\n-----\n\n";
        $mitOrt = "Java-Entwickler (m/w/d)\nhttps://click.stepstone.de/f/a/3\nMuster AG\nMünchen\n\n-----\n\n";
        $javaOhneOrt = "Java-Entwickler (m/w/d)\nhttps://click.stepstone.de/f/a/4\nMuster AG\n\n-----\n\n";

        $gelesen = StepstoneMail::lesen($ohneOrt(1).$javaOhneOrt.$mitOrt.$ohneOrt(2));

        self::assertCount(1, $gelesen->stellen);
        self::assertSame(1, $gelesen->nichtGelesen);
        self::assertSame(2, $gelesen->gesamt());
    }

    public function testLinksOhneStelleZaehlenNichtAlsNichtGelesen(): void
    {
        $text = "Weitere passende Jobs anzeigen\nhttps://click.stepstone.de/f/a/10\n\n-----\n\n"
            ."E-Mail-Einstellungen verwalten\nhttps://click.stepstone.de/f/a/11\n\n"
            ."Nutzungsbedingungen: https://click.stepstone.de/f/a/13\nKontakt: https://click.stepstone.de/f/a/14\n";

        self::assertSame(0, StepstoneMail::lesen($text)->nichtGelesen);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtures(): iterable
    {
        foreach (['alert', 'alert-doppelt-1', 'alert-doppelt-2'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('fixtures')]
    public function testNurHttpsLinksAufStepstone(string $name): void
    {
        foreach (self::stellen($name) as $stelle) {
            self::assertMatchesRegularExpression('#^https://click\.stepstone\.de/#', (string) $stelle->originalLink);
            self::assertNull($stelle->link);
        }
    }

    public function testLinksAufAndereHostsWerdenVerworfen(): void
    {
        $block = static fn (string $titel, string $link): string => "{$titel}\n{$link}\nFirma {$titel}\nBerlin\n\n\n";

        $stellen = StepstoneMail::stellen(
            $block('Echt', 'https://click.stepstone.de/f/a/echt~~/x~/anonym~~')
            .$block('Gefälscht', 'https://click.stepstone.de.example.org/f/a/1')
            .$block('Fremd', 'https://example.org/stepstone.de/f/a/1')
            .$block('Ohne https', 'http://click.stepstone.de/f/a/1')
            .$block('Mit Benutzer', 'https://nutzer@click.stepstone.de/f/a/1')
            .$block('Mit Port', 'https://click.stepstone.de:8443/f/a/1')
            .$block('Hauptdomain', 'https://www.stepstone.de/stellenangebote--1.html'),
        );

        self::assertSame(['Echt', 'Hauptdomain'], array_map(static fn (AngabenAusMail $a): string => $a->titel, $stellen));
    }

    public function testUnvollstaendigeBloeckeZaehlenNicht(): void
    {
        $text = "Weitere passende Jobs anzeigen\nhttps://click.stepstone.de/f/a/10\n\n-----\n\n"
            ."https://click.stepstone.de/f/a/11\nFirma\nOrt\n\n"
            ."Nur Firma\nhttps://click.stepstone.de/f/a/12\nFirma\n\n"
            ."Nutzungsbedingungen: https://click.stepstone.de/f/a/13\nKontakt: https://click.stepstone.de/f/a/14\n";

        self::assertSame([], StepstoneMail::stellen($text));
    }

    public function testEinOrtUeber255ZeichenFaelltWeg(): void
    {
        $lang = str_repeat('ü', StepstoneMail::MAX_ORT_ZEICHEN + 1);
        $text = "Zu langer Ort\nhttps://click.stepstone.de/f/a/1\nFirma A\n{$lang}\n\n\n"
            ."Ein Ort zu lang\nhttps://click.stepstone.de/f/a/2\nFirma B\nBerlin, {$lang}\n\n\n"
            ."Gerade noch\nhttps://click.stepstone.de/f/a/3\nFirma C\n".str_repeat('ü', StepstoneMail::MAX_ORT_ZEICHEN)."\n\n\n";

        $stellen = StepstoneMail::stellen($text);

        self::assertSame(['Ein Ort zu lang', 'Gerade noch'], array_map(static fn (AngabenAusMail $a): string => $a->titel, $stellen));
        self::assertSame(['Berlin'], $stellen[0]->orte);
    }

    public function testEinEinzigerAbgeschnittenerOrtBleibtOhnePunkte(): void
    {
        $stellen = StepstoneMail::stellen("Titel\nhttps://click.stepstone.de/f/a/1\nFirma\nMünche...\n\n\n");

        self::assertSame(['Münche'], $stellen[0]->orte);
    }

    public function testErkenntStepstoneAnDerAbsenderdomain(): void
    {
        self::assertTrue(StepstoneMail::istVon('info@jobagent.stepstone.de'));
        self::assertTrue(StepstoneMail::istVon('info@email.stepstone.de'));
        self::assertTrue(StepstoneMail::istVon('INFO@Jobagent.StepStone.de'));
        self::assertFalse(StepstoneMail::istVon('jobs-noreply@linkedin.com'));
        self::assertFalse(StepstoneMail::istVon('info@stepstone.de.example.org'));
        self::assertFalse(StepstoneMail::istVon('info@nichtstepstone.de'));
        self::assertFalse(StepstoneMail::istVon(''));
    }

    /**
     * @return list<AngabenAusMail>
     */
    private static function stellen(string $name): array
    {
        return StepstoneMail::stellen(self::text($name));
    }

    private static function text(string $name): string
    {
        $roh = file_get_contents(__DIR__.'/../../Fixtures/stepstone/'.$name.'.eml');
        self::assertIsString($roh);
        $text = Mailinhalt::ausRoh($roh)->text;
        self::assertNotNull($text);

        return $text;
    }

    /**
     * Wie text(), aber mit einheitlichen Zeilenenden, damit die Tests, die Zeilen ersetzen, mit \n arbeiten können.
     * Die übrigen Tests lesen die rohen Zeilenenden, wie Mailinhalt sie im Betrieb liefert.
     */
    private static function textMitLf(string $name): string
    {
        return str_replace("\r\n", "\n", self::text($name));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Arbeitsmodell;
use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\IndeedMail;
use App\Service\AlertMail\Mailinhalt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Liest Stellen aus Indeed-Mails (#253) gegen echte, anonymisierte Mails aus tests/Fixtures/indeed/: tägliche
 * Job-Alerts von `donotreply@jobalert.indeed.com` (mehrere Stellen) und Einzelvorschläge von
 * `donotreply@match.indeed.com` (eine Stelle).
 */
final class IndeedMailTest extends TestCase
{
    public function testAlertMitAusschnittUndGehalt(): void
    {
        $stellen = self::stellen('alert');

        self::assertSame(
            [
                ['Werkstudent Software Engineering – Physical AI (m/w/d)', 'ITQ GmbH', 'Garching bei München'],
                ['Java Entwickler (w/m/d)', 'Landesamt für Digitalisierung, Breitband und Vermessung', 'München'],
            ],
            array_map(static fn (AngabenAusMail $a): array => [$a->titel, $a->firma, $a->ort], $stellen),
        );

        $erste = $stellen[0];
        self::assertNull($erste->link, 'Ein Indeed-Link lässt sich nicht kürzen; er steht nur verschlüsselt in der Datenbank.');
        self::assertSame('https://de.indeed.com/pagead/clk/dl?mo=r&ad=anonym-alert-002&rm=anonym&xkcb=anonym&jsa=anonym&camk=anonym&tmtk=anonym&gdfvj=anonym&plid=anonym&alid=anonym&fvj=anonym&g1tAS=anonym', $erste->originalLink);
        self::assertSame(['Garching bei München'], $erste->orte());
        self::assertSame([
            'Aktiver Arbeitgeber',
            'Schnellbewerbung',
            'Gemeinsam mit führenden Innovationsunternehmen setzen wir komplexe Projekte in den Bereichen Software, Engineering, IT und Projektmanagement um.',
        ], $erste->ausschnitt, 'Das Alter der Anzeige („Gerade geschaltet“) gehört nicht zum Ausschnitt.');
        self::assertNull($erste->gehalt);

        self::assertSame('60.000 € – 75.000 € pro Jahr', $stellen[1]->gehalt);
        self::assertSame(['Weiterentwicklung verteilter Java-Anwendungen für den Schulbereich. Erweiterung und Pflege von Datenbankzugriffen sowie APIs für auf Angular basierende…'], $stellen[1]->ausschnitt);
    }

    public function testBestaetigungDesAlertsNenntAuchStellen(): void
    {
        $stellen = self::stellen('alert-aktiviert');

        self::assertSame(
            [
                ['Fullstack-Entwickler (m/w/d) Webapplikationen', 'invenio', 'Ismaning'],
                ['AI-Native Product Engineer (m/w/d)', 'Collaboration Betters The World GmbH', 'München'],
                ['Java Entwickler (w/m/d)', 'Landesamt für Digitalisierung, Breitband und Vermessung', 'München'],
                ['CRM Developer/Manager (d/w/m) - Microsoft Dynamics', 'REXEL', 'München'],
            ],
            array_map(static fn (AngabenAusMail $a): array => [$a->titel, $a->firma, $a->ort], $stellen),
        );
        self::assertSame('https://engage.indeed.com/f/a/anonym-alert-aktiviert-003~~/AAAmIhA~/anonym~~', $stellen[0]->originalLink);
        self::assertSame('55.200 € – 71.000 € pro Jahr', $stellen[3]->gehalt);
        self::assertSame(['Aktiver Arbeitgeber', 'Schnellbewerbung', 'Hier erwartet Dich nicht nur ein Job, sondern eine spannende Herausforderung in der Welt des Elektrogroßhandels.'], $stellen[3]->ausschnitt);
    }

    public function testVorschlagMitGehaltUndLeistungen(): void
    {
        $stellen = self::stellen('vorschlag-mit-gehalt');

        self::assertCount(1, $stellen);
        $stelle = $stellen[0];
        self::assertSame(['Softwareentwickler (m/w/d)', 'Ortivity GmbH', 'München'], [$stelle->titel, $stelle->firma, $stelle->ort]);
        self::assertNull($stelle->link);
        self::assertSame('https://cts.indeed.com/v3/anonym-vorschlag-mit-gehalt-001/anonym', $stelle->originalLink, 'Der Link hinter „Job anzeigen“ zählt.');
        self::assertSame('70.000 € – 80.000 € pro Jahr', $stelle->gehalt);
        self::assertSame([
            'Anstellungsart: Vollzeit',
            'Leistungen: Flexible Arbeitszeiten, Betriebliche Altersvorsorge, Firmenevents, Firmenfahrrad-Leasing',
        ], $stelle->ausschnitt);
    }

    public function testVorschlagImHomeoffice(): void
    {
        $stellen = self::stellen('vorschlag-homeoffice');

        self::assertCount(1, $stellen);
        self::assertSame(['TYPO3-Entwickler (m/w/d)', 'Vibe Digital GmbH', 'Home Office'], [$stellen[0]->titel, $stellen[0]->firma, $stellen[0]->ort]);
        self::assertSame([
            'Anstellungsart: Vollzeit',
            'Arbeitsort: Homeoffice, Büro',
            'Leistungen: Weiterbildungsprogramme, Homeoffice-Möglichkeit',
        ], $stellen[0]->ausschnitt);
        self::assertNull($stellen[0]->gehalt);
    }

    /**
     * Ort „Home Office“ (#293): Arbeitsmodell „Homeoffice möglich“, nicht „remote“, weil die Mail als Arbeitsort auch
     * das Büro nennt (Entscheidung des PO vom 26.12.2026).
     */
    public function testImHomeofficeIstDasArbeitsmodellHomeofficeMoeglich(): void
    {
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, self::stellen('vorschlag-homeoffice')[0]->arbeitsmodell);
        foreach (['alert', 'alert-aktiviert', 'vorschlag-mit-gehalt', 'vorschlag-plz'] as $name) {
            foreach (self::stellen($name) as $stelle) {
                self::assertSame(Arbeitsmodell::Unbekannt, $stelle->arbeitsmodell, $name);
            }
        }
    }

    public function testHomeofficeAlsOrtOderArbeitsortWirdHomeofficeMoeglich(): void
    {
        $alert = static fn (string $titel, string $ort): string => "{$titel}\nFirma - {$ort}\nSchnellbewerbung\nhttps://de.indeed.com/pagead/clk/dl?ad={$titel}\n\n";
        $vorschlag = static fn (string $titel, string $ort, string $arbeitsort): string => "{$titel}\nFirma\n{$ort}\nAnstellungsart: Vollzeit\n{$arbeitsort}\n\nJob anzeigen: https://cts.indeed.com/v3/{$titel}/anonym\n\n";

        $stellen = IndeedMail::stellen(
            $alert('A', 'Homeoffice')
            .$alert('B', 'home office')
            .$alert('C', 'Berlin')
            .$vorschlag('D', 'Berlin', 'Arbeitsort: Homeoffice, Büro')
            .$vorschlag('E', 'Berlin', 'Arbeitsort: Büro'),
        );

        self::assertSame(
            ['A' => Arbeitsmodell::HomeofficeMoeglich, 'B' => Arbeitsmodell::HomeofficeMoeglich, 'C' => Arbeitsmodell::Unbekannt, 'D' => Arbeitsmodell::HomeofficeMoeglich, 'E' => Arbeitsmodell::Unbekannt],
            array_column(array_map(static fn (AngabenAusMail $a): array => [$a->titel, $a->arbeitsmodell], $stellen), 1, 0),
        );
    }

    public function testVorschlagMitPlz(): void
    {
        $stellen = self::stellen('vorschlag-plz');

        self::assertCount(1, $stellen);
        self::assertSame(['Softwaretester Online Spiele (m/w/d)', 'CipSoft GmbH', '93049 Regensburg'], [$stellen[0]->titel, $stellen[0]->firma, $stellen[0]->ort]);
        self::assertSame('https://cts.indeed.com/v3/anonym-vorschlag-plz-001/anonym', $stellen[0]->originalLink);
    }

    /**
     * Dieselbe Stelle („Java Entwickler“ beim Landesamt) steht in zwei Mails mit verschiedenen Links; die Kennung ist
     * dieselbe.
     */
    public function testDieKennungBleibtVonMailZuMailGleichObwohlDieLinksWechseln(): void
    {
        $ausAlert = self::stelleMitTitel(self::stellen('alert'), 'Java Entwickler (w/m/d)');
        $ausBestaetigung = self::stelleMitTitel(self::stellen('alert-aktiviert'), 'Java Entwickler (w/m/d)');

        self::assertSame($ausAlert->externeId, $ausBestaetigung->externeId);
        self::assertNotSame($ausAlert->originalLink, $ausBestaetigung->originalLink);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $ausAlert->externeId);
    }

    public function testDieKennungErgibtSichAusFirmaTitelUndOrt(): void
    {
        $block = static fn (string $titel, string $firma, string $ort, string $link): string => "{$titel}\n{$firma} - {$ort}\nGerade geschaltet\n{$link}\n\n";

        $stellen = IndeedMail::stellen(
            $block('PHP Entwickler (m/w/d)', 'Muster GmbH', 'Berlin', 'https://de.indeed.com/pagead/clk/dl?ad=1')
            .$block('PHP Entwickler (w/m/d)', 'Muster', ' Berlin ', 'https://de.indeed.com/pagead/clk/dl?ad=2')
            .$block('PHP Entwickler (m/w/d)', 'Muster GmbH', 'Hamburg', 'https://de.indeed.com/pagead/clk/dl?ad=3')
            .$block('PHP Entwickler (m/w/d)', 'Andere GmbH', 'Berlin', 'https://de.indeed.com/pagead/clk/dl?ad=4')
            .$block('Java Entwickler (m/w/d)', 'Muster GmbH', 'Berlin', 'https://de.indeed.com/pagead/clk/dl?ad=5'),
        );

        self::assertSame(
            ['https://de.indeed.com/pagead/clk/dl?ad=1', 'https://de.indeed.com/pagead/clk/dl?ad=3', 'https://de.indeed.com/pagead/clk/dl?ad=4', 'https://de.indeed.com/pagead/clk/dl?ad=5'],
            array_map(static fn (AngabenAusMail $a): ?string => $a->originalLink, $stellen),
            'Gleiche Firma, gleicher Titel und gleicher Ort nach dem Normalisieren sind dieselbe Stelle; der erste Link zählt.',
        );
    }

    /**
     * Nennt eine Mail den Ort mit PLZ und eine andere ohne, oder einmal „Home Office“ und einmal „Homeoffice“, ist es
     * dieselbe Stelle (Kennung aus dem normalisierten Ort).
     */
    public function testDieKennungHaengtNichtAnPlzOderSchreibweiseDesOrts(): void
    {
        $alert = static fn (string $ort): AngabenAusMail => IndeedMail::stellen("PHP Entwickler (m/w/d)\nMuster GmbH - {$ort}\nhttps://de.indeed.com/pagead/clk/dl?ad=1\n")[0];
        $vorschlag = static fn (string $ort): AngabenAusMail => IndeedMail::stellen("PHP Entwickler (m/w/d)\nMuster GmbH\n{$ort}\n\nJob anzeigen: https://cts.indeed.com/v3/1\n")[0];

        self::assertSame($vorschlag('93049 Regensburg')->externeId, $alert('Regensburg')->externeId);
        self::assertSame($vorschlag('Home Office')->externeId, $alert('Homeoffice')->externeId);
        self::assertNotSame($alert('Regensburg')->externeId, $alert('Hamburg')->externeId);
    }

    public function testFirmaMitBindestrichTrenntAmLetzten(): void
    {
        $stellen = IndeedMail::stellen("Entwickler (m/w/d)\nMüller - Partner GmbH - Bad Tölz\nhttps://de.indeed.com/pagead/clk/dl?ad=1\n");

        self::assertSame(['Müller - Partner GmbH', 'Bad Tölz'], [$stellen[0]->firma, $stellen[0]->ort]);
    }

    public function testMailOhneStelle(): void
    {
        self::assertSame([], self::stellen('ohne-stelle'));
    }

    /**
     * Alle echten Mails mit Stellen werden vollständig gelesen (#292): Keine Stelle bleibt ungelesen, auch nicht
     * „Alle Jobs ansehen“, Suchlinks oder die Links der Fußzeile.
     */
    #[DataProvider('fixtures')]
    public function testEchteMailsHabenKeineNichtGelesenenStellen(string $name): void
    {
        $gelesen = IndeedMail::lesen(self::text($name));

        self::assertNotSame([], $gelesen->stellen);
        self::assertSame(0, $gelesen->nichtGelesen);
    }

    public function testEineStelleOhneFirmaUndOrtZaehltAlsNichtGelesen(): void
    {
        $text = str_replace("ITQ GmbH - Garching bei München\n", '', self::textMitLf('alert'), $ersetzt);
        self::assertSame(1, $ersetzt);

        $gelesen = IndeedMail::lesen($text);

        self::assertCount(1, $gelesen->stellen);
        self::assertSame(1, $gelesen->nichtGelesen);
        self::assertSame(2, $gelesen->gesamt());
    }

    public function testEinVorschlagOhneFirmaUndOrtZaehltAlsNichtGelesen(): void
    {
        $text = str_replace("CipSoft GmbH\n93049 Regensburg\nAnstellungsart: Vollzeit\n", '', self::textMitLf('vorschlag-plz'), $ersetzt);
        self::assertSame(1, $ersetzt);

        $gelesen = IndeedMail::lesen($text);

        self::assertSame([], $gelesen->stellen);
        self::assertSame(1, $gelesen->nichtGelesen);
    }

    /**
     * Dieselbe unlesbare Stelle zweimal, jedes Mal mit anderem Link, zählt nur einmal als nicht gelesen; abgeglichen
     * über die Zeilen des Absatzes ohne den Link.
     */
    public function testDieselbeUnlesbareStelleZweimalZaehltEinmal(): void
    {
        $ohneFirma = static fn (int $nr): string => "Titel\nGerade geschaltet\nhttps://de.indeed.com/pagead/clk/dl?ad={$nr}\n\n";
        $text = $ohneFirma(1)."Titel\nFirma - Berlin\nhttps://de.indeed.com/pagead/clk/dl?ad=3\n\n".$ohneFirma(2);

        $gelesen = IndeedMail::lesen($text);

        self::assertCount(1, $gelesen->stellen);
        self::assertSame(1, $gelesen->nichtGelesen);
    }

    public function testDieselbeStelleZweimalUndLinksOhneStelleZaehlenNichtAlsNichtGelesen(): void
    {
        $stelle = "Titel\nFirma - Berlin\nhttps://de.indeed.com/pagead/clk/dl?ad=1\n\n";
        $text = $stelle.$stelle
            ."Alle Jobs ansehen\n\nhttps://engage.indeed.com/f/a/3\n\n"
            ."Alle Jobs ansehen\nhttps://engage.indeed.com/f/a/4\n\n"
            ."Datenschutzerklärung: https://de.indeed.com/legal\nHilfebereich: https://support.indeed.com/hc/de\n\n"
            ."Halten Sie Ihr Indeed-Profil aktuell\nAlex Beispiel\nProfil bearbeiten: https://cts.indeed.com/v3/6\n";

        $gelesen = IndeedMail::lesen($text);

        self::assertCount(1, $gelesen->stellen);
        self::assertSame(0, $gelesen->nichtGelesen);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtures(): iterable
    {
        foreach (['alert', 'alert-aktiviert', 'vorschlag-homeoffice', 'vorschlag-mit-gehalt', 'vorschlag-plz'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('fixtures')]
    public function testNurHttpsLinksAufIndeed(string $name): void
    {
        $stellen = self::stellen($name);

        self::assertNotSame([], $stellen);
        foreach ($stellen as $stelle) {
            self::assertMatchesRegularExpression('#^https://(?:de|cts|engage)\.indeed\.com/#', (string) $stelle->originalLink);
            self::assertNull($stelle->link);
        }
    }

    #[DataProvider('fixtures')]
    public function testDerNameDesEmpfaengersStehtInKeinerAngabe(string $name): void
    {
        foreach (self::stellen($name) as $stelle) {
            self::assertStringNotContainsString('Alex', (string) json_encode([$stelle->titel, $stelle->firma, $stelle->ort, $stelle->ausschnitt, $stelle->gehalt], \JSON_UNESCAPED_UNICODE));
        }
    }

    public function testLinksAufAndereHostsWerdenVerworfen(): void
    {
        $alert = static fn (string $titel, string $link): string => "{$titel}\nFirma {$titel} - Berlin\n{$link}\n\n";
        $vorschlag = static fn (string $titel, string $link): string => "Guten Tag,\n\n{$titel}\nFirma {$titel}\nBerlin\n\nJob anzeigen: {$link}\n\n";

        $stellen = IndeedMail::stellen(
            $alert('Echt', 'https://de.indeed.com/pagead/clk/dl?ad=1')
            .$alert('Gefälscht', 'https://de.indeed.com.example.org/pagead/clk/dl?ad=1')
            .$alert('Fremd', 'https://example.org/indeed.com/1')
            .$alert('Ohne https', 'http://de.indeed.com/pagead/clk/dl?ad=1')
            .$alert('Mit Benutzer', 'https://nutzer@de.indeed.com/pagead/clk/dl?ad=1')
            .$alert('Mit Port', 'https://de.indeed.com:8443/pagead/clk/dl?ad=1')
            .$alert('Hauptdomain', 'https://indeed.com/viewjob?jk=1'),
        );
        self::assertSame(['Echt', 'Hauptdomain'], array_map(static fn (AngabenAusMail $a): string => $a->titel, $stellen));

        self::assertSame([], IndeedMail::stellen($vorschlag('Fremd', 'https://cts.indeed.com.example.org/v3/1')));
        self::assertCount(1, IndeedMail::stellen($vorschlag('Echt', 'https://cts.indeed.com/v3/1')));
    }

    public function testUnvollstaendigeBloeckeZaehlenNicht(): void
    {
        $text = "Ihre Job-E-Mail ist aktiviert.\n\nhttps://engage.indeed.com/f/a/1\n\n"
            ."Bearbeiten\n\nhttps://engage.indeed.com/f/a/2\n\n"
            ."Alle Jobs ansehen\nhttps://engage.indeed.com/f/a/3\n\n"
            ."Titel ohne Ort\nFirma ohne Ort\nhttps://de.indeed.com/pagead/clk/dl?ad=4\n\n"
            ."Titel\n - Ort ohne Firma\nhttps://de.indeed.com/pagead/clk/dl?ad=5\n\n"
            ."Datenschutzerklärung: https://de.indeed.com/legal\nHilfebereich: https://support.indeed.com/hc/de\n\n"
            ."Halten Sie Ihr Indeed-Profil aktuell\nAlex Beispiel\nProfil bearbeiten: https://cts.indeed.com/v3/6\n\n"
            ."Nur Titel\nNur Firma\n\nJob anzeigen: https://cts.indeed.com/v3/7\n";

        self::assertSame([], IndeedMail::stellen($text));
    }

    public function testEinOrtUeber255ZeichenFaelltWegSamtStelle(): void
    {
        $lang = str_repeat('ü', IndeedMail::MAX_ORT_ZEICHEN + 1);
        $text = "Zu langer Ort\nFirma A - {$lang}\nhttps://de.indeed.com/pagead/clk/dl?ad=1\n\n"
            ."Gerade noch\nFirma C - ".str_repeat('ü', IndeedMail::MAX_ORT_ZEICHEN)."\nhttps://de.indeed.com/pagead/clk/dl?ad=3\n\n";

        self::assertSame(['Gerade noch'], array_map(static fn (AngabenAusMail $a): string => $a->titel, IndeedMail::stellen($text)));
    }

    public function testErkenntIndeedAnDerAbsenderdomain(): void
    {
        self::assertTrue(IndeedMail::istVon('donotreply@jobalert.indeed.com'));
        self::assertTrue(IndeedMail::istVon('donotreply@match.indeed.com'));
        self::assertTrue(IndeedMail::istVon('no-reply@indeed.com'));
        self::assertTrue(IndeedMail::istVon('DoNotReply@JobAlert.Indeed.com'));
        self::assertFalse(IndeedMail::istVon('info@jobagent.stepstone.de'));
        self::assertFalse(IndeedMail::istVon('donotreply@indeed.com.example.org'));
        self::assertFalse(IndeedMail::istVon('donotreply@nichtindeed.com'));
        self::assertFalse(IndeedMail::istVon(''));
    }

    /**
     * @param list<AngabenAusMail> $stellen
     */
    private static function stelleMitTitel(array $stellen, string $titel): AngabenAusMail
    {
        foreach ($stellen as $stelle) {
            if ($titel === $stelle->titel) {
                return $stelle;
            }
        }
        self::fail('Keine Stelle mit dem Titel '.$titel);
    }

    /**
     * @return list<AngabenAusMail>
     */
    private static function stellen(string $name): array
    {
        return IndeedMail::stellen(self::text($name));
    }

    private static function text(string $name): string
    {
        $roh = file_get_contents(__DIR__.'/../../Fixtures/indeed/'.$name.'.eml');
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

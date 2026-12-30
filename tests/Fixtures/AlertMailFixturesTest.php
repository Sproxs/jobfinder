<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Service\AlertMail\Empfaenger;
use App\Service\AlertMail\Mailinhalt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die echten, anonymisierten Mails ohne Stelle aus tests/Fixtures/{linkedin,stepstone,indeed}/ (#250): Sie
 * gehören unter „nicht erkannte Mails“. `X-Original-To`, `X-Forwarded-To` und `Delivered-To` sind nach dem Aufbau aus
 * dem Weiterleitungstest in #248 nachgebaut, die übrigen Transportkopfzeilen fehlen (siehe docs/quellen.md). Die
 * Indeed-Mail hat nur einen HTML-Teil. Die Prüfung auf Anonymisierung gilt für alle Mails in diesen Ordnern, auch die
 * mit Stellen (#251, #252, #253).
 */
final class AlertMailFixturesTest extends TestCase
{
    /** Die Alert-Adresse in den Fixtures */
    public const string ALERT_ADRESSE = 'alert-beispiel@example.org';

    /**
     * Alle Mailadressen, die in den Fixtures stehen dürfen: Beispieladressen und die Absender der Portale.
     */
    private const array ERLAUBTE_ADRESSEN = [
        'aehnliche-jobs@example.org',
        'alert@example.org',
        'alert-2@example.org',
        'alert-beispiel@example.org',
        'alex@example.org',
        'anonym@bounce.linkedin.com',
        'donotreply@jobalert.indeed.com',
        'donotreply@match.indeed.com',
        'indeed-alert@example.org',
        'indeed-alert-aktiviert@example.org',
        'indeed-ohne-stelle@example.org',
        'indeed-vorschlag-homeoffice@example.org',
        'indeed-vorschlag-mit-gehalt@example.org',
        'indeed-vorschlag-plz@example.org',
        // Kein Mailadresse, sondern ein Bildname im HTML-Teil einer Indeed-Mail
        'indeed_retina@2x.png',
        'info@email.stepstone.de',
        'info@jobagent.stepstone.de',
        'jobalerts-noreply@linkedin.com',
        'jobs-noreply@linkedin.com',
        'empfehlung-eine-firma@example.org',
        'empfehlung-mit-gruppen@example.org',
        'empfehlung-passend-zum-profil@example.org',
        'gespeicherter-job@example.org',
        'no-reply@indeed.com',
        'ohne-stelle@example.org',
        'sammelpostfach@example.org',
        'stepstone-alert@example.org',
        'stepstone-alert-doppelt-1@example.org',
        'stepstone-alert-doppelt-2@example.org',
        // Message-IDs der Einzelvorschläge (#320)
        'stepstone-einzelvorschlag-1@example.org',
        'stepstone-einzelvorschlag-2@example.org',
        'stepstone-einzelvorschlag-3@example.org',
        'stepstone-einzelvorschlag-4@example.org',
        'stepstone-ohne-stelle@example.org',
    ];

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function mails(): iterable
    {
        yield 'linkedin' => ['linkedin', 'jobs-noreply@linkedin.com', 'Alex Beispiel, auf Jobsuche?', 'Lassen Sie sich finden, statt selbst zu suchen'];
        yield 'stepstone' => ['stepstone', 'info@email.stepstone.de', 'Spare Zeit bei der Jobsuche!', 'Glückwunsch, den ersten Schritt zum neuen Job hast du geschafft!'];
        yield 'indeed' => ['indeed', 'no-reply@indeed.com', 'Heißer Tipp: Nicht lange warten, “jetzt bewerben”', 'Dein nächster Job ist schon in Reichweite'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function portale(): iterable
    {
        foreach (self::mails() as $name => [$portal]) {
            yield $name => [$portal];
        }
    }

    /**
     * Alle Fixtures aus Mails, auch die mit Stellen (#251).
     *
     * @return iterable<string, array{string}>
     */
    public static function alleFixtures(): iterable
    {
        foreach (glob(__DIR__.'/{linkedin,stepstone,indeed}/*.eml', \GLOB_BRACE) ?: [] as $datei) {
            $name = basename(\dirname($datei)).'/'.basename($datei, '.eml');
            yield $name => [$name];
        }
    }

    public static function roh(string $portal, string $datei = 'ohne-stelle'): string
    {
        $roh = file_get_contents(__DIR__.'/'.$portal.'/'.$datei.'.eml');
        self::assertIsString($roh);

        return $roh;
    }

    /**
     * Eine Fixture als reine Textmail an ALERT_ADRESSE, im Text genau eine Stelle geändert: für Mails, aus denen der
     * Parser nur einen Teil der Stellen lesen kann (#292).
     */
    public static function mitGeaendertemText(string $portal, string $datei, string $suchen, string $ersetzen): string
    {
        $inhalt = Mailinhalt::ausRoh(self::roh($portal, $datei));
        $text = str_replace("\r\n", "\n", (string) $inhalt->text);
        self::assertSame(1, substr_count($text, $suchen), 'Der Text kommt genau einmal vor: '.$suchen);
        $text = str_replace($suchen, $ersetzen, $text);

        return 'X-Original-To: '.self::ALERT_ADRESSE."\r\nFrom: ".$inhalt->absender."\r\nSubject: Neue Jobs\r\nMIME-Version: 1.0\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n".str_replace("\n", "\r\n", $text);
    }

    #[DataProvider('portale')]
    public function testDieAlertAdresseKommtAusXOriginalTo(string $portal): void
    {
        self::assertSame([self::ALERT_ADRESSE], Empfaenger::ausKopf(self::kopf(self::roh($portal))));
    }

    #[DataProvider('mails')]
    public function testAbsenderBetreffUndTextOhneHtml(string $portal, string $absender, string $betreff, string $satz): void
    {
        $inhalt = Mailinhalt::ausRoh(self::roh($portal));

        self::assertSame($absender, $inhalt->absender);
        self::assertSame($betreff, $inhalt->betreff);
        self::assertNotNull($inhalt->text);
        self::assertStringContainsString($satz, $inhalt->text);
        self::assertDoesNotMatchRegularExpression('/<\s*(img|a|table|div|style|html)\b/i', $inhalt->text);
        self::assertStringNotContainsString('src=', $inhalt->text);
    }

    #[DataProvider('mails')]
    public function testNurAbsenderUndBetreffAusDemKopf(string $portal, string $absender, string $betreff, string $satz): void
    {
        $inhalt = Mailinhalt::ausKopf(self::kopf(self::roh($portal)));

        self::assertSame($absender, $inhalt->absender);
        self::assertSame($betreff, $inhalt->betreff);
        self::assertNull($inhalt->text, $satz);
    }

    #[DataProvider('alleFixtures')]
    public function testIstAnonymisiert(string $fixture): void
    {
        [$portal, $datei] = explode('/', $fixture);
        $roh = self::roh($portal, $datei);
        $text = quoted_printable_decode((string) preg_replace('/=\r?\n/', '', $roh));

        preg_match_all('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', $text, $treffer);
        self::assertSame([], array_values(array_diff(array_unique($treffer[0]), self::ERLAUBTE_ADRESSEN)), 'Nur Beispieladressen und Absender der Portale.');

        // Persönliche Kennungen in Links und Zählpixeln heißen „anonym“
        foreach (['midToken', 'midSig', 'trkEmail', 'eid', 'otpToken', 'urlhash', 'loid'] as $parameter) {
            preg_match_all('/[?&;]'.$parameter.'=([^&"\s]*)/', html_entity_decode($text), $werte);
            foreach ($werte[1] as $wert) {
                self::assertSame('anonym', $wert, $parameter);
            }
        }
        preg_match_all('~https://(?:click\.stepstone\.de|engage\.indeed\.com)/[^"\s]*~', $text, $links);
        foreach ($links[0] as $link) {
            self::assertMatchesRegularExpression('#/(?:f/a|q)/anonym-[\w-]+~~/\w+~/anonym(?:~~)?$#', $link);
        }
        // Indeed (#253): Einzelvorschläge über cts.indeed.com, Alerts über de.indeed.com/pagead mit Kennungen als Parameter
        preg_match_all('~https://cts\.indeed\.com/[^"\s]*~', $text, $links);
        foreach ($links[0] as $link) {
            self::assertMatchesRegularExpression('#^https://cts\.indeed\.com/v3/anonym-[\w-]+/anonym$#', $link);
        }
        preg_match_all('~https://de\.indeed\.com/pagead/[^"\s]*~', html_entity_decode($text), $links);
        foreach ($links[0] as $link) {
            parse_str((string) parse_url($link, \PHP_URL_QUERY), $parameter);
            foreach ($parameter as $name => $wert) {
                if ('mo' !== $name) {
                    self::assertIsString($wert);
                    self::assertMatchesRegularExpression('/^anonym(?:-[\w-]+)?$/', $wert, (string) $name);
                }
            }
        }
        self::assertStringNotContainsStringIgnoringCase('received:', $text, 'Transportkopfzeilen fehlen.');
        self::assertStringNotContainsStringIgnoringCase('dkim-signature', $text);
    }

    /**
     * Indeed zeigt in Einzelvorschlägen neben dem Namen des Empfängers ein rundes Profilbild mit seinen Initialen
     * (#253). Dort dürfen nur die Initialen des Ersatznamens „Alex Beispiel“ stehen.
     */
    #[DataProvider('alleFixtures')]
    public function testInitialenImProfilbildPassenZumErsatznamen(string $fixture): void
    {
        [$portal, $datei] = explode('/', $fixture);
        $text = quoted_printable_decode((string) preg_replace('/=\r?\n/', '', self::roh($portal, $datei)));

        preg_match_all('~border-radius:75px[^>]*>([^<]*)</td>~', $text, $initialen);
        if (str_starts_with($fixture, 'indeed/vorschlag-')) {
            self::assertNotEmpty($initialen[1], 'Einzelvorschläge von Indeed zeigen ein Profilbild mit Initialen.');
            self::assertStringContainsString('Alex Beispiel', $text);
        }
        foreach ($initialen[1] as $wert) {
            self::assertSame('AB', trim($wert), 'Nur die Initialen des Ersatznamens.');
        }
    }

    private static function kopf(string $roh): string
    {
        $ende = strpos($roh, "\r\n\r\n");
        self::assertIsInt($ende);

        return substr($roh, 0, $ende);
    }
}

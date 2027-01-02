<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\AnsprechpartnerRepository;
use App\Repository\BewertungRepository;
use App\Service\Ansprechpartner\AnsprechpartnerAusAnzeige;
use App\Service\Bewerbungsadresse\Abrufausgang;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Adressstand;
use App\Service\Bewerbungsadresse\Auswahlstand;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Hostdrossel;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use App\Service\Bewerbungsadresse\RobotsPruefung;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungen;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\AdresswahlAttrappe;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TextwahlAttrappe;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Bewerbungsadresse in der verlinkten Originalanzeige (#300, Konzept § 4.12): nur der Link der Anzeige, höchstens einmal
 * je Anzeige, mit den Schutzregeln von „Stelle per URL“, gedrosselt und mit Beachtung der robots.txt; gleiche Regeln wie
 * im Anzeigentext (#299), ein Formular ergibt den Bewerbungslink. Ohne Netz: Der Seitenabruf ist eine Attrappe, die
 * Uhr eine MockClock.
 */
final class OriginalanzeigenabrufTest extends TestCase
{
    private const string SCHLUESSEL = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private const string LINK = 'https://karriere.firma.example/jobs/4711';

    private const string ROBOTS = 'https://karriere.firma.example/robots.txt';

    private const string SEITE = '<html><body><h1>PHP-Entwickler</h1><p>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</p></body></html>';

    private SeitenabrufAttrappe $seiten;

    private AdresswahlAttrappe $wahl;

    private MockClock $uhr;

    /** @var \ArrayObject<int, array{string, array<mixed>}> */
    private \ArrayObject $log;

    protected function setUp(): void
    {
        $this->seiten = new SeitenabrufAttrappe();
        $this->wahl = new AdresswahlAttrappe();
        $this->seiten->proUrl[self::ROBOTS] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
        $this->uhr = new MockClock('2026-12-29 10:00:00');
        $this->log = new \ArrayObject();
    }

    public function testFindetDieAdresseInDerOriginalanzeigeUndSpeichertSieAnDerAnzeige(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $ablage = self::ablage();

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        self::assertSame([self::ROBOTS, self::LINK], $this->seiten->urls);
        // Zeitpunkt des Abrufs, nach einer Sekunde Abstand zur robots.txt
        self::assertEquals($this->uhr->now(), $ba->getOriginalanzeigeAbgerufenAm());
        $originalanzeige = $ablage->lesen($ba);
        self::assertNotNull($originalanzeige);
        self::assertSame(Abrufergebnis::Gelesen, $originalanzeige->ergebnis);
        self::assertSame(self::LINK, $originalanzeige->link);
        self::assertSame('jobs@firma.example', $originalanzeige->adressen->bewerbungsadresse()?->adresse);
        self::assertSame(Fundort::Originalanzeige, $originalanzeige->adressen->bewerbungsadresse()->fundort);
        self::assertSame('Bitte senden Sie Ihre Bewerbung an jobs@firma.example.', $originalanzeige->adressen->bewerbungsadresse()->fundstelle);
        self::assertNull($originalanzeige->adressen->bewerbungslink);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function befund(): iterable
    {
        $hex = '5a';
        foreach (str_split('jobs@firma.example') as $zeichen) {
            $hex .= \sprintf('%02x', \ord($zeichen) ^ 0x5A);
        }
        yield 'mailto mit anderem Linktext und subject' => ['<p>Bitte senden Sie Ihre Bewerbung <a href="mailto:jobs@firma.example?subject=Bewerbung">per E-Mail</a>.</p>'];
        yield 'im footer' => ['<p>Wir freuen uns auf dich.</p><footer>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</footer>'];
        yield 'im form' => ['<form><p>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</p></form>'];
        yield 'im button' => ['<button>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</button>'];
        yield 'in nav' => ['<nav><a href="/">Start</a></nav><nav>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</nav>'];
        yield 'Cloudflare-Spamschutz' => ['<p>Bitte senden Sie Ihre Bewerbung an <span class="__cf_email__" data-cfemail="'.$hex.'">[email&#160;protected]</span>.</p>'];
        yield 'Cloudflare-Spamschutz (Link)' => ['<p>Bitte senden Sie Ihre Bewerbung <a href="/cdn-cgi/l/email-protection#'.$hex.'">per E-Mail</a>.</p>'];
        yield 'mailto-Bewerben neben Link zum Teilen' => ['<p>Bitte bewerben Sie sich: <a href="mailto:jobs@firma.example?subject=Bewerbung">per E-Mail</a><a href="https://teilen.example/share?u=1">Stelle teilen</a></p>'];
        yield 'noscript' => ['<noscript>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</noscript>'];
        yield 'versteckter Teil' => ['<p>Bitte senden Sie Ihre Bewerbung an jobs@<span style="display: none">null</span>firma.example.</p>'];
        yield 'versteckter Teil (aria-hidden)' => ['<p>Bitte senden Sie Ihre Bewerbung an jobs@<span aria-hidden="true">null</span>firma.example.</p>'];
    }

    /**
     * #363: Auch die Originalanzeige wird vollständig gelesen, mit Linkzielen und Spamschutz, ohne versteckte Teile; die
     * Adresse wird eingeordnet wie im gleichen Satz ohne Link oder Schutz.
     */
    #[DataProvider('befund')]
    public function testLiestDieGanzeOriginalanzeige(string $html): void
    {
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<html><body><h1>PHP-Entwickler</h1>'.$html.'</body></html>', 'text/html', 'utf-8');
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        $originalanzeige = self::ablage()->lesen($ba);
        self::assertNotNull($originalanzeige);
        self::assertSame(['jobs@firma.example'], array_map(static fn ($fund): string => $fund->adresse, $originalanzeige->adressen->funde));
        self::assertSame('jobs@firma.example', $originalanzeige->adressen->bewerbungsadresse()?->adresse, 'zum Bewerben wie im gleichen Satz ohne Link oder Schutz');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function portalLinks(): iterable
    {
        yield 'alleinstehender Link' => ['<p><a href="/portal">Bewerbungen nehmen wir ausschließlich über unser Bewerberportal entgegen.</a></p>'];
        yield 'Knopf-Link' => ['<a class="knopf" href="/portal">Bewerbung ausschließlich über unser Online-Portal</a>'];
    }

    /**
     * Mängelliste PR #367 (4. Prüfung): Ein alleinstehender Link oder Knopf-Link, der das Portal verlangt, löst „Portal
     * verlangt“ aus wie im Seitentext vor #363; die Adresse wird keine Bewerbungsadresse.
     */
    #[DataProvider('portalLinks')]
    public function testAlleinstehenderPortalLinkInDerOriginalanzeige(string $link): void
    {
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<html><body><h1>PHP-Entwickler</h1><p>Bitte senden Sie Ihre Bewerbung an jobs@firma.example.</p>'.$link.'</body></html>', 'text/html', 'utf-8');
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);

        $this->abruf()->fuerTreffer($sichtung);

        $adressen = self::ablage()->lesen($ba)?->adressen;
        self::assertNotNull($adressen);
        self::assertTrue($adressen->portalVerlangt);
        self::assertSame(Adressstand::PortalVerlangt, $adressen->stand());
        self::assertNull($adressen->bewerbungsadresse());
    }

    public function testLinkZumTeilenUndDatenschutzImFussDerOriginalanzeige(): void
    {
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<html><body><h1>PHP-Entwickler</h1><p>Wir freuen uns auf dich.</p>'
            .'<a href="mailto:freund@firma.example?subject=Job&amp;body=Schau%20mal">Stelle per Mail teilen</a>'
            .'<footer><a href="mailto:datenschutz@firma.example">Datenschutz</a> · Firma GmbH · info@firma.example</footer></body></html>', 'text/html', 'utf-8');
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);

        $this->abruf()->fuerTreffer($sichtung);

        $originalanzeige = self::ablage()->lesen($ba);
        self::assertNotNull($originalanzeige);
        self::assertNull($originalanzeige->adressen->bewerbungsadresse());
        self::assertSame(
            ['freund@firma.example' => 'anderer_zweck', 'datenschutz@firma.example' => 'anderer_zweck', 'info@firma.example' => 'anderer_zweck'],
            array_combine(array_map(static fn ($fund): string => $fund->adresse, $originalanzeige->adressen->funde), array_map(static fn ($fund): string => $fund->einordnung->value, $originalanzeige->adressen->funde)),
        );
    }

    /**
     * Korrektur zu #300: Unter den Adressen der gelesenen Originalanzeige wählt die KI (Adresswahl) die Bewerbungsadresse;
     * ihre Auswahl steht mit dem Ergebnis an der Anzeige, die Einordnung der Regeln bleibt daneben erhalten.
     */
    public function testDieKiWaehltUnterDenAdressenDerOriginalanzeige(): void
    {
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<p>Bewerbungen an jobs@firma.example.</p><p>Oder bewirb dich unter karriere@firma.example.</p>', 'text/html', 'utf-8');
        $this->wahl->auswahl = Adressauswahl::gewaehlt('karriere@firma.example', 'Steht im Satz zur Bewerbung.');
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        self::assertCount(1, $this->wahl->aufrufe);
        [$fuer, $gelesen, $ueberApiKey] = $this->wahl->aufrufe[0];
        self::assertSame($sichtung, $fuer, 'für das Konto des Treffers, der den Abruf auslöste');
        self::assertFalse($ueberApiKey);
        self::assertSame(Adressstand::Mehrdeutig, $gelesen->adressen->stand(), 'die KI bekommt die Funde der Regeln');
        $originalanzeige = self::ablage()->lesen($ba);
        self::assertNotNull($originalanzeige);
        self::assertSame(Auswahlstand::Gewaehlt, $originalanzeige->auswahl->stand);
        self::assertSame('karriere@firma.example', $originalanzeige->wirksameAdressen()->bewerbungsadresse()?->adresse);
        self::assertSame(Adressstand::Mehrdeutig, $originalanzeige->adressen->stand());
    }

    public function testSolangeDieAuswahlAussteht(): void
    {
        $this->wahl->auswahl = Adressauswahl::offen(7, $this->uhr->now());
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);

        $this->abruf()->fuerTreffer($sichtung);

        $originalanzeige = self::ablage()->lesen($ba);
        self::assertNotNull($originalanzeige);
        self::assertTrue($originalanzeige->auswahl->istOffen());
        self::assertNull($originalanzeige->wirksameAdressen()->bewerbungsadresse(), 'nur vorbereiten, bis die KI gewählt hat');
        self::assertNull(self::bewerbungsadressen()->erkannt($sichtung)->bewerbungsadresse());
    }

    public function testOhneGeleseneSeiteKeineAuswahl(): void
    {
        $this->seiten->proUrl[self::LINK] = SeitenabrufFehlgeschlagen::zeitUeberschritten(10.0);
        [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK);

        $this->abruf()->fuerTreffer($sichtung);

        self::assertSame([], $this->wahl->aufrufe);
    }

    public function testHoechstensEinmalJeAnzeige(): void
    {
        [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $abruf = $this->abruf();
        $abruf->fuerTreffer($sichtung);
        $this->seiten->urls = [];

        self::assertSame(Abrufausgang::SchonAbgerufen, $abruf->fuerTreffer($sichtung));
        self::assertSame(Abrufausgang::SchonAbgerufen, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame([], $this->seiten->urls);
    }

    /**
     * PO-Entscheidung 2 (29.12.2026): Ein Ergebnis zur Originalanzeige gilt für alle freigegebenen Konten, die die
     * Anzeige sehen. Ruft Konto A ab, kommt für Konto B ohne weitere Anfrage SchonAbgerufen heraus, und B sieht die Adresse.
     */
    public function testHoechstensEinmalJeAnzeigeAuchUeberKontenHinweg(): void
    {
        [$annasTreffer, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        // Die KI hat den Text gelesen und nichts gefunden (#326, F1): erst dann gilt die Adresse aus der Originalanzeige
        self::textlesungsablage()->speichern($ba, new Textlesung(Textlesungsablage::pruefsumme('Wir freuen uns auf dich.'), Adressauswahl::gewaehlt(null, 'Keine eindeutige.')));
        $stelle = $annasTreffer->getStelle();
        $bensTreffer = new Sichtung(self::jobsuchender('ben@example.org'), $stelle, new \DateTimeImmutable('2026-12-29'));
        $bensTreffer->manuellAufnehmen(new \DateTimeImmutable('2026-12-29'));

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($annasTreffer));
        $this->seiten->urls = [];

        self::assertSame(Abrufausgang::SchonAbgerufen, $this->abruf()->fuerTreffer($bensTreffer));
        self::assertSame([], $this->seiten->urls);

        $verschluesselung = new ApiKeyVerschluesselung(self::SCHLUESSEL);
        $adressen = new Bewerbungsadressen(
            new Bewerbungsadressenablage(new Bewerbungsadresssuche(), $verschluesselung),
            new Originalanzeigenablage($verschluesselung),
            self::textlesungsablage(),
            $verschluesselung,
            self::createStub(EntityManagerInterface::class),
            $this->uhr,
            self::createStub(BewertungRepository::class),
        );
        foreach ([$annasTreffer, $bensTreffer] as $sichtung) {
            $adresse = $adressen->erkannt($sichtung)->bewerbungsadresse();
            self::assertSame('jobs@firma.example', $adresse?->adresse);
            self::assertSame(Fundort::Originalanzeige, $adresse->fundort);
        }
        self::assertNotNull($ba->getOriginalanzeigeAbgerufenAm());
    }

    public function testEinGescheiterterAbrufWirdNichtSofortWiederholt(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::LINK] = SeitenabrufFehlgeschlagen::zeitUeberschritten(10.0);

        self::assertSame(Abrufausgang::Fehlgeschlagen, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame(Abrufergebnis::Fehlgeschlagen, self::ablage()->lesen($ba)?->ergebnis);

        $this->seiten->urls = [];
        self::assertSame(Abrufausgang::SchonAbgerufen, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame([], $this->seiten->urls);
    }

    /**
     * #366, K6: Nach einem Zeitlimit folgen höchstens zwei weitere Versuche, nach etwa einer Stunde und nach einem Tag,
     * ohne neue Websuche; danach keiner mehr.
     */
    public function testNachEinemZeitlimitHoechstensZweiWeitereVersuche(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::LINK] = SeitenabrufFehlgeschlagen::zeitUeberschritten(10.0);
        $this->abruf()->fuerTreffer($sichtung);
        $gespeichert = self::ablage()->lesen($ba);
        self::assertTrue($gespeichert?->voruebergehend);
        self::assertEquals($this->uhr->now()->modify('+1 hour'), $gespeichert->wiederholung->erneutAb);

        $versuche = [];
        foreach (['+59 minutes', '+2 minutes', '+23 hours', '+2 hours', '+30 days'] as $spaeter) {
            $this->uhr->modify($spaeter);
            $this->seiten->urls = [];
            $this->abruf()->fuerTreffer($sichtung);
            $versuche[$spaeter] = \in_array(self::LINK, $this->abgerufen(), true);
        }

        self::assertSame(['+59 minutes' => false, '+2 minutes' => true, '+23 hours' => false, '+2 hours' => true, '+30 days' => false], $versuche, 'nach einer Stunde und nach einem Tag, dann keiner mehr');
        self::assertNull(self::ablage()->lesen($ba)?->wiederholung->erneutAb);
    }

    public function testKlapptDerWeitereVersuchGiltSeinErgebnis(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::LINK] = SeitenabrufFehlgeschlagen::httpStatus(503);
        $this->abruf()->fuerTreffer($sichtung);

        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
        $this->uhr->modify('+1 hour');
        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        $gespeichert = self::ablage()->lesen($ba);
        self::assertSame(Abrufergebnis::Gelesen, $gespeichert?->ergebnis);
        self::assertSame('jobs@firma.example', $gespeichert->adressen->bewerbungsadresse()?->adresse);
        self::assertNull($gespeichert->wiederholung->erneutAb);
    }

    /**
     * @return iterable<string, array{SeitenabrufFehlgeschlagen|AbgerufeneSeite, ?AbgerufeneSeite}>
     */
    public static function keinWeitererVersuch(): iterable
    {
        yield 'HTTP 403' => [SeitenabrufFehlgeschlagen::httpStatus(403), null];
        yield 'HTTP 404' => [SeitenabrufFehlgeschlagen::httpStatus(404), null];
        yield 'robots.txt verbietet' => [new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8'), new AbgerufeneSeite("User-agent: *\nDisallow: /", 'text/plain', null)];
    }

    /**
     * #366, K6: Nach 403, 404 und einem Verbot durch die robots.txt folgt kein weiterer Versuch.
     */
    #[DataProvider('keinWeitererVersuch')]
    public function testKeinWeitererVersuchNach403Oder404OderRobotsVerbot(SeitenabrufFehlgeschlagen|AbgerufeneSeite $antwort, ?AbgerufeneSeite $robots): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::LINK] = $antwort;
        if (null !== $robots) {
            $this->seiten->proUrl[self::ROBOTS] = $robots;
        }
        $this->abruf()->fuerTreffer($sichtung);
        self::assertNull(self::ablage()->lesen($ba)?->wiederholung->erneutAb);

        foreach (['+1 hour', '+1 day', '+30 days'] as $spaeter) {
            $this->uhr->modify($spaeter);
            $this->seiten->urls = [];
            self::assertSame(Abrufausgang::SchonAbgerufen, $this->abruf()->fuerTreffer($sichtung));
            self::assertSame([], $this->seiten->urls, $spaeter);
        }
    }

    /**
     * #366, Regel 1: Ein vor #366 abgeschlossener Abruf ohne Bewerbungsadresse wird nach dem Deployment genau einmal
     * wiederholt, auch wenn der Lauf mehrfach startet; ein Verbot durch die robots.txt nicht.
     */
    public function testEinAbrufVonVorDemDeploymentWirdGenauEinmalWiederholt(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->alterAbruf($ba, Abrufergebnis::Gelesen);
        self::assertTrue(self::ablage()->lesen($ba)?->einmalWiederholen);

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame([self::ROBOTS, self::LINK], $this->seiten->urls);
        $gespeichert = self::ablage()->lesen($ba);
        self::assertFalse($gespeichert?->einmalWiederholen);
        self::assertSame('jobs@firma.example', $gespeichert->adressen->bewerbungsadresse()?->adresse, 'die bessere Suche findet die Adresse');

        foreach (['+1 minute', '+1 day'] as $spaeter) {
            $this->uhr->modify($spaeter);
            $this->seiten->urls = [];
            self::assertSame(Abrufausgang::SchonAbgerufen, $this->abruf()->fuerTreffer($sichtung), 'nur einmal');
            self::assertSame([], $this->seiten->urls);
        }
    }

    public function testEinRobotsVerbotVonVorDemDeploymentWirdNichtWiederholt(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->alterAbruf($ba, Abrufergebnis::RobotsVerboten);

        self::assertSame(Abrufausgang::SchonAbgerufen, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame([], $this->seiten->urls);
    }

    /**
     * #366, Regel 6: Scheitert die Wiederholung, bleibt das bisherige Ergebnis bestehen.
     */
    public function testScheitertDieWiederholungBleibtDasBisherigeErgebnis(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->alterAbruf($ba, Abrufergebnis::Gelesen, 'info@firma.example');
        $vorher = $ba->getOriginalanzeigeAbgerufenAm();
        $this->seiten->proUrl[self::LINK] = SeitenabrufFehlgeschlagen::zeitUeberschritten(10.0);

        self::assertSame(Abrufausgang::Fehlgeschlagen, $this->abruf()->fuerTreffer($sichtung));

        $gespeichert = self::ablage()->lesen($ba);
        self::assertSame(Abrufergebnis::Gelesen, $gespeichert?->ergebnis);
        self::assertSame(['info@firma.example'], array_map(static fn (Adressfund $fund): string => $fund->adresse, $gespeichert->adressen->funde));
        self::assertEquals($vorher, $ba->getOriginalanzeigeAbgerufenAm(), 'Datum des bisherigen Abrufs');
        self::assertFalse($gespeichert->einmalWiederholen, 'nicht noch einmal nach dem Deployment');
        self::assertEquals($this->uhr->now()->modify('+1 hour'), $gespeichert->wiederholung->erneutAb, 'aber nach dem Ausfall (K6)');
    }

    /**
     * #366, Regel 6: Steht nach einem weiteren, gelesenen Abruf die Auswahl der KI aus (Claude-Abo), bleibt das bisherige
     * Ergebnis sichtbar und gilt, bis sie da ist; scheitert sie, bleibt es bestehen, samt Datum des bisherigen Abrufs.
     */
    public function testBeiAusstehenderAuswahlBleibtDasBisherigeErgebnisUndBestehtWennSieScheitert(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->alterAbruf($ba, Abrufergebnis::Gelesen, 'info@firma.example');
        $vorher = $ba->getOriginalanzeigeAbgerufenAm();
        $this->wahl->auswahl = Adressauswahl::offen(7, $this->uhr->now());

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        $gespeichert = self::ablage()->lesen($ba);
        self::assertNotNull($gespeichert);
        self::assertTrue($gespeichert->auswahl->istOffen(), 'die Auswahl zum neuen Ergebnis steht aus');
        self::assertSame(['jobs@firma.example'], self::adressen($gespeichert));
        self::assertTrue($gespeichert->wirdWiederholt());
        self::assertSame(['info@firma.example'], self::adressen($gespeichert->sichtbar()), 'das bisherige Ergebnis bleibt sichtbar');
        self::assertEquals($vorher, $gespeichert->sichtbar()->abgerufenAm);
        self::assertSame(['info@firma.example'], array_map(static fn (Adressfund $fund): string => $fund->adresse, self::bewerbungsadressen()->amTreffer($sichtung)->originalanzeige->adressen->funde ?? []), 'auch in der Detailansicht');

        self::ablage()->aktualisieren($ba, $gespeichert->mitAuswahl(Adressauswahl::gescheitert()));

        $danach = self::ablage()->lesen($ba);
        self::assertNotNull($danach);
        self::assertSame(['info@firma.example'], self::adressen($danach), 'die gescheiterte Auswahl lässt das bisherige Ergebnis bestehen');
        self::assertSame(Auswahlstand::Regeln, $danach->auswahl->stand);
        self::assertNull($danach->vorherige);
        self::assertFalse($danach->wirdWiederholt());
        self::assertEquals($vorher, $ba->getOriginalanzeigeAbgerufenAm(), 'Datum des bisherigen Abrufs');
    }

    /**
     * #366, Regel 6: Ist die Auswahl der KI nach dem weiteren Abruf da, gilt das neue Ergebnis.
     */
    public function testIstDieAusstehendeAuswahlDaGiltDasNeueErgebnis(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->alterAbruf($ba, Abrufergebnis::Gelesen, 'info@firma.example');
        $this->wahl->auswahl = Adressauswahl::offen(7, $this->uhr->now());
        $this->abruf()->fuerTreffer($sichtung);
        $gespeichert = self::ablage()->lesen($ba) ?? self::fail();

        self::ablage()->aktualisieren($ba, $gespeichert->mitAuswahl(Adressauswahl::gewaehlt('jobs@firma.example', 'Die Anzeige bittet darum.')));

        $danach = self::ablage()->lesen($ba);
        self::assertNotNull($danach);
        self::assertSame('jobs@firma.example', $danach->wirksameAdressen()->bewerbungsadresse()?->adresse);
        self::assertNull($danach->vorherige);
        self::assertEquals($this->uhr->now(), $ba->getOriginalanzeigeAbgerufenAm(), 'Datum des neuen Abrufs');
    }

    /**
     * #366, Regel 6: Scheitert die Auswahl der KI schon beim weiteren Abruf (API-Key), bleibt das bisherige Ergebnis.
     */
    public function testScheitertDieAuswahlSofortBleibtDasBisherigeErgebnis(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->alterAbruf($ba, Abrufergebnis::Gelesen, 'info@firma.example');
        $this->wahl->auswahl = Adressauswahl::gescheitert();

        $this->abruf()->fuerTreffer($sichtung);

        $danach = self::ablage()->lesen($ba);
        self::assertNotNull($danach);
        self::assertSame(['info@firma.example'], self::adressen($danach));
        self::assertNull($danach->vorherige);
        self::assertFalse($danach->einmalWiederholen, 'nicht noch einmal nach dem Deployment');
    }

    /**
     * @return list<string>
     */
    private static function adressen(Originalanzeige $originalanzeige): array
    {
        return array_map(static fn (Adressfund $fund): string => $fund->adresse, $originalanzeige->adressen->funde);
    }

    /**
     * Speichert einen Abruf, wie ihn der Jobfinder vor #366 schrieb (Format 2, ohne Angaben zur Wiederholung).
     */
    private function alterAbruf(Anzeige $ba, Abrufergebnis $ergebnis, ?string $adresse = null): void
    {
        $funde = null === $adresse ? [] : [new Adressfund($adresse, Adresseinordnung::AndererZweck, 'Kontakt: '.$adresse, false, Fundort::Originalanzeige)];
        self::ablage()->speichern($ba, new Originalanzeige(self::LINK, new \DateTimeImmutable('2026-12-20 10:00:00'), $ergebnis, new Adressergebnis($funde, false)));
        $verschluesselung = new ApiKeyVerschluesselung(self::SCHLUESSEL);
        $daten = json_decode($verschluesselung->entschluesseln((string) $ba->getOriginalanzeige()), true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);
        $daten['format'] = 2;
        unset($daten['voruebergehend'], $daten['wiederholung'], $daten['vorherige'], $daten['erneut_gewuenscht'], $daten['erneut_am']);
        $ba->originalanzeigeAktualisieren($verschluesselung->verschluesseln(json_encode($daten, \JSON_THROW_ON_ERROR)));
    }

    public function testNichtWennDerAnzeigentextEineBewerbungsadresseNennt(): void
    {
        [$sichtung, $ba] = self::treffer('Bitte senden Sie Ihre Bewerbung an bewerbung@firma.example.', self::LINK);

        self::assertSame(Abrufausgang::AdresseImText, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame([], $this->seiten->urls);
        self::assertNull($ba->getOriginalanzeigeAbgerufenAm());
    }

    public function testOhneLinkOderNurMitGesperrtemLinkNichts(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1');
        self::assertSame(Abrufausgang::KeinLink, $this->abruf()->fuerTreffer($sichtung));

        [$sichtung] = self::treffer('Bewirb dich: https://www.stepstone.de/stellenangebote--4711.html', null);
        self::assertSame(Abrufausgang::KeinLink, $this->abruf()->fuerTreffer($sichtung));

        self::assertSame([], $this->seiten->urls);
        self::assertNull($ba->getOriginalanzeigeAbgerufenAm());
    }

    public function testLinkImAnzeigentext(): void
    {
        [$sichtung, $ba] = self::treffer('Alle Details unter '.self::LINK.'.', 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10000-1');

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame([self::ROBOTS, self::LINK], $this->seiten->urls);
        self::assertSame(self::LINK, self::ablage()->lesen($ba)?->link);
    }

    public function testRobotsTxtVerbietet(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::ROBOTS] = new AbgerufeneSeite("User-agent: *\nDisallow: /jobs/", 'text/plain', null);

        self::assertSame(Abrufausgang::RobotsVerboten, $this->abruf()->fuerTreffer($sichtung));

        self::assertSame([self::ROBOTS], $this->seiten->urls, 'die Seite selbst wird nicht angefragt');
        self::assertSame(Abrufergebnis::RobotsVerboten, self::ablage()->lesen($ba)?->ergebnis);
        self::assertNotNull($ba->getOriginalanzeigeAbgerufenAm(), 'auch das wird nicht wiederholt');
    }

    public function testRobotsTxtMitServerfehlerOderNichtErreichbarVerbietet(): void
    {
        foreach ([SeitenabrufFehlgeschlagen::httpStatus(503), SeitenabrufFehlgeschlagen::nichtErreichbar(), SeitenabrufFehlgeschlagen::keineWebseite('application/octet-stream')] as $fehler) {
            $this->seiten->urls = [];
            $this->seiten->proUrl[self::ROBOTS] = $fehler;
            [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK);

            self::assertSame(Abrufausgang::RobotsVerboten, $this->abruf()->fuerTreffer($sichtung), $fehler->getMessage());
            self::assertSame([self::ROBOTS], $this->seiten->urls);
        }
    }

    public function testDieRobotsTxtDesJobfindersGehtVor(): void
    {
        [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::ROBOTS] = new AbgerufeneSeite("User-agent: *\nAllow: /\n\nUser-agent: Jobfinder\nDisallow: /", 'text/plain', null);

        self::assertSame(Abrufausgang::RobotsVerboten, $this->abruf()->fuerTreffer($sichtung));
    }

    public function testWeiterleitungAufGesperrtenHostWirdNichtAbgerufen(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->weiterleitungen[self::LINK] = 'https://www.stepstone.de/stellenangebote--4711.html';
        $this->seiten->proUrl['https://www.stepstone.de/robots.txt'] = new AbgerufeneSeite('', 'text/plain', null);

        self::assertSame(Abrufausgang::Fehlgeschlagen, $this->abruf()->fuerTreffer($sichtung));

        self::assertSame([self::ROBOTS, self::LINK], $this->seiten->urls, 'weder StepStone noch seine robots.txt');
        self::assertSame(Abrufergebnis::Fehlgeschlagen, self::ablage()->lesen($ba)?->ergebnis);
    }

    public function testWeiterleitungBeachtetDieRobotsTxtDesZiels(): void
    {
        [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->weiterleitungen[self::LINK] = 'https://bewerber.portal.example/stelle/4711';
        $this->seiten->proUrl['https://bewerber.portal.example/robots.txt'] = new AbgerufeneSeite("User-agent: *\nDisallow: /", 'text/plain', null);

        self::assertSame(Abrufausgang::Fehlgeschlagen, $this->abruf()->fuerTreffer($sichtung));
        self::assertSame([self::ROBOTS, self::LINK, 'https://bewerber.portal.example/robots.txt'], $this->seiten->urls);
    }

    /**
     * Mangel 1 der zweiten Prüfung von PR #311: Auch die robots.txt folgt keiner Weiterleitung auf einen gesperrten Host.
     * Ohne lesbare robots.txt ist nichts erlaubt.
     */
    public function testWeiterleitungDerRobotsTxtAufGesperrtenHostWirdNichtAbgerufen(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->weiterleitungen[self::ROBOTS] = 'https://www.linkedin.com/robots.txt';
        $this->seiten->proUrl['https://www.linkedin.com/robots.txt'] = new AbgerufeneSeite('', 'text/plain', null);

        self::assertSame(Abrufausgang::RobotsVerboten, $this->abruf()->fuerTreffer($sichtung));

        self::assertSame([self::ROBOTS], $this->seiten->urls, 'weder LinkedIn noch die Seite selbst');
        self::assertSame(Abrufergebnis::RobotsVerboten, self::ablage()->lesen($ba)?->ergebnis);
    }

    /**
     * Mangel 1 der zweiten Prüfung von PR #311: Jedes Ziel einer Weiterleitung der robots.txt wird gedrosselt.
     */
    public function testWeiterleitungDerRobotsTxtIstGedrosselt(): void
    {
        [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $ziel = 'https://robots.andere.example/robots.txt';
        $this->seiten->weiterleitungen[self::ROBOTS] = $ziel;
        $this->seiten->proUrl[$ziel] = new AbgerufeneSeite("User-agent: *\nAllow: /", 'text/plain', null);
        $start = (float) $this->uhr->now()->format('U.u');

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        self::assertSame([self::ROBOTS, $ziel, self::LINK], $this->seiten->urls);
        // robots.txt, ihr Ziel, Seite: je eine Sekunde Abstand
        self::assertEqualsWithDelta(2.0, (float) $this->uhr->now()->format('U.u') - $start, 0.001);
    }

    /**
     * #365, Regel 4 (K7): Führt der Link der Anzeige zu einem Jobportal der gepflegten Liste, zählen Adressen der Domain
     * des Portals nie, Adressen der Firma dort weiter; die Zeile nennt das Portal statt der Originalanzeige der Firma.
     */
    public function testAnzeigeAufEinemJobportal(): void
    {
        $link = 'https://www.get-in-it.de/jobsuche/p123456';
        $this->seiten->proUrl['https://www.get-in-it.de/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->seiten->proUrl[$link] = new AbgerufeneSeite('<html><body><h1>PHP-Entwickler</h1>'
            .'<p>Bitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example. Fragen zum Portal: beispiel-hilfe@get-in-it.de</p>'
            .'<p>Bitte senden Sie Ihre Bewerbung an beispiel-service@get-in-it.de.</p></body></html>', 'text/html', 'utf-8');
        $this->wahl->auswahl = Adressauswahl::gewaehlt('beispiel-service@get-in-it.de', 'Steht im Satz zur Bewerbung.');
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', $link);

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        [, $gelesen] = $this->wahl->aufrufe[0];
        self::assertSame(['jobs@muster-gmbh.example'], array_map(static fn (Adressfund $fund): string => $fund->adresse, $gelesen->adressen->funde), 'die KI sieht Adressen des Portals gar nicht');
        $originalanzeige = self::ablage()->lesen($ba);
        self::assertNotNull($originalanzeige);
        self::assertSame('get-in-it.de', $originalanzeige->jobportal());
        self::assertSame('Anzeige auf get-in-it.de', $originalanzeige->bezeichnung());
        self::assertSame(['jobs@muster-gmbh.example'], array_map(static fn (Adressfund $fund): string => $fund->adresse, $originalanzeige->adressen->funde));
        // Mängelliste 2 zu PR #374: auch nicht in Zeile und Umgebung der Adresse der Firma, weder gespeichert noch für die KI
        foreach ([$gelesen->adressen->funde[0], $originalanzeige->adressen->funde[0]] as $fund) {
            $text = implode("\n", [$fund->fundstelle, $fund->ueberschrift, $fund->davor, $fund->danach]);
            self::assertStringNotContainsString('get-in-it.de', $text);
            self::assertStringContainsString('jobs@muster-gmbh.example', $fund->fundstelle);
            self::assertStringContainsString(Adressergebnis::ENTFERNT, $fund->fundstelle);
            self::assertStringContainsString(Adressergebnis::ENTFERNT, $fund->danach);
        }
        self::assertNull($originalanzeige->wirksameAdressen()->bewerbungsadresse(), 'die KI wählte eine Adresse des Portals: verworfen');

        $this->wahl->auswahl = Adressauswahl::gewaehlt('jobs@muster-gmbh.example', 'Steht im Satz zur Bewerbung.');
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', $link);
        $this->abruf()->fuerTreffer($sichtung);
        self::assertSame('jobs@muster-gmbh.example', self::ablage()->lesen($ba)?->wirksameAdressen()->bewerbungsadresse()?->adresse);
    }

    /** Eine Originalanzeige der Firma heißt weiter so; persy.jobs steht auf der Liste der Jobportale. */
    public function testBezeichnungDerOriginalanzeige(): void
    {
        $am = new \DateTimeImmutable('2026-12-29');
        $leer = new Adressergebnis([], false);
        self::assertSame('Originalanzeige der Firma', (new Originalanzeige(self::LINK, $am, Abrufergebnis::Gelesen, $leer))->bezeichnung());
        self::assertNull((new Originalanzeige(self::LINK, $am, Abrufergebnis::Gelesen, $leer))->jobportal());
        self::assertSame('Anzeige auf persy.jobs', (new Originalanzeige('https://app.persy.jobs/stelle/1', $am, Abrufergebnis::Gelesen, $leer))->bezeichnung());
        // Eine alte Originalanzeige mit einer Adresse des Portals: zählt auch beim Lesen nicht
        $alt = new Originalanzeige('https://www.get-in-it.de/jobsuche/p1', $am, Abrufergebnis::Gelesen, new Adressergebnis([new Adressfund('beispiel-service@get-in-it.de', Adresseinordnung::ZumBewerben, 'Bewerbung an beispiel-service@get-in-it.de', false, Fundort::Originalanzeige)], false));
        self::assertNull($alt->wirksameAdressen()->bewerbungsadresse());
    }

    public function testFormularErgibtDenBewerbungslink(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<h1>PHP-Entwickler</h1><form method="post"><input name="vorname"><input name="nachname"><input type="email" name="email"><input type="file" name="cv"></form>', 'text/html', 'utf-8');

        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($sichtung));

        $adressen = self::ablage()->lesen($ba)?->adressen;
        self::assertSame(self::LINK, $adressen?->bewerbungslink);
        self::assertSame(Adressstand::Keine, $adressen->stand());
    }

    public function testGleicheRegelnWieImText(): void
    {
        [$sichtung, $ba] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<h1>Impressum</h1><p>Amtsgericht Musterstadt</p><p>info@firma.example</p><p>Fragen zur Stelle richten Sie an fragen@firma.example.</p><p>Bewerbungen ausschließlich über unser Bewerberportal.</p>', 'text/html', 'utf-8');

        $this->abruf()->fuerTreffer($sichtung);

        $adressen = self::ablage()->lesen($ba)?->adressen;
        self::assertNotNull($adressen);
        $imText = (new Bewerbungsadresssuche())->imText((new AbgerufeneSeite((string) $this->seiten->proUrl[self::LINK]->inhalt, 'text/html', 'utf-8'))->text())->ausOriginalanzeige(null);
        // Verglichen werden die Regeln; Überschrift und Umgebung bleiben seit #364 zusätzlich gespeichert
        $regeln = static fn (Adressergebnis $ergebnis): array => [
            array_map(static fn (Adressfund $fund): array => [$fund->adresse, $fund->einordnung, $fund->fundstelle, $fund->freemail, $fund->fundort], $ergebnis->funde),
            $ergebnis->portalVerlangt,
            $ergebnis->bewerbungslink,
        ];
        self::assertEquals($regeln($imText), $regeln($adressen));
        self::assertSame(Adressstand::PortalVerlangt, $adressen->stand());
    }

    public function testGedrosselt(): void
    {
        $zweiterLink = 'https://karriere.firma.example/jobs/4712';
        $andererHost = 'https://jobs.andere.example/stelle/1';
        $this->seiten->proUrl[$zweiterLink] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
        $this->seiten->proUrl[$andererHost] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
        $this->seiten->proUrl['https://jobs.andere.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $abruf = $this->abruf();
        $start = (float) $this->uhr->now()->format('U.u');

        $abruf->fuerTreffer(self::treffer('Text', self::LINK)[0]);
        $nachErstem = (float) $this->uhr->now()->format('U.u');
        $abruf->fuerTreffer(self::treffer('Text', $zweiterLink)[0]);
        $nachZweitem = (float) $this->uhr->now()->format('U.u');
        $abruf->fuerTreffer(self::treffer('Text', $andererHost)[0]);
        $nachDrittem = (float) $this->uhr->now()->format('U.u');

        // robots.txt und Seite: eine Sekunde Abstand
        self::assertEqualsWithDelta(1.0, $nachErstem - $start, 0.001);
        // dieselbe robots.txt nur einmal; an denselben Host frühestens 10 s nach der letzten Originalanzeige
        self::assertSame([self::ROBOTS, self::LINK, $zweiterLink, 'https://jobs.andere.example/robots.txt', $andererHost], $this->seiten->urls);
        self::assertEqualsWithDelta(10.0, $nachZweitem - $nachErstem, 0.001);
        // anderer Host: nur der Abstand von einer Sekunde je Anfrage (robots.txt, Seite)
        self::assertEqualsWithDelta(2.0, $nachDrittem - $nachZweitem, 0.001);
    }

    /**
     * Mangel 4 der Prüfung von PR #311: Auch jedes Ziel einer Weiterleitung wird gedrosselt, samt seiner robots.txt.
     */
    public function testWeiterleitungenSindGedrosselt(): void
    {
        $portal = 'https://bewerber.portal.example/stelle/4711';
        $this->seiten->weiterleitungen[self::LINK] = $portal;
        $this->seiten->proUrl['https://bewerber.portal.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->seiten->proUrl[$portal] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
        $this->seiten->proUrl['https://bewerber.portal.example/stelle/4712'] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
        $abruf = $this->abruf();
        $start = (float) $this->uhr->now()->format('U.u');

        self::assertSame(Abrufausgang::Gelesen, $abruf->fuerTreffer(self::treffer('Text', self::LINK)[0]));
        $nachErstem = (float) $this->uhr->now()->format('U.u');

        // robots.txt, Link, robots.txt des Ziels, Ziel: je eine Sekunde Abstand
        self::assertSame([self::ROBOTS, self::LINK, 'https://bewerber.portal.example/robots.txt', $portal], $this->seiten->urls);
        self::assertEqualsWithDelta(3.0, $nachErstem - $start, 0.001);

        // Der nächste Abruf direkt auf das Portal wartet die 10 s je Host ab dem Ziel der Weiterleitung ab.
        $abruf->fuerTreffer(self::treffer('Text', 'https://bewerber.portal.example/stelle/4712')[0]);
        self::assertEqualsWithDelta(10.0, (float) $this->uhr->now()->format('U.u') - $nachErstem, 0.001);

        // Eine Weiterleitung auf denselben Host zählt wie jede Anfrage an ihn.
        $this->seiten->urls = [];
        $this->seiten->weiterleitungen['https://karriere.firma.example/jobs/4713'] = 'https://karriere.firma.example/jobs/4713/';
        $this->seiten->proUrl['https://karriere.firma.example/jobs/4713/'] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
        $vorher = (float) $this->uhr->now()->format('U.u');
        $abruf->fuerTreffer(self::treffer('Text', 'https://karriere.firma.example/jobs/4713')[0]);
        self::assertSame(['https://karriere.firma.example/jobs/4713', 'https://karriere.firma.example/jobs/4713/'], $this->seiten->urls);
        // Der Link nach 1 s Abstand insgesamt (die letzte Anfrage an diesen Host ist lange her), sein Ziel 10 s danach.
        self::assertEqualsWithDelta(11.0, (float) $this->uhr->now()->format('U.u') - $vorher, 0.001);
    }

    public function testOhneServerSchluesselWirdNichtsAbgerufen(): void
    {
        [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK);
        $verschluesselung = new ApiKeyVerschluesselung('');

        self::assertSame(Abrufausgang::OhneSchluessel, $this->abruf($verschluesselung)->fuerTreffer($sichtung));
        self::assertSame([], $this->seiten->urls);
    }

    public function testNurAusAnzeigenDieDerJobsuchendeSehenDarf(): void
    {
        $anna = self::jobsuchender('anna@example.org');
        $ben = self::jobsuchender('ben@example.org');
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29'));
        $manuell = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-ben', new \DateTimeImmutable('2026-12-29'), $ben);
        $manuell->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', 'Text');
        $manuell->setUrl(self::LINK);
        $annasTreffer = new Sichtung($anna, $stelle, new \DateTimeImmutable('2026-12-29'));
        $annasTreffer->manuellAufnehmen(new \DateTimeImmutable('2026-12-29'));
        $bensTreffer = new Sichtung($ben, $stelle, new \DateTimeImmutable('2026-12-29'));
        $bensTreffer->manuellAufnehmen(new \DateTimeImmutable('2026-12-29'));

        self::assertSame(Abrufausgang::KeinLink, $this->abruf()->fuerTreffer($annasTreffer));
        self::assertSame([], $this->seiten->urls);
        self::assertSame(Abrufausgang::Gelesen, $this->abruf()->fuerTreffer($bensTreffer));
        self::assertNotNull($manuell->getOriginalanzeigeAbgerufenAm());
    }

    public function testImLogStehtVomLinkNurDerHost(): void
    {
        [$sichtung] = self::treffer('Wir freuen uns auf dich.', self::LINK.'?token=geheim');
        $this->seiten->proUrl[self::LINK.'?token=geheim'] = SeitenabrufFehlgeschlagen::nichtErreichbar();

        $this->abruf()->fuerTreffer($sichtung);

        self::assertCount(1, $this->log);
        foreach ($this->log as [$meldung, $kontext]) {
            $alles = $meldung.json_encode($kontext);
            self::assertStringNotContainsString('jobs/4711', $alles);
            self::assertStringNotContainsString('geheim', $alles);
        }
        self::assertSame('karriere.firma.example', ($this->log[0] ?? self::fail())[1]['host']);
    }

    private function abruf(?ApiKeyVerschluesselung $verschluesselung = null): Originalanzeigenabruf
    {
        $verschluesselung ??= new ApiKeyVerschluesselung(self::SCHLUESSEL);
        $drossel = new Hostdrossel($this->uhr);
        $logger = new class($this->log) extends AbstractLogger {
            /** @param \ArrayObject<int, array{string, array<mixed>}> $log */
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->log->append([(string) $message, $context]);
            }
        };

        return new Originalanzeigenabruf(
            $this->seiten,
            new RobotsPruefung($this->seiten, $drossel),
            $drossel,
            new Bewerbungsadresssuche(),
            new Bewerbungsadressenablage(new Bewerbungsadresssuche(), $verschluesselung),
            new Originalanzeigenablage($verschluesselung),
            $this->wahl,
            new Textlesungen(new TextwahlAttrappe(), self::textlesungsablage(), new OffeneAdressauswahlen(self::createStub(EntityManagerInterface::class), new Originalanzeigenablage($verschluesselung), self::createStub(BewertungRepository::class), self::textlesungsablage()), new Bewerbungsadressenablage(new Bewerbungsadresssuche(), $verschluesselung), new AnsprechpartnerAusAnzeige(self::createStub(AnsprechpartnerRepository::class), $verschluesselung, self::createStub(EntityManagerInterface::class), $this->uhr), new NullLogger()),
            $this->uhr,
            $logger,
        );
    }

    /**
     * @return list<string>
     */
    private function abgerufen(): array
    {
        return $this->seiten->urls;
    }

    private static function bewerbungsadressen(): Bewerbungsadressen
    {
        $verschluesselung = new ApiKeyVerschluesselung(self::SCHLUESSEL);

        return new Bewerbungsadressen(
            new Bewerbungsadressenablage(new Bewerbungsadresssuche(), $verschluesselung),
            new Originalanzeigenablage($verschluesselung),
            self::textlesungsablage(),
            $verschluesselung,
            self::createStub(EntityManagerInterface::class),
            new MockClock('2026-12-29 10:00:00'),
            self::createStub(BewertungRepository::class),
        );
    }

    private static function textlesungsablage(): Textlesungsablage
    {
        $verschluesselung = new ApiKeyVerschluesselung(self::SCHLUESSEL);

        return new Textlesungsablage($verschluesselung, new Bewerbungsadressenablage(new Bewerbungsadresssuche(), $verschluesselung));
    }

    private static function ablage(): Originalanzeigenablage
    {
        return new Originalanzeigenablage(new ApiKeyVerschluesselung(self::SCHLUESSEL));
    }

    /**
     * @return array{Sichtung, Anzeige}
     */
    private static function treffer(string $text, ?string $url): array
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-29'));
        $stelle->setBeschreibung($text, new \DateTimeImmutable('2026-12-29'));
        $ba = new Anzeige($stelle, 'ba', '10000-1', new \DateTimeImmutable('2026-12-29'));
        $ba->setUrl($url);
        $ba->setRohdaten(['suche' => [], 'details' => ['stellenangebotsBeschreibung' => $text]]);
        $sichtung = new Sichtung(self::jobsuchender('anna@example.org'), $stelle, new \DateTimeImmutable('2026-12-29'));
        $sichtung->manuellAufnehmen(new \DateTimeImmutable('2026-12-29'));

        return [$sichtung, $ba];
    }

    private static function jobsuchender(string $email): Jobsuchender
    {
        $jobsuchender = new Jobsuchender($email, new \DateTimeImmutable('2026-12-01'));
        $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-01'));

        return $jobsuchender;
    }
}

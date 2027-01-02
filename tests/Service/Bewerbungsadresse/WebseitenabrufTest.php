<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Hostdrossel;
use App\Service\Bewerbungsadresse\RobotsPruefung;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitenabruf;
use App\Service\Bewerbungsadresse\Webseitenstand;
use App\Service\Bewerbungsadresse\Webseitensuche;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\SeitenabrufAttrappe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Abruf der Webseite der Firma (#327, Konzept § 4.12), ohne Netz: die Links der Suche, höchstens 3 weitere Seiten
 * derselben Domain (seit #364, zuerst die Seite der Stelle), robots.txt und gesperrte Hosts wie bei der Originalanzeige, keine Adresse ohne Firmennamen (F4).
 */
final class WebseitenabrufTest extends TestCase
{
    private const string START = 'https://www.muster-gmbh.example/';

    private SeitenabrufAttrappe $seiten;
    private MockClock $uhr;

    protected function setUp(): void
    {
        $this->uhr = new MockClock('2026-12-31 10:00:00');
        $this->seiten = new SeitenabrufAttrappe();
        $this->seiten->fehler = SeitenabrufFehlgeschlagen::httpStatus(404);
        foreach (['https://www.muster-gmbh.example/robots.txt', 'https://muster-gmbh.example/robots.txt'] as $robots) {
            $this->seiten->proUrl[$robots] = SeitenabrufFehlgeschlagen::httpStatus(404);
        }
    }

    public function testRuftDieLinksUndHoechstensDreiWeitereSeitenDerselbenDomainAb(): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Muster GmbH.</p><a href="/karriere">Karriere</a> <a href="/kontakt">Kontakt</a> <a href="/jobs">Jobs</a> <a href="https://andere.example/karriere">Karriere woanders</a> <a href="https://www.stepstone.de/cmp/muster/jobs">Jobs</a>');
        $this->seite(self::START.'karriere', '<p>Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p>');
        $this->seite(self::START.'kontakt', '<h2>Impressum</h2><p>Muster GmbH, Handelsregister HRB 1, info@muster-gmbh.example</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertSame(Webseitenstand::Abgerufen, $suche->stand);
        // #364: höchstens 3 weitere, nur derselben Domain; Kontakt und Jobs vor der Karriereseite selbst
        self::assertSame([self::START, self::START.'kontakt', self::START.'jobs', self::START.'karriere'], array_map(static fn (Webseite $seite): string => $seite->url, $suche->seiten));
        self::assertNotContains('https://andere.example/karriere', $this->seiten->urls);
        self::assertNotContains('https://www.stepstone.de/cmp/muster/jobs', $this->seiten->urls);
        self::assertTrue($suche->firmaGenannt());
        $funde = [];
        foreach ($suche->adressen->funde as $fund) {
            $funde[$fund->adresse] = [$fund->einordnung, $fund->fundort, $suche->fundseiten[$fund->adresse] ?? null];
        }
        self::assertSame([
            'info@muster-gmbh.example' => [Adresseinordnung::AndererZweck, Fundort::Webseite, self::START.'kontakt'],
            'bewerbung@muster-gmbh.example' => [Adresseinordnung::ZumBewerben, Fundort::Webseite, self::START.'karriere'],
        ], $funde);
        self::assertEquals($this->uhr->now(), $suche->abgerufenAm, 'Zeitpunkt nach dem Abruf (die Drossel lässt die Uhr laufen)');
    }

    /**
     * #364, Regel 1 und 2: Auf einer Übersicht mit mehreren Stellen ruft der Jobfinder die Seite der passenden Stelle ab,
     * nicht die einer anderen und nicht „Unser Paket für Mitarbeitende“; die dritte weitere Seite reicht dafür, auch wenn
     * die Übersicht erst als zweite weitere drankommt.
     */
    public function testAufEinerUebersichtDieSeiteDerPassendenStelle(): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Muster GmbH.</p><nav><a href="/karriere">Karriere</a> <a href="/kontakt">Kontakt</a> <a href="/produkte">Produkte</a></nav>');
        $this->seite(self::START.'kontakt', '<h1>Kontakt</h1><p>Muster GmbH, Musterweg 1, 00000 Musterstadt</p>');
        $this->seite(self::START.'karriere', '<h1>Karriere bei der Muster GmbH</h1><ul>'
            .'<li><a href="/karriere/benefits">Unser Paket für Mitarbeitende</a></li>'
            .'<li><a href="/karriere/stellen/lagerist">Lagerist (m/w/d)</a></li>'
            .'<li><a href="/karriere/stellen/buchhalter-kreditoren">Buchhalter Kreditoren (m/w/d)</a></li>'
            .'<li><a href="/karriere/stellen/werkstudent-marketing">Werkstudent Marketing (m/w/d)</a></li></ul>');
        $this->seite(self::START.'karriere/stellen/buchhalter-kreditoren', '<h1>Buchhalter Kreditoren (m/w/d)</h1><p>Muster GmbH</p>'
            .'<form><button>Jetzt online bewerben</button></form><p>Fragen zur Bewerbung? jobs@muster-gmbh.example</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH', [], 'Buchhalter Kreditoren (m/w/d)');

        self::assertSame(
            [self::START, self::START.'kontakt', self::START.'karriere', self::START.'karriere/stellen/buchhalter-kreditoren'],
            array_map(static fn (Webseite $seite): string => $seite->url, $suche->seiten),
        );
        foreach (['karriere/benefits', 'karriere/stellen/lagerist', 'karriere/stellen/werkstudent-marketing', 'produkte'] as $nicht) {
            self::assertNotContains(self::START.$nicht, $this->seiten->urls);
        }
        self::assertSame(['jobs@muster-gmbh.example'], array_map(static fn ($fund): string => $fund->adresse, $suche->adressen->funde));
        self::assertSame(self::START.'karriere/stellen/buchhalter-kreditoren', $suche->fundseiten['jobs@muster-gmbh.example']);
        self::assertSame(Adresseinordnung::Unklar, $suche->adressen->funde[0]->einordnung, 'K5: die KI darf sie wählen');
    }

    /**
     * #364, Abnahmekriterium 1: Ist die Übersicht selbst ein Link der Suche, bleiben Plätze frei; trotzdem ruft der
     * Jobfinder weder „Unser Paket für Mitarbeitende“ noch die Unterseite „Arbeiten bei uns“ innerhalb der Karriere
     * (gezielt ausgeschlossen wie Benefits) noch die Seite einer anderen Stelle ab.
     */
    public function testUebersichtAlsLinkDerSucheMitFreienPlaetzen(): void
    {
        $this->seite(self::START.'karriere', '<h1>Karriere bei der Muster GmbH</h1><ul>'
            .'<li><a href="/karriere/benefits">Unser Paket für Mitarbeitende</a></li>'
            .'<li><a href="/karriere/arbeiten-bei-uns">Arbeiten bei uns</a></li>'
            .'<li><a href="/karriere/stellen/lagerist">Lagerist (m/w/d)</a></li>'
            .'<li><a href="/karriere/stellen/buchhalter-kreditoren">Buchhalter Kreditoren (m/w/d)</a></li>'
            .'<li><a href="/karriere/stellen/werkstudent-marketing">Werkstudent Marketing (m/w/d)</a></li></ul>');
        $this->seite(self::START.'karriere/stellen/buchhalter-kreditoren', '<h1>Buchhalter Kreditoren (m/w/d)</h1><p>Muster GmbH</p>'
            .'<p>Fragen zur Bewerbung? jobs@muster-gmbh.example</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START.'karriere'], true), 'Muster GmbH', [], 'Buchhalter Kreditoren (m/w/d)');

        self::assertSame(
            [self::START.'karriere', self::START.'karriere/stellen/buchhalter-kreditoren'],
            array_map(static fn (Webseite $seite): string => $seite->url, $suche->seiten),
            'zwei der drei weiteren Plätze bleiben frei',
        );
        foreach (['karriere/benefits', 'karriere/arbeiten-bei-uns', 'karriere/stellen/lagerist', 'karriere/stellen/werkstudent-marketing'] as $nicht) {
            self::assertNotContains(self::START.$nicht, $this->seiten->urls);
        }
    }

    /**
     * #364, Regel 1 und 2: Verlinkt die Startseite die Übersicht als „Arbeiten bei uns“, kommt sie dran und danach die
     * Seite der Stelle; übrige Karriereseiten („Unser Team“) nehmen zuletzt einen freien Platz, „Unser Paket für
     * Mitarbeitende“ nie.
     */
    public function testUebersichtAlsArbeitenBeiUnsUndUebrigeKarriereseitenZuletzt(): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Muster GmbH.</p><nav><a href="/arbeiten-bei-uns">Arbeiten bei uns</a> <a href="/produkte">Produkte</a></nav>');
        $this->seite(self::START.'arbeiten-bei-uns', '<h1>Arbeiten bei der Muster GmbH</h1><ul>'
            .'<li><a href="/arbeiten-bei-uns/team">Unser Team</a></li>'
            .'<li><a href="/arbeiten-bei-uns/benefits">Unser Paket für Mitarbeitende</a></li>'
            .'<li><a href="/arbeiten-bei-uns/stellen/lagerist">Lagerist (m/w/d)</a></li>'
            .'<li><a href="/arbeiten-bei-uns/stellen/buchhalter-kreditoren">Buchhalter Kreditoren (m/w/d)</a></li></ul>');
        $this->seite(self::START.'arbeiten-bei-uns/stellen/buchhalter-kreditoren', '<h1>Buchhalter Kreditoren (m/w/d)</h1><p>Muster GmbH</p>'
            .'<p>Fragen zur Bewerbung? jobs@muster-gmbh.example</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH', [], 'Buchhalter Kreditoren (m/w/d)');

        self::assertSame(
            [self::START, self::START.'arbeiten-bei-uns', self::START.'arbeiten-bei-uns/stellen/buchhalter-kreditoren', self::START.'arbeiten-bei-uns/team'],
            array_map(static fn (Webseite $seite): string => $seite->url, $suche->seiten),
        );
        foreach (['arbeiten-bei-uns/benefits', 'arbeiten-bei-uns/stellen/lagerist', 'produkte'] as $nicht) {
            self::assertNotContains(self::START.$nicht, $this->seiten->urls);
        }
        self::assertSame(self::START.'arbeiten-bei-uns/stellen/buchhalter-kreditoren', $suche->fundseiten['jobs@muster-gmbh.example'] ?? null);
    }

    /**
     * #364, Regel 2: höchstens 3 Links der Suche und 3 weitere Seiten, also höchstens 6 Seiten je Suche, gedrosselt und
     * nur mit Erlaubnis der robots.txt; eine verbotene weitere Seite wird nicht abgerufen und zählt nicht mit.
     */
    public function testHoechstensSechsSeitenJeSucheMitDrosselUndRobotsTxt(): void
    {
        $this->seiten->proUrl['https://www.muster-gmbh.example/robots.txt'] = new AbgerufeneSeite("User-agent: *\nDisallow: /intern", 'text/plain', 'utf-8');
        $links = '<a href="/intern/bewerbung">Bewerbung intern</a> <a href="/kontakt">Kontakt</a> <a href="/jobs">Jobs</a>'
            .' <a href="/bewerbung">Bewerbung</a> <a href="/stellenangebote">Stellenangebote</a> <a href="/karriere">Karriere</a>';
        foreach (['', 'a', 'b', 'kontakt', 'jobs', 'bewerbung', 'stellenangebote', 'karriere'] as $pfad) {
            $this->seite(self::START.$pfad, '<p>Muster GmbH</p>'.$links);
        }
        $start = (float) $this->uhr->now()->format('U.u');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START, self::START.'a', self::START.'b', 'https://c.example/'], true), 'Muster GmbH', [], 'Buchhalter');

        $abgerufen = array_values(array_filter($this->seiten->urls, static fn (string $url): bool => !str_ends_with($url, '/robots.txt')));
        self::assertSame([self::START, self::START.'a', self::START.'b', self::START.'kontakt', self::START.'jobs', self::START.'bewerbung'], $abgerufen);
        self::assertCount(6, $suche->seiten);
        self::assertNotContains(self::START.'intern/bewerbung', $this->seiten->urls, 'robots.txt');
        self::assertNotContains('https://c.example/', $this->seiten->urls, 'höchstens 3 Links der Suche');
        // robots.txt sofort, die erste Seite 1 s danach, jede weitere Seite desselben Hosts 10 s nach der vorigen
        self::assertEqualsWithDelta(51.0, (float) $this->uhr->now()->format('U.u') - $start, 0.001);
    }

    public function testHoechstensDreiLinksUndNieJobportale(): void
    {
        $links = ['https://www.stepstone.de/cmp/muster', 'https://jobs.ams.at/1', 'https://a.example/', 'https://b.example/', 'https://c.example/', 'https://d.example/'];
        foreach (['a', 'b', 'c', 'd'] as $host) {
            $this->seiten->proUrl['https://'.$host.'.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
            $this->seite('https://'.$host.'.example/', '<p>Muster GmbH</p>');
        }

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), $links, true), 'Muster GmbH');

        self::assertSame(['https://a.example/', 'https://b.example/', 'https://c.example/'], array_map(static fn (Webseite $seite): string => $seite->url, $suche->seiten));
        foreach ($this->seiten->urls as $url) {
            self::assertStringNotContainsString('stepstone', $url);
            self::assertStringNotContainsString('ams.at', $url);
        }
    }

    public function testOhneFirmennamenAufDenSeitenKeineAdresse(): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Mustermann AG. Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertFalse($suche->firmaGenannt());
        self::assertSame([], $suche->adressen->funde, 'F4: ohne Firmennamen keine Adresse von dort');
        self::assertCount(1, $suche->seiten);
    }

    /**
     * Mangel 6 der Prüfung von PR #338 (F4): Der Firmenname wird je Domain geprüft. Adressen einer Domain, deren Seiten
     * den Namen nie nennen, zählen nicht, auch wenn eine Seite einer anderen Domain ihn nennt; Kontakt- und
     * Impressumsseiten derselben Domain zählen mit.
     */
    public function testFirmennameZaehltNurFuerSeitenDerselbenDomain(): void
    {
        $fremd = 'https://fremd.example/';
        $this->seiten->proUrl['https://fremd.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->seite(self::START, '<p>Willkommen bei der Muster GmbH.</p><a href="/kontakt">Kontakt</a>');
        $this->seite(self::START.'kontakt', '<p>Bewerbungen bitte an jobs@muster-gmbh.example senden.</p>');
        $this->seite($fremd, '<p>Bewerbungen bitte an bewerbung@fremd.example senden.</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START, $fremd], true), 'Muster GmbH');

        self::assertTrue($suche->firmaGenannt());
        self::assertSame(['jobs@muster-gmbh.example'], array_map(static fn ($fund): string => $fund->adresse, $suche->adressen->funde), 'nur Adressen der Domain, die den Firmennamen nennt');
        self::assertArrayNotHasKey('bewerbung@fremd.example', $suche->fundseiten);
    }

    /**
     * Mangel 2 der Prüfung von PR #338: Der Abruf der Webseite ist gedrosselt wie bei der Originalanzeige (eine Anfrage
     * pro Sekunde, an denselben Host eine Seite alle 10 Sekunden).
     */
    public function testGedrosselt(): void
    {
        $this->seite(self::START, '<p>Muster GmbH</p><a href="/karriere">Karriere</a> <a href="/kontakt">Kontakt</a>');
        $this->seite(self::START.'karriere', '<p>Muster GmbH</p>');
        $this->seite(self::START.'kontakt', '<p>Muster GmbH</p>');
        $start = (float) $this->uhr->now()->format('U.u');

        $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertSame(['https://www.muster-gmbh.example/robots.txt', self::START, self::START.'kontakt', self::START.'karriere'], $this->seiten->urls);
        // robots.txt sofort, die Startseite 1 s danach, jede weitere Seite desselben Hosts 10 s nach der vorigen
        self::assertEqualsWithDelta(21.0, (float) $this->uhr->now()->format('U.u') - $start, 0.001);
    }

    public function testRobotsTxtUndWeiterleitungAufEinJobportal(): void
    {
        $this->seiten->proUrl['https://www.muster-gmbh.example/robots.txt'] = new AbgerufeneSeite("User-agent: *\nDisallow: /", 'text/plain', 'utf-8');
        $this->seiten->proUrl['https://umzug.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->seiten->weiterleitungen['https://umzug.example/'] = 'https://www.stepstone.de/cmp/muster';

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START, 'https://umzug.example/'], true), 'Muster GmbH');

        self::assertSame([Abrufergebnis::RobotsVerboten, Abrufergebnis::Fehlgeschlagen], array_map(static fn (Webseite $seite): Abrufergebnis => $seite->ergebnis, $suche->seiten));
        self::assertNotContains(self::START, $this->seiten->urls, 'nur die robots.txt');
        self::assertNotContains('https://www.stepstone.de/cmp/muster', $this->seiten->urls, 'nie als Ziel einer Weiterleitung');
    }

    /**
     * #363: Die Seite wird vollständig gelesen. Die Adresse hinter einem mailto-Link, im Fuß, hinter dem Spamschutz von
     * Cloudflare und ohne den versteckten Teil wird gefunden und eingeordnet wie im gleichen Satz ohne Link oder Schutz.
     */
    public function testLiestDieGanzeSeiteMitLinkzielenUndSpamschutz(): void
    {
        $this->seite(self::START, '<h1>Willkommen bei der Muster GmbH</h1><p>Bitte senden Sie Ihre Bewerbung <a href="mailto:karriere@muster-gmbh.example?subject=Bewerbung">per E-Mail</a>.</p>'
            .'<footer><p>Bitte senden Sie Ihre Bewerbung an jobs@<span style="display:none">null</span>muster-gmbh.example.</p>'
            .'<p>Bewerben Sie sich auch gern an <span data-cfemail="'.self::cloudflare('personal@muster-gmbh.example').'">[email&#160;protected]</span>.</p>'
            .'<p><a href="mailto:datenschutz@muster-gmbh.example">Datenschutz</a> · <a href="mailto:?body=https%3A%2F%2Fwww.muster-gmbh.example%2F">Seite teilen</a></p></footer>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        $funde = [];
        foreach ($suche->adressen->funde as $fund) {
            $funde[$fund->adresse] = [$fund->einordnung, $fund->fundstelle];
        }
        self::assertSame([
            'karriere@muster-gmbh.example' => [Adresseinordnung::ZumBewerben, 'Bitte senden Sie Ihre Bewerbung per E-Mail an karriere@muster-gmbh.example.'],
            'jobs@muster-gmbh.example' => [Adresseinordnung::ZumBewerben, 'Bitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.'],
            'personal@muster-gmbh.example' => [Adresseinordnung::ZumBewerben, 'Bewerben Sie sich auch gern an personal@muster-gmbh.example.'],
            'datenschutz@muster-gmbh.example' => [Adresseinordnung::AndererZweck, 'Datenschutz an datenschutz@muster-gmbh.example'],
        ], $funde, 'der Link zum Teilen steht für sich (Mängelliste PR #367)');
        self::assertArrayNotHasKey('jobs@nullmuster-gmbh.example', $funde, 'die falsche Adresse aus dem versteckten Teil entsteht nicht');
    }

    /**
     * Mängelliste PR #367 (4. Prüfung): aria-hidden bleibt draußen wie im Seitentext, info@ hinter einem mailto-Link wird
     * eingeordnet wie im gleichen Satz ohne Link, und ein alleinstehender Portal-Link löst „Portal verlangt“ aus.
     */
    public function testAriaHiddenInfoHinterMailtoUndPortalLink(): void
    {
        $this->seite(self::START, '<h1>Willkommen bei der Muster GmbH</h1><p>Bewerbungen bitte <a href="mailto:info@muster-gmbh.example">per Mail</a>.</p>'
            .'<p>Oder an jobs@<span aria-hidden="true">null</span>muster-gmbh.example.</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        $funde = array_map(static fn ($fund): string => $fund->adresse, $suche->adressen->funde);
        self::assertSame(['info@muster-gmbh.example', 'jobs@muster-gmbh.example'], $funde, 'keine falsche Adresse aus dem Teil mit aria-hidden');
        self::assertSame(Adresseinordnung::ZumBewerben, $suche->adressen->funde[0]->einordnung, 'info@ wie in „Bewerbungen bitte per Mail an info@…“');
        self::assertFalse($suche->adressen->portalVerlangt);

        $this->seite(self::START, '<h1>Willkommen bei der Muster GmbH</h1><p>Bitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.</p>'
            .'<a class="knopf" href="/portal">Bewerbung ausschließlich über unser Online-Portal</a>');

        $mitPortal = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertTrue($mitPortal->adressen->portalVerlangt);
        self::assertNull($mitPortal->adressen->bewerbungsadresse());
    }

    /**
     * #363, Regel 5: Der Firmenname zählt auch im Fuß und im Seitentitel (auch neben einer h1).
     */
    public function testFirmennameImFussOderImSeitentitel(): void
    {
        $fuss = 'https://fuss.example/';
        $titel = 'https://titel.example/';
        foreach ([$fuss, $titel] as $start) {
            $this->seiten->proUrl[$start.'robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        }
        $this->seite($fuss, '<h1>Karriere</h1><p>Bewerbungen bitte an bewerbung@fuss.example senden.</p><footer>© 2027 Muster GmbH</footer>');
        $this->seite($titel, '<html><head><title>Karriere | Muster GmbH</title></head><body><h1>Karriere</h1><p>Bewerbungen bitte an bewerbung@titel.example senden.</p></body></html>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [$fuss, $titel], true), 'Muster GmbH');

        self::assertSame([true, true], array_map(static fn (Webseite $seite): bool => $seite->firmaGenannt, $suche->seiten));
        self::assertSame(['bewerbung@fuss.example', 'bewerbung@titel.example'], array_map(static fn ($fund): string => $fund->adresse, $suche->adressen->funde));
    }

    /**
     * #363, K4: „Muster GmbH München“ mit Ort München passt zu „Muster GmbH“ auf der Seite.
     */
    public function testFirmennameOhneOrtMitRechtsform(): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Muster GmbH. Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p>');

        $mitOrt = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH München', ['München']);
        $andererOrt = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH München', ['Berlin']);

        self::assertTrue($mitOrt->firmaGenannt());
        self::assertFalse($andererOrt->firmaGenannt());
    }

    /**
     * #363, Regel 6: Eine Seite mit kaum Text (unter 200 Zeichen) heißt „nicht lesbar“.
     */
    public function testKaumTextHeisstNichtLesbar(): void
    {
        $this->seite(self::START, '<div id="app"></div><a href="/karriere">Karriere</a>');
        $this->seite(self::START.'karriere', '<h1>Karriere bei der Muster GmbH</h1><p>'.str_repeat('Wir suchen Menschen, die mit uns wachsen wollen. ', 5).'</p>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertSame(['nicht lesbar', 'gelesen'], array_map(static fn (Webseite $seite): string => $seite->zustand(), $suche->seiten));
    }

    /**
     * #365, Regel 3 (K3): Enthält eine abgerufene Seite der Firma ein Formular zum Bewerben, wird ihr Link Bewerbungslink;
     * die erste solche Seite in der Reihenfolge des Abrufs (die Seite der Stelle zuerst).
     */
    public function testEinFormularZumBewerbenWirdBewerbungslink(): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Muster GmbH.</p><a href="/karriere/bewerben">Jetzt bewerben</a>'
            .'<form action="/suche"><input type="search" name="q"><button>Suchen</button></form>');
        $this->seite(self::START.'karriere/bewerben', '<h1>Bewerbung</h1><form action="/bewerbung/senden">'
            .'<input name="vorname"><input name="nachname"><input type="email" name="email"><input type="file" name="lebenslauf">'
            .'<button>Bewerbung absenden</button></form>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertSame(self::START.'karriere/bewerben', $suche->bewerbungslink);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keinFormularZumBewerben(): iterable
    {
        yield 'Suche' => ['<form action="/suche"><input type="search" name="q"><button>Stellen suchen</button></form>'];
        yield 'Newsletter' => ['<form action="/newsletter"><input name="vorname"><input type="email" name="email"><button>Job-Newsletter abonnieren, Bewerbungstipps inklusive</button></form>'];
        yield 'Anmeldung' => ['<form action="/login"><input name="name"><input type="email" name="email"><input type="password" name="passwort"><button>Anmelden im Bewerberportal</button></form>'];
        yield 'Kontaktformular' => ['<form action="/kontakt"><input name="name"><input type="email" name="email"><textarea name="nachricht"></textarea><button>Nachricht senden</button></form>'];
    }

    /** #365, Abnahmekriterium 3: Suche, Newsletter, Anmeldung und Kontaktformular zählen nicht. */
    #[DataProvider('keinFormularZumBewerben')]
    public function testAndereFormulareZaehlenNicht(string $formular): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Muster GmbH.</p>'.$formular);

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertNull($suche->bewerbungslink);
    }

    /** #365, Regel 3: Firmenname wie bei den Adressen (F4): Das Formular einer Domain, die ihn nie nennt, zählt nicht. */
    public function testFormularOhneFirmennamenZaehltNicht(): void
    {
        $this->seite(self::START, '<p>Willkommen bei der Beispiel AG.</p><form><input type="file" name="cv"><button>Bewerben</button></form>');

        $suche = $this->abruf()->abrufen(Webseitensuche::abrufOffen(7, $this->uhr->now(), [self::START], true), 'Muster GmbH');

        self::assertNull($suche->bewerbungslink);
    }

    private function seite(string $url, string $html): void
    {
        $this->seiten->proUrl[$url] = new AbgerufeneSeite($html, 'text/html', 'utf-8');
    }

    private function abruf(): Webseitenabruf
    {
        $drossel = new Hostdrossel($this->uhr);

        return new Webseitenabruf($this->seiten, new RobotsPruefung($this->seiten, $drossel), $drossel, new Bewerbungsadresssuche(), $this->uhr, new NullLogger());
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

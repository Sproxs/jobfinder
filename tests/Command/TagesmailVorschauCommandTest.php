<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\TagesmailAbbestellung;
use App\Service\Termin\TerminAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * `app:tagesmail:vorschau` (Konzept § 4.8, #259): schickt die Tagesmail an die Adresse des Kontos, ändert nichts in
 * der Datenbank und schickt nichts, wenn es nichts Neues gibt. Dazu Inhalt und Form der Mail.
 */
final class TagesmailVorschauCommandTest extends KernelTestCase
{
    use LlmBauen;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-25 07:00:00';

    /** DEFAULT_URI der Testumgebung (.env) */
    private const string BASIS = 'http://localhost:8080';

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->set(Llm::class, $this->llmBauen(new LlmAnbieterAttrappe(daten: [])));
    }

    public function testSchicktDieMailMitDenAngabenJeTrefferAnDieAdresseDesKontos(): void
    {
        $anna = $this->annaInBerlin();
        $sichtung = $this->treffer($anna, 'PHP-Entwickler (m/w/d)', 'Muster GmbH', '2026-12-24 20:00:00', ort: ['Potsdam', 52.39, 13.06], entfernungKm: 27, arbeitsmodell: Arbeitsmodell::Hybrid, gehalt: [50000, 60000]);
        $this->bewerten($sichtung, 85);

        $tester = $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('anna@example.org', $tester->getDisplay());
        $mail = $this->einzigeMail();
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('Jobfinder: 1 neuer Treffer', $mail->getSubject());
        $link = self::BASIS.'/treffer/'.$sichtung->getId();
        self::assertStringContainsString("einen neuen Treffer für dich.\n\n[Score 85] PHP-Entwickler (m/w/d)\nMuster GmbH\n", $this->text($mail), 'Absätze in der Textfassung');
        foreach ([$this->html($mail), $this->text($mail)] as $fassung) {
            self::assertStringContainsString('Score 85', $fassung);
            self::assertStringContainsString('PHP-Entwickler (m/w/d)', $fassung);
            self::assertStringContainsString('Muster GmbH', $fassung);
            self::assertStringContainsString('Potsdam · 27 km · hybrid', $fassung);
            self::assertStringContainsString('Gehalt: 50.000–60.000 €', $fassung);
            self::assertStringContainsString($link, $fassung);
            self::assertStringContainsString(self::BASIS.'/?stand=neu', $fassung, 'Link zur Trefferliste mit dem Stand Neu');
            self::assertStringNotContainsString('Begründung, die nicht in die Mail gehört', $fassung);
            self::assertStringNotContainsString('Pro, das nicht in die Mail gehört', $fassung);
            self::assertStringNotContainsString('Contra, das nicht in die Mail gehört', $fassung);
        }
    }

    /**
     * #262: Jede Tagesmail endet mit „Tagesmail abbestellen“ und „Einstellungen“ und trägt List-Unsubscribe und
     * List-Unsubscribe-Post (RFC 8058) mit demselben signierten Link.
     */
    public function testEndetMitAbbestellenUndEinstellungenUndTraegtListUnsubscribe(): void
    {
        $anna = $this->annaInBerlin();
        $this->bewerten($this->treffer($anna, 'Stelle', 'Muster GmbH', '2026-12-24 20:00:00'), 85);

        $this->ausfuehren(['--email' => 'anna@example.org']);

        $mail = $this->einzigeMail();
        $abbestellen = self::getContainer()->get(TagesmailAbbestellung::class)->link($anna);
        self::assertMatchesRegularExpression('~^'.preg_quote(self::BASIS, '~').'/tagesmail-abbestellen/\d+\.[A-Za-z0-9_-]{43}$~', $abbestellen);
        $einstellungen = self::BASIS.'/einstellungen#tagesmail';

        self::assertSame('<'.$abbestellen.'>', $mail->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
        self::assertSame('List-Unsubscribe=One-Click', $mail->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());

        self::assertMatchesRegularExpression('~<a href="'.preg_quote($abbestellen, '~').'"[^>]*>Tagesmail abbestellen</a>.*<a href="'.preg_quote($einstellungen, '~').'"[^>]*>Einstellungen</a>\s*</p>\s*</div>\s*</body>~s', $this->html($mail));
        self::assertMatchesRegularExpression('~Tagesmail abbestellen: '.preg_quote($abbestellen, '~').'\nEinstellungen: '.preg_quote($einstellungen, '~').'\s*$~', $this->text($mail));
    }

    public function testTrefferOhneScoreOrtUndGehaltZeigtDasArbeitsmodellUndStriche(): void
    {
        $anna = $this->annaInBerlin();
        $this->treffer($anna, 'Remote-Stelle', 'Muster GmbH', '2026-12-24 20:00:00', arbeitsmodell: Arbeitsmodell::Remote);
        $this->treffer($anna, 'Stelle ohne alles', 'Muster GmbH', '2026-12-24 19:00:00');

        $this->ausfuehren(['--email' => 'anna@example.org']);

        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 2 neue Treffer', $mail->getSubject());
        foreach ([$this->html($mail), $this->text($mail)] as $fassung) {
            self::assertStringNotContainsString('Score', $fassung);
            self::assertStringContainsString('remote', $fassung);
            self::assertStringContainsString('Ort: –', $fassung);
            self::assertStringContainsString('Gehalt: –', $fassung);
        }
    }

    public function testGehaltAusDemTextDerBewertungWennDieQuelleKeinsNennt(): void
    {
        $anna = $this->annaInBerlin();
        $this->bewerten($this->treffer($anna, 'Stelle', 'Muster GmbH', '2026-12-24 20:00:00'), 80, ['gehalt_min' => 55000, 'gehalt_max' => 65000]);

        $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertStringContainsString('Gehalt: 55.000–65.000 € (aus Text)', $this->text($this->einzigeMail()));
    }

    public function testHtmlOhneBilderNachgeladeneInhalteUndTrackingMitMaskiertenFremdenTexten(): void
    {
        $anna = $this->annaInBerlin();
        $this->treffer($anna, '<script>alert(1)</script> Entwickler', 'Müller & <b>Söhne</b>', '2026-12-24 20:00:00', ort: ['<img src="https://tracker.example/x.gif">', null, null]);

        $this->ausfuehren(['--email' => 'anna@example.org']);

        $mail = $this->einzigeMail();
        $html = $this->html($mail);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<link', $html);
        self::assertStringNotContainsString('<style', $html);
        self::assertStringNotContainsString('url(', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Entwickler', $html);
        self::assertStringContainsString('Müller &amp; &lt;b&gt;Söhne&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;img src=&quot;https://tracker.example/x.gif&quot;&gt;', $html);
        preg_match_all('/href="([^"]*)"/', $html, $treffer);
        self::assertNotEmpty($treffer[1]);
        foreach ($treffer[1] as $href) {
            self::assertStringStartsWith(self::BASIS.'/', $href, 'nur Links in den Jobfinder, ohne Tracking');
        }
        self::assertSame([], $mail->getAttachments(), 'keine eingebetteten Bilder');
        $text = $this->text($mail);
        self::assertStringContainsString('<script>alert(1)</script> Entwickler', $text, 'die Textfassung bleibt Text');
        self::assertStringContainsString('Müller & <b>Söhne</b>', $text);
        self::assertSame('Jobfinder: 1 neuer Treffer', $mail->getSubject(), 'der Betreff nennt keine Firmen oder Titel');
    }

    public function testAngabenAusPrivatenAnzeigenAndererStehenNieInDerMail(): void
    {
        $anna = $this->annaInBerlin();
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $sichtung = $this->treffer($anna, 'PHP-Entwickler', 'Muster GmbH', '2026-12-24 20:00:00', ort: ['Potsdam', 52.39, 13.06], entfernungKm: 27);
        $stelle = $sichtung->getStelle();
        $privat = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'bernd-1', new \DateTimeImmutable('2026-12-24 20:00:00'), $bernd);
        $privat->eigeneAngabenSetzen('Geheim AG', 'Geheimer Titel', 'Geheime Beschreibung');
        $privat->setUrl('https://geheim.example/stelle');
        $this->em()->persist($privat);
        $this->em()->persist($stelle->ortHinzufuegen('Geheimstadt', '10115', 52.52, 13.405, $privat));
        $this->em()->flush();
        $this->em()->clear();

        $this->ausfuehren(['--email' => 'anna@example.org']);

        $mail = $this->einzigeMail();
        self::assertStringContainsString('PHP-Entwickler', $this->html($mail));
        self::assertStringContainsString('PHP-Entwickler', $this->text($mail));
        foreach ([$this->html($mail), $this->text($mail), (string) $mail->getSubject()] as $fassung) {
            foreach (['Geheim AG', 'Geheimer Titel', 'Geheime Beschreibung', 'Geheimstadt', 'geheim.example'] as $geheim) {
                self::assertStringNotContainsString($geheim, $fassung);
            }
        }
        self::assertStringContainsString('Potsdam · 27 km', $this->text($mail));
    }

    public function testAbSechzehnTrefferStehtDerRestAlsZahlMitLinkZurTrefferliste(): void
    {
        $anna = $this->annaInBerlin();
        for ($i = 1; $i <= 17; ++$i) {
            $this->treffer($anna, 'Treffer '.$i, 'Muster GmbH', \sprintf('2026-12-24 08:%02d:00', $i));
        }

        $tester = $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertStringContainsString('17 neuen Treffern (15 einzeln)', $tester->getDisplay());
        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 17 neue Treffer', $mail->getSubject());
        foreach ([$this->html($mail), $this->text($mail)] as $fassung) {
            self::assertStringContainsString('17 neue Treffer für dich', $fassung);
            self::assertStringContainsString('und 2 weitere neue Treffer', $fassung);
            self::assertStringContainsString(self::BASIS.'/?stand=neu', $fassung);
            self::assertStringContainsString('Treffer 17', $fassung);
        }
        self::assertStringNotContainsString('Treffer 1'."\n", $this->text($mail), 'die ältesten fallen in den Rest');
        self::assertSame(15, substr_count($this->text($mail), self::BASIS.'/treffer/'));
    }

    public function testEinWeitererTrefferImSingular(): void
    {
        $anna = $this->annaInBerlin();
        for ($i = 1; $i <= 16; ++$i) {
            $this->treffer($anna, 'Treffer '.$i, 'Muster GmbH', \sprintf('2026-12-24 08:%02d:00', $i));
        }

        $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertStringContainsString('und 1 weiterer neuer Treffer', $this->text($this->einzigeMail()));
    }

    /**
     * #268: Treffer, die nur von der Tagesmail ausgenommene Suchprofile bestehen, stehen auch in der Vorschau nicht.
     */
    public function testBeachtetDasHaekchenDerSuchprofile(): void
    {
        $anna = $this->annaInBerlin();
        $this->bewerten($this->treffer($anna, 'Mit Häkchen', 'Muster GmbH', '2026-12-24 20:00:00'), 85);
        $ausgenommen = $this->treffer($anna, 'Nur ausgenommen', 'Muster GmbH', '2026-12-24 20:00:00');
        $this->bewerten($ausgenommen, 95);
        $this->nurAusgenommenesSuchprofil($ausgenommen);

        $this->ausfuehren(['--email' => 'anna@example.org']);

        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 1 neuer Treffer', $mail->getSubject());
        self::assertStringContainsString('Mit Häkchen', $this->text($mail));
        self::assertStringNotContainsString('Nur ausgenommen', $this->text($mail));
    }

    public function testNutztDenMindestScoreDesKontos(): void
    {
        $anna = $this->annaInBerlin();
        $anna->tagesmailEinstellen(7, [1, 2, 3, 4, 5, 6, 7], 50);
        $this->em()->flush();
        $this->bewerten($this->treffer($anna, 'Fünfundfünfzig', 'Muster GmbH', '2026-12-24 20:00:00'), 55);
        $this->bewerten($this->treffer($anna, 'Vierzig', 'Muster GmbH', '2026-12-24 20:00:00'), 40);

        $this->ausfuehren(['--email' => 'anna@example.org']);

        $text = $this->text($this->einzigeMail());
        self::assertStringContainsString('Fünfundfünfzig', $text);
        self::assertStringNotContainsString('Vierzig', $text);
    }

    /**
     * #263: Oben die Termine von heute bis zum Tag der nächsten Mail mit Tag, Uhrzeit, Art, Titel, Firma, Ort oder Link
     * und Link zum Treffer, ohne Notiz; der Betreff nennt Termine und neue Treffer.
     */
    public function testZeigtObenDieTermineOhneNotizUndNenntSieImBetreff(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-25 07:00:00', new \DateTimeZone('Europe/Berlin')));
        $anna = $this->annaInBerlin();
        $neu = $this->treffer($anna, 'Neue Stelle', 'Muster GmbH', '2026-12-24 20:00:00');
        $this->bewerten($neu, 85);
        $beworben = $this->treffer($anna, 'Backend-Entwickler <PHP>', 'Beispiel & Co. KG', '2026-11-01 10:00:00');
        $beworben->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-11-02 10:00:00'));
        $this->termin($beworben, '2026-12-25', '14:30', TerminArt::Gespraech, 'Hauptstraße 1, Berlin', 'Geheime Notiz zum Gespräch');
        $this->termin($beworben, '2026-12-26', null, TerminArt::Frist, 'https://meet.example.org/abc?x=1&y=2', 'Noch eine geheime Notiz');

        $tester = $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertStringContainsString('2 Terminen und 1 neuen Treffern', $tester->getDisplay());
        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 2 Termine, 1 neuer Treffer', $mail->getSubject());
        $trefferLink = self::BASIS.'/treffer/'.$beworben->getId();
        self::assertStringContainsString(
            "Hallo,\n\nhier sind deine Termine bis zur nächsten Tagesmail:\n\n"
            ."heute, 14:30 Uhr · Gespräch\nBackend-Entwickler <PHP>\nBeispiel & Co. KG\nHauptstraße 1, Berlin\nZum Treffer: {$trefferLink}\n\n"
            ."morgen · Frist\nBackend-Entwickler <PHP>\nBeispiel & Co. KG\nhttps://meet.example.org/abc?x=1&y=2\nZum Treffer: {$trefferLink}\n\n"
            ."Außerdem gibt es im Jobfinder einen neuen Treffer für dich.\n\n[Score 85] Neue Stelle\n",
            $this->text($mail),
        );
        $html = $this->html($mail);
        self::assertStringContainsString('heute, 14:30 Uhr · Gespräch', $html);
        self::assertStringContainsString('<a href="'.$trefferLink.'" style="color:#0a58ca; text-decoration:underline;">Backend-Entwickler &lt;PHP&gt;</a>', $html);
        self::assertStringContainsString('Beispiel &amp; Co. KG', $html);
        self::assertStringContainsString('Hauptstraße 1, Berlin', $html);
        self::assertStringContainsString('<a href="https://meet.example.org/abc?x=1&amp;y=2"', $html);
        self::assertLessThan(strpos($html, 'Neue Stelle'), strpos($html, 'Backend-Entwickler'), 'Termine stehen oben');
        foreach ([$html, $this->text($mail)] as $fassung) {
            self::assertStringNotContainsString('Notiz', $fassung);
        }
    }

    public function testEinTerminAlleinGenuegtFuerDieMail(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-25 07:00:00', new \DateTimeZone('Europe/Berlin')));
        $anna = $this->annaInBerlin();
        $this->termin($this->treffer($anna, 'Alte Stelle', 'Muster GmbH', '2026-11-01 10:00:00'), '2026-12-26', '09:00', TerminArt::Nachfassen, null);

        $tester = $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 1 Termin', $mail->getSubject());
        $text = $this->text($mail);
        self::assertStringContainsString("hier ist dein Termin bis zur nächsten Tagesmail:\n\nmorgen, 09:00 Uhr · Nachfassen\nAlte Stelle\nMuster GmbH\nZum Treffer: ", $text);
        foreach ([$this->html($mail), $text] as $fassung) {
            self::assertStringNotContainsString('neue Treffer', $fassung);
            self::assertStringNotContainsString('neuen Treffer', $fassung);
            self::assertStringNotContainsString('Trefferliste', $fassung);
        }
    }

    /**
     * #264: Die Vorschau zeigt die Funkstille, die die nächste Tagesmail melden würde, und vermerkt sie nicht.
     */
    public function testZeigtDieFunkstilleUndVermerktSieNicht(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-25 07:00:00', new \DateTimeZone('Europe/Berlin')));
        $anna = $this->annaInBerlin();
        $beworben = $this->treffer($anna, 'Stille Stelle', 'Muster GmbH', '2026-11-01 10:00:00');
        $beworben->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->em()->flush();

        $tester = $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/dazu 1 mit\s+Funkstille/', $tester->getDisplay());
        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: 1 Bewerbung mit Funkstille', $mail->getSubject());
        self::assertStringContainsString("Stille Stelle\nMuster GmbH\nbeworben am 01.12.2026\nZur Detailansicht: ".self::BASIS.'/treffer/'.$beworben->getId(), $this->text($mail));
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT funkstille_gemeldet_am FROM sichtung WHERE id = ?', [$beworben->getId()]));
    }

    public function testOhneNeueTrefferSchicktDerBefehlNichts(): void
    {
        $anna = $this->annaInBerlin();
        $this->treffer($anna, 'Vor 25 Stunden', 'Muster GmbH', '2026-12-24 06:00:00');

        $tester = $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Keine neuen Treffer', $tester->getDisplay());
        self::assertStringContainsString('keine Mail verschickt', $tester->getDisplay());
        self::assertEmailCount(0);
    }

    public function testMitSeitAbDiesemTag(): void
    {
        $anna = $this->annaInBerlin();
        $this->treffer($anna, 'Am 20.12.', 'Muster GmbH', '2026-12-20 00:00:00');
        $this->treffer($anna, 'Am 19.12.', 'Muster GmbH', '2026-12-19 23:59:59');

        $this->ausfuehren(['--email' => 'anna@example.org', '--seit' => '2026-12-20']);

        $text = $this->text($this->einzigeMail());
        self::assertStringContainsString('Am 20.12.', $text);
        self::assertStringNotContainsString('Am 19.12.', $text);
    }

    public function testAendertNichtsInDerDatenbank(): void
    {
        $anna = $this->annaInBerlin();
        $this->bewerten($this->treffer($anna, 'Stelle', 'Muster GmbH', '2026-12-24 20:00:00'), 90);
        $vorher = $this->datenbankstand();

        $this->ausfuehren(['--email' => 'anna@example.org']);

        self::assertCount(1, self::getMailerMessages());
        self::assertSame($vorher, $this->datenbankstand());
    }

    public function testUngueltigeAngaben(): void
    {
        $this->annaInBerlin();

        $ohneEmail = $this->ausfuehren([]);
        self::assertSame(Command::FAILURE, $ohneEmail->getStatusCode());
        self::assertStringContainsString('--email', $ohneEmail->getDisplay());

        $unbekannt = $this->ausfuehren(['--email' => 'niemand@example.org']);
        self::assertSame(Command::FAILURE, $unbekannt->getStatusCode());
        self::assertStringContainsString('niemand@example.org', $unbekannt->getDisplay());

        foreach (['24.12.2026', '2026-02-30', 'gestern'] as $seit) {
            $falsch = $this->ausfuehren(['--email' => 'anna@example.org', '--seit' => $seit]);
            self::assertSame(Command::FAILURE, $falsch->getStatusCode(), $seit);
            self::assertStringContainsString('JJJJ-MM-TT', $falsch->getDisplay());
        }
        self::assertEmailCount(0);
    }

    /**
     * @param array<string, string> $eingabe
     */
    private function ausfuehren(array $eingabe): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:tagesmail:vorschau'));
        $tester->execute($eingabe);

        return $tester;
    }

    private function einzigeMail(): Email
    {
        $mails = self::getMailerMessages();
        self::assertCount(1, $mails);
        self::assertInstanceOf(Email::class, $mails[0]);

        return $mails[0];
    }

    private function html(Email $mail): string
    {
        $html = $mail->getHtmlBody();
        self::assertIsString($html);

        return $html;
    }

    private function text(Email $mail): string
    {
        $text = $mail->getTextBody();
        self::assertIsString($text);

        return $text;
    }

    /**
     * Alle Zeilen der Tabellen, die eine Tagesmail ändern könnte, samt Messages im Transport.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function datenbankstand(): array
    {
        $verbindung = $this->em()->getConnection();
        $stand = [];
        foreach (['jobsuchender', 'sichtung', 'stand_verlauf', 'bewertung', 'stelle', 'anzeige', 'messenger_messages', 'llm_verbrauch'] as $tabelle) {
            /** @var list<array<string, mixed>> $zeilen */
            $zeilen = $verbindung->fetchAllAssociative('SELECT * FROM '.$tabelle.' ORDER BY 1');
            $stand[$tabelle] = $zeilen;
        }

        return $stand;
    }

    private function annaInBerlin(): Jobsuchender
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($anna, 'Berlin', 52.52, 13.405);

        return $anna;
    }

    /**
     * @param array{string, float|null, float|null}|null $ort
     * @param array{int|null, int|null}|null             $gehalt
     */
    private function treffer(
        Jobsuchender $jobsuchender,
        string $titel,
        string $firma,
        string $trefferSeit,
        ?array $ort = null,
        ?int $entfernungKm = null,
        Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt,
        ?array $gehalt = null,
    ): Sichtung {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle($firma, $titel, $am);
        $stelle->setArbeitsmodell($arbeitsmodell);
        if (null !== $gehalt) {
            $stelle->setGehalt($gehalt[0], $gehalt[1]);
        }
        if (null !== $ort) {
            $stelle->ortHinzufuegen($ort[0], null, $ort[1], $ort[2]);
        }
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(6)), $am);
        $anzeige->setUrl('https://www.arbeitsagentur.de/jobsuche/jobdetail/ref');
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([$this->standardSuchprofilId($jobsuchender)], [], $entfernungKm), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @param array<string, mixed> $ausText
     */
    private function bewerten(Sichtung $sichtung, int $score, array $ausText = []): void
    {
        $antwort = Bewertungsantwort::pruefen([
            'score' => $score,
            'begruendung' => 'Begründung, die nicht in die Mail gehört.',
            'pro' => ['Pro, das nicht in die Mail gehört'],
            'contra' => ['Contra, das nicht in die Mail gehört'],
            'datengrundlage' => 'gut',
            'aus_text' => $ausText,
        ]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-12-24 21:00:00')));
        $this->em()->flush();
    }

    private function termin(Sichtung $sichtung, string $datum, ?string $uhrzeit, TerminArt $art, ?string $ort, ?string $notiz = null): void
    {
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable($datum);
        $angaben->uhrzeit = null === $uhrzeit ? null : new \DateTimeImmutable('1970-01-01 '.$uhrzeit);
        $angaben->ort = $ort;
        $angaben->notiz = $notiz;
        $this->em()->persist(new Termin($sichtung, $angaben, new \DateTimeImmutable('2026-12-20 10:00:00')));
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

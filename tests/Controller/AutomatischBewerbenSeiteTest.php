<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\BewerbenController;
use App\Entity\Anschreiben;
use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Message\AutomatischeBewerbungAnstossen;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Adressgrund;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Bewerbungsadresse\Webseitensuche;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\Webseitenfund;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Automatisch bewerben auf der Seite „Bewerbungen“ (Konzept § 4.12, #304): Aus-Schalter, „Wartet auf dich“ mit Grund und
 * Knöpfen (Abschicken mit Rückfrage, Bearbeiten, Verwerfen, bei Portalen „Link öffnen“ und „Habe mich beworben“),
 * geplante und verschickte Bewerbungen; dazu „Interessant“ mit Hinweis und Schwelle und Tagesgrenze in den Einstellungen.
 */
final class AutomatischBewerbenSeiteTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 14:00:00';
    private const string MAILTEXT = "Sehr geehrte Damen und Herren,\n\nich bewerbe mich als PHP-Entwicklerin.\n\nMit freundlichen Grüßen\nErika Musterfrau";
    private const string EIGENER_TEXT = "Liebes Team,\n\nhier meine Bewerbung.\n\nErika Musterfrau";

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
    }

    public function testOhneFreigabeGibtEsDieAbschnitteNichtUndDieKnoepfeErgeben404(): void
    {
        $anna = $this->anmelden(Versandmodus::Aus, freigegeben: false);
        $sichtung = $this->treffer($anna, 'Muster GmbH');

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#automatisch-bewerben, #wartet-auf-dich, #geplante-bewerbungen, #verschickte-bewerbungen'));

        $this->client->request('GET', '/treffer/'.$sichtung->getId().'/bewerbung/abschicken');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/bewerbung/beworben', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/einstellungen/bewerbungsgrenzen', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testDerVersandNenntWelcheTrefferVorbereitetWerdenAuchAeltere(): void
    {
        $this->anmelden(Versandmodus::Probelauf);

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertResponseIsSuccessful();
        $satz = $crawler->filter('#automatisch-bewerben .automatisch-auswahl')->text();
        self::assertStringContainsString('Vorbereitet werden Treffer bei „Neu“ und „Gemerkt“ mit einem Score ab 75', $satz);
        self::assertStringContainsString('ältere von vor dem Einschalten erst mit Bewerbungsadresse', $satz);
        self::assertStringContainsString('jeder Treffer, bei dem du „Bewerben“ tippst, ohne Mindest-Score', $satz);
        self::assertStringContainsString('„Merken“ allein startet nichts', $satz);
        self::assertStringNotContainsString('neue Treffer', $crawler->filter('#automatisch-bewerben')->text());
    }

    public function testWartetAufDichNenntGrundUndKnoepfe(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $eigenes = $this->bewerbung($anna, 'Eigen GmbH', [Wartegrund::EigenesAnschreiben], self::EIGENER_TEXT);
        $ohneAdresse = $this->bewerbung($anna, 'Portal GmbH', [], self::MAILTEXT, beschreibung: 'Bewerbung bitte über unser Karriereportal.', link: 'https://karriere.portal.example/stelle/4711');
        $firma = $this->bewerbung($anna, 'Neunzig GmbH', [Wartegrund::FirmaInNeunzigTagen], self::MAILTEXT, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@neunzig.example.');
        $geaendert = $this->bewerbung($anna, 'Geaendert GmbH', [Wartegrund::PruefungNichtBestanden], self::MAILTEXT, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@geaendert.example.');
        self::getContainer()->get(Bewerbungsadressen::class)->aendern($this->neu($geaendert->getSichtung()), 'erika.bewerbung@gmail.com');
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertResponseIsSuccessful();
        $wartend = $crawler->filter('#wartet-auf-dich .wartende-bewerbung');
        self::assertCount(4, $wartend);

        $karte = $crawler->filter('#wartende-bewerbung-'.$eigenes->getSichtung()->getId());
        self::assertSame(['eigenes_anschreiben'], $karte->filter('.wartende-bewerbung-gruende li')->each(static fn ($li): string => (string) $li->attr('data-grund')));
        self::assertStringContainsString('jobs@eigen.example', $karte->filter('.wartende-bewerbung-empfaenger')->text());
        self::assertCount(1, $karte->filter('a.aktion-abschicken'), 'an der erkannten Adresse mit einem Grund, der den Text betrifft');
        self::assertSame('/treffer/'.$eigenes->getSichtung()->getId().'#anschreiben', $karte->filter('a.aktion-bearbeiten')->attr('href'));
        self::assertCount(1, $karte->filter('form.aktion-verwerfen'));
        self::assertCount(0, $karte->filter('form.aktion-beworben, a.aktion-link'), 'mit Bewerbungsadresse kein „Habe mich beworben“');

        $karte = $crawler->filter('#wartende-bewerbung-'.$ohneAdresse->getSichtung()->getId());
        self::assertSame(['keine_bewerbungsadresse'], $karte->filter('.wartende-bewerbung-gruende li')->each(static fn ($li): string => (string) $li->attr('data-grund')), 'versandfertig, aber ohne Adresse');
        self::assertSame('https://karriere.portal.example/stelle/4711', $karte->filter('a.aktion-link')->attr('href'));
        self::assertCount(1, $karte->filter('form.aktion-beworben'));
        self::assertCount(0, $karte->filter('a.aktion-abschicken'));

        self::assertCount(0, $crawler->filter('#wartende-bewerbung-'.$firma->getSichtung()->getId().' a.aktion-abschicken'), 'kein Knopf bei der 90-Tage-Regel');
        $karte = $crawler->filter('#wartende-bewerbung-'.$geaendert->getSichtung()->getId());
        self::assertCount(0, $karte->filter('a.aktion-abschicken'), 'kein Knopf an einer geänderten Adresse');
        self::assertStringContainsString('Freemail', $karte->filter('.wartende-bewerbung-empfaenger')->text());
    }

    /**
     * #333: Die Seite beschreibt die neuen Zeiten: einzeln, Beginn zwischen 7:01 und 7:15, Abstand, „Interessant“ und
     * „Abschicken“ ohne Abstand; steht für heute ein Abstand fest, nennt sie die Uhrzeit der nächsten Mail.
     */
    public function testDieSeiteBeschreibtDieVersandzeiten(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $this->bewerbung($anna, 'Geplant GmbH', [], self::MAILTEXT);
        $this->abstandFestlegen($anna);

        $crawler = $this->client->request('GET', '/bewerbungen');
        $zeiten = $crawler->filter('#automatisch-bewerben .automatisch-zeiten')->text();
        self::assertStringContainsString('zwischen 7:01 und 7:15 Uhr', $zeiten);
        self::assertStringContainsString('3 bis 12 Minuten nach der vorigen', $zeiten);
        self::assertStringContainsString('„Bewerben“ und „Abschicken“ gehen ohne Abstand bei der nächsten Prüfung (jede Minute) raus, wenn sie am selben Tag zwischen 7 und 22 Uhr versandfertig werden', $zeiten);
        // Vorrang hat nur der Wunsch „Bewerben“ (AutomatischeBewerbungVersand: nach Wunsch, dann Score), „Abschicken“ nicht
        self::assertStringContainsString('Vorrang vor den übrigen hat nur „Bewerben“; außerhalb dieser Zeit geht es am nächsten Morgen als Erstes raus, „Abschicken“ dann mit Abstand.', $zeiten);
        self::assertStringNotContainsString('„Abschicken“ gehen vor den übrigen', $zeiten);
        // Die Uhrzeit steht in der Zeitzone von PHP (auf dem Server Europe/Berlin, in der CI UTC), wie die übrigen Zeiten der Seite
        $uhrzeit = (new \DateTimeImmutable('2026-12-30 14:07:12', new \DateTimeZone('Europe/Berlin')))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('H:i');
        self::assertStringContainsString('die nächste frühestens um '.$uhrzeit.' Uhr', $crawler->filter('#automatisch-bewerben .automatisch-versand')->text());

        self::mockTime(new \DateTimeImmutable('2026-12-30 22:30:00', new \DateTimeZone('Europe/Berlin')));
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertStringContainsString('nächster Versand am 31.12.2026 ab einer Uhrzeit zwischen 7:01 und 7:15 Uhr', $crawler->filter('#automatisch-bewerben .automatisch-versand')->text());
    }

    /**
     * #333, Prüfung: Ohne geplante Bewerbung nennt die Seite keine Uhrzeit der nächsten Mail, es steht ja keine an.
     */
    public function testOhneGeplanteBewerbungNenntDieSeiteKeineUhrzeit(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $this->abstandFestlegen($anna);

        $crawler = $this->client->request('GET', '/bewerbungen');
        $versand = $crawler->filter('#automatisch-bewerben .automatisch-versand')->text();
        self::assertStringContainsString('verschickt wird jetzt (7 bis 22 Uhr)', $versand);
        self::assertStringNotContainsString('die nächste frühestens', $versand);
    }

    /**
     * #333, Prüfung: Ist die Tagesgrenze erreicht, geht heute nichts mehr raus; die Seite nennt keine Uhrzeit für heute,
     * sondern den nächsten Morgen.
     */
    public function testBeiErreichterTagesgrenzeNenntDieSeiteDenNaechstenMorgen(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->bewerbungsgrenzenAendern(75, 1);
        $this->em()->flush();
        $this->bewerbung($anna, 'Geplant GmbH', [], self::MAILTEXT);
        $verschickt = $this->bewerbung($anna, 'Verschickt GmbH', [], self::MAILTEXT);
        self::assertTrue(self::getContainer()->get(AutomatischeBewerbungRepository::class)->versandVermerken($this->neuBewerbung($verschickt), AutomatischeBewerbungZustand::Bereit, true, new \DateTimeImmutable('2026-12-30 13:59:00')));
        $this->abstandFestlegen($anna);

        $crawler = $this->client->request('GET', '/bewerbungen');
        $versand = $crawler->filter('#automatisch-bewerben .automatisch-versand')->text();
        self::assertStringContainsString('heute 1 von 1 verschickt', $versand);
        self::assertStringNotContainsString('die nächste frühestens', $versand);
        self::assertStringNotContainsString('verschickt wird jetzt', $versand);
        self::assertStringContainsString('Tagesgrenze erreicht, nächster Versand am 31.12.2026 ab einer Uhrzeit zwischen 7:01 und 7:15 Uhr', $versand);
    }

    public function testAbschickenFragtNachUndGibtFrei(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);
        $bewerbung = $this->bewerbung($anna, 'Eigen GmbH', [Wartegrund::EigenesAnschreiben, Wartegrund::PruefungNichtBestanden], self::EIGENER_TEXT);
        $id = $bewerbung->getSichtung()->getId();

        $crawler = $this->client->request('GET', '/bewerbungen');
        $crawler = $this->client->click($crawler->filter('#wartende-bewerbung-'.$id.' a.aktion-abschicken')->link());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('jobs@eigen.example', $crawler->filter('.abschicken-empfaenger')->text());
        self::assertSame(['eigenes_anschreiben', 'pruefung_nicht_bestanden'], $crawler->filter('.abschicken-gruende li')->each(static fn ($li): string => (string) $li->attr('data-grund')));
        self::assertSame(['Der Text nennt drei Jahre Symfony, der Lebenslauf belegt keine.'], $crawler->filter('.abschicken-maengel li')->each(static fn ($li): string => $li->text()));
        self::assertStringContainsString('hier meine Bewerbung.', $crawler->filter('.abschicken-text pre')->text());
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neuBewerbung($bewerbung)->getZustand(), 'die Rückfrage allein ändert nichts');

        self::assertStringContainsString('wartet keinen Abstand zu anderen Bewerbungen ab und geht innerhalb einer Minute raus', $crawler->filter('.abschicken-zeit')->text());

        $this->client->submit($crawler->filter('form.abschicken-bestaetigen')->form());
        self::assertResponseRedirects('/bewerbungen#wartet-auf-dich', 303);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neuBewerbung($bewerbung)->getZustand());
        self::assertTrue($this->neuBewerbung($bewerbung)->istVonHandFreigegeben());

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Freigegeben: Die Bewerbung geht innerhalb einer Minute raus, ohne Abstand', $crawler->filter('.hinweis.erfolg')->text());
        self::assertCount(0, $crawler->filter('#wartende-bewerbung-'.$id));
        self::assertCount(1, $crawler->filter('#geplante-bewerbung-'.$id), 'jetzt geplant');
    }

    /**
     * #333: Außerhalb der Versandzeiten freigegeben, geht sie am Morgen einzeln mit Abstand; Rückfrage und Meldung sagen
     * das.
     */
    public function testAbschickenAusserhalbDerVersandzeitNenntDenMorgen(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-30 23:10:00', new \DateTimeZone('Europe/Berlin')));
        $anna = $this->anmelden(Versandmodus::Echt);
        $bewerbung = $this->bewerbung($anna, 'Eigen GmbH', [Wartegrund::EigenesAnschreiben], self::EIGENER_TEXT);
        $id = $bewerbung->getSichtung()->getId();

        $crawler = $this->client->request('GET', '/treffer/'.$id.'/bewerbung/abschicken');
        self::assertStringContainsString('Jetzt ist keine Versandzeit: Sie geht am 31.12.2026 einzeln mit den übrigen raus, ab einer zufälligen Uhrzeit zwischen 7:01 und 7:15 Uhr und mit 3 bis 12 Minuten Abstand', $crawler->filter('.abschicken-zeit')->text());

        $this->client->submit($crawler->filter('form.abschicken-bestaetigen')->form());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Freigegeben: Die Bewerbung geht am 31.12.2026 einzeln mit den übrigen raus', $crawler->filter('.hinweis.erfolg')->text());
    }

    public function testAbschickenMitFalschemTokenErgibt403(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);
        $bewerbung = $this->bewerbung($anna, 'Eigen GmbH', [Wartegrund::EigenesAnschreiben], self::EIGENER_TEXT);

        $this->client->request('POST', '/treffer/'.$bewerbung->getSichtung()->getId().'/bewerbung/abschicken', ['_token' => 'falsch', 'pruefsumme' => Bewerbungsvorbereitung::pruefsumme(self::EIGENER_TEXT)]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neuBewerbung($bewerbung)->getZustand());
    }

    public function testHabeMichBeworbenUndVerwerfenVonDerSeite(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $portal = $this->bewerbung($anna, 'Portal GmbH', [], self::MAILTEXT, beschreibung: 'Bewerbung bitte über unser Karriereportal.');
        $weg = $this->bewerbung($anna, 'Weg GmbH', [Wartegrund::PruefungNichtBestanden], self::MAILTEXT, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@weg.example.');

        $crawler = $this->client->request('GET', '/bewerbungen');
        $this->client->submit($crawler->filter('#wartende-bewerbung-'.$portal->getSichtung()->getId().' form.aktion-beworben')->form());
        self::assertResponseRedirects('/bewerbungen#wartet-auf-dich', 303);
        self::assertSame(Bewerbungsstand::Beworben, $this->neu($portal->getSichtung())->getBewerbungsstand());

        $crawler = $this->client->request('GET', '/bewerbungen');
        $this->client->submit($crawler->filter('#wartende-bewerbung-'.$weg->getSichtung()->getId().' form.aktion-verwerfen')->form(['verwerfgrund' => 'passt nicht']));
        self::assertResponseRedirects('/bewerbungen#wartet-auf-dich', 303);
        $sichtung = $this->neu($weg->getSichtung());
        self::assertSame(Bewerbungsstand::Verworfen, $sichtung->getBewerbungsstand());
        self::assertSame('passt nicht', $sichtung->getVerwerfgrund());

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(0, $crawler->filter('#wartet-auf-dich .wartende-bewerbung'));
        self::assertSame('Nichts wartet auf dich.', $crawler->filter('#wartet-auf-dich-leer')->text());
    }

    public function testGeplanteUndVerschickteBewerbungenMitFreemail(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $geplant = $this->bewerbung($anna, 'Geplant GmbH', [], self::MAILTEXT, beschreibung: 'Bitte senden Sie Ihre Bewerbung an chefin.geplant@web.de.');
        $verschickt = $this->bewerbung($anna, 'Verschickt GmbH', [], self::MAILTEXT, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@verschickt.example.');
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $bewerbung = $this->neuBewerbung($verschickt);
        self::assertTrue(self::getContainer()->get(AutomatischeBewerbungRepository::class)->versandVermerken($bewerbung, AutomatischeBewerbungZustand::Bereit, true, new \DateTimeImmutable('2026-12-30 09:15:00')));
        $bewerbung->verschickt(true, $verschluesselung->verschluesseln('jobs@verschickt.example'), false, $verschluesselung->verschluesseln(self::MAILTEXT), [], new \DateTimeImmutable('2026-12-30 09:15:00'));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/bewerbungen');

        $zeile = $crawler->filter('#geplante-bewerbung-'.$geplant->getSichtung()->getId());
        self::assertStringContainsString('geprüft und versandfertig', $zeile->text());
        self::assertStringContainsString('chefin.geplant@web.de', $zeile->text());
        self::assertCount(1, $zeile->filter('.freemail'), 'Freemail ist kenntlich gemacht');
        $zeile = $crawler->filter('#verschickte-bewerbung-'.$verschickt->getSichtung()->getId());
        self::assertStringContainsString('30.12.2026, 09:15 Uhr', $zeile->text());
        self::assertStringContainsString('jobs@verschickt.example', $zeile->text());
        self::assertCount(1, $zeile->filter('.probelauf'));
        self::assertStringContainsString('heute 1 von 5 verschickt', $crawler->filter('.automatisch-versand')->text());
    }

    /** #327: Eine Adresse von der Webseite der Firma steht mit Link und Datum an der Bewerbung. */
    public function testDieAdresseVonDerWebseiteDerFirmaNenntSeiteUndDatum(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $geplant = $this->bewerbung($anna, 'Muster GmbH', [], self::MAILTEXT, beschreibung: 'Wir suchen eine PHP-Entwicklerin.', link: 'https://www.muster-gmbh.example/stelle');
        $anzeige = $this->em()->getRepository(Anzeige::class)->findOneBy(['stelle' => $geplant->getSichtung()->getStelle()]) ?? self::fail();
        self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme('Wir suchen eine PHP-Entwicklerin.'), Adressauswahl::gewaehlt(null, 'Keine Adresse.')));
        self::getContainer()->get(Webseitenablage::class)->speichern($anzeige, Webseitenfund::gewaehlt('bewerbung@muster-gmbh.example'));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/bewerbungen');

        $zeile = $crawler->filter('#geplante-bewerbung-'.$geplant->getSichtung()->getId());
        self::assertStringContainsString('bewerbung@muster-gmbh.example', $zeile->text());
        $webseite = $zeile->filter('.webseite-der-firma');
        self::assertCount(1, $webseite);
        self::assertStringContainsString('Webseite der Firma', $webseite->text());
        self::assertStringContainsString('am 30.12.2026', $webseite->text());
        self::assertSame('https://www.muster-gmbh.example/karriere', $webseite->filter('a')->attr('href'));
    }

    /**
     * #365, Regel 1: „Wartet auf dich“ nennt statt nur „Keine Bewerbungsadresse“ den Grund in einem Satz, je Grund ein
     * Fall: Formular (mit „Link öffnen“ zum Formular), allgemeine Adresse (mit „Übernehmen“), Suche läuft, Seite nicht
     * erreichbar, nichts gefunden.
     *
     * @return iterable<string, array{string}>
     */
    public static function gruendeOhneAdresse(): iterable
    {
        foreach (['formular', 'allgemeine_adresse', 'suche_laeuft', 'nicht_erreichbar', 'nichts_gefunden'] as $grund) {
            yield $grund => [$grund];
        }
    }

    #[DataProvider('gruendeOhneAdresse')]
    public function testWartetAufDichNenntDenGrundOhneAdresse(string $grund): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $bewerbung = $this->ohneAdresse($anna, $grund);

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertResponseIsSuccessful();

        $karte = $crawler->filter('#wartende-bewerbung-'.$bewerbung->getSichtung()->getId());
        $li = $karte->filter('.wartende-bewerbung-gruende li[data-grund="keine_bewerbungsadresse"]');
        self::assertCount(1, $li);
        self::assertSame($grund, $li->attr('data-adressgrund'));
        self::assertStringContainsString(Adressgrund::from($grund)->satz(), $li->text());
        self::assertStringNotContainsString('Keine Bewerbungsadresse;', $li->text(), 'statt nur „Keine Bewerbungsadresse“');
        self::assertCount(1, $karte->filter('form.aktion-beworben'));

        if ('formular' === $grund) {
            self::assertSame('https://www.formular-gmbh.example/karriere/bewerben', $karte->filter('a.aktion-link')->attr('href'), '„Link öffnen“ führt zum Formular');
        }
        if ('allgemeine_adresse' === $grund) {
            $uebernehmen = $karte->filter('form.aktion-uebernehmen');
            self::assertCount(1, $uebernehmen);
            self::assertStringContainsString('info@allgemein-gmbh.example', $karte->filter('.wartende-bewerbung-allgemein')->text());
            self::assertSame('https://www.allgemein-gmbh.example/kontakt', $karte->filter('.wartende-bewerbung-allgemein a')->attr('href'), 'mit Seite');
            self::assertSame('info@allgemein-gmbh.example', $uebernehmen->filter('input[name="adresse"]')->attr('value'));
            self::assertSame('Übernehmen', trim($uebernehmen->filter('button')->text()));
        } else {
            self::assertCount(0, $karte->filter('form.aktion-uebernehmen'));
        }
    }

    /**
     * #365, Regel 2 (K2): Die allgemeine Adresse bekommt ohne Klick nichts; „Übernehmen“ macht sie zur eigenen Angabe,
     * und die wartende Bewerbung läuft beim nächsten Lauf weiter (#325). Mit CSRF-Schutz, nur angebotene Adressen.
     */
    public function testUebernehmenMachtDieAllgemeineAdresseZurEigenenAngabe(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $bewerbung = $this->ohneAdresse($anna, 'allgemeine_adresse');
        $id = (int) $bewerbung->getSichtung()->getId();
        $versand = self::getContainer()->get(AutomatischeBewerbungVersand::class);

        self::assertSame(0, $versand->adresseNachgetragen(), 'ohne Klick geht nichts an sie');
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neuBewerbung($bewerbung)->getZustand());

        $crawler = $this->client->request('GET', '/bewerbungen');
        $token = (string) $crawler->filter('#wartende-bewerbung-'.$id.' form.aktion-uebernehmen input[name="_token"]')->attr('value');

        $this->client->request('POST', '/treffer/'.$id.'/bewerbungsadresse/uebernehmen', ['_token' => 'falsch', 'adresse' => 'info@allgemein-gmbh.example', 'ziel' => 'bewerbungen']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$id.'/bewerbungsadresse/uebernehmen', ['_token' => $token, 'adresse' => 'jemand@anders.example', 'ziel' => 'bewerbungen']);
        self::assertResponseRedirects('/bewerbungen#wartende-bewerbung-'.$id);
        self::assertStringContainsString('nicht zum Übernehmen an', $this->client->followRedirect()->filter('.hinweis.fehler')->text());
        self::assertNull($this->neu($bewerbung->getSichtung())->getBewerbungsadresseGeaendertAm(), 'nur eine angebotene Adresse');

        $this->client->request('POST', '/treffer/'.$id.'/bewerbungsadresse/uebernehmen', ['_token' => $token, 'adresse' => 'info@allgemein-gmbh.example', 'ziel' => 'bewerbungen']);
        self::assertResponseRedirects('/bewerbungen#wartende-bewerbung-'.$id);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('info@allgemein-gmbh.example', $crawler->filter('.hinweis.erfolg')->text());
        $karte = $crawler->filter('#wartende-bewerbung-'.$id);
        self::assertStringContainsString('info@allgemein-gmbh.example', $karte->filter('.wartende-bewerbung-empfaenger')->text());
        self::assertStringContainsString('Bewerbungsadresse nachgetragen', $karte->filter('.wartende-bewerbung-gruende')->text());
        self::assertCount(0, $karte->filter('form.aktion-uebernehmen'));

        $adresse = self::getContainer()->get(Bewerbungsadressen::class)->amTreffer($this->neu($bewerbung->getSichtung()));
        self::assertTrue($adresse->eigeneAngabe);
        self::assertSame('info@allgemein-gmbh.example', $adresse->wirksam());
        self::assertSame(1, $versand->adresseNachgetragen(), 'die wartende Bewerbung läuft weiter (#325)');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neuBewerbung($bewerbung)->getZustand());
    }

    public function testUebernehmenOhneFreigabeErgibt404(): void
    {
        $anna = $this->anmelden(Versandmodus::Aus, freigegeben: false);
        $sichtung = $this->treffer($anna, 'Muster GmbH');

        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/bewerbungsadresse/uebernehmen', ['_token' => 'x', 'adresse' => 'info@muster.example']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testDerAusSchalterAufDerSeiteWirktSofort(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertStringContainsString('Versand: Echt', $crawler->filter('.automatisch-versand')->text());
        $this->client->submit($crawler->filter('form.automatisch-aus')->form());

        self::assertResponseRedirects('/bewerbungen#automatisch-bewerben', 303);
        self::assertSame(Versandmodus::Aus, $this->em()->find(Jobsuchender::class, $anna->getId())?->getVersand());
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('form.automatisch-aus'));
        self::assertCount(1, $crawler->filter('.automatisch-aus-hinweis'));
    }

    public function testIstDieTagesmailAusWeistDerSchalterDaraufHin(): void
    {
        $anna = $this->anmelden(Versandmodus::Aus);

        foreach (['/einstellungen' => '#versand .versand-ohne-tagesmail', '/bewerbungen' => '#automatisch-bewerben .versand-ohne-tagesmail'] as $seite => $hinweis) {
            $crawler = $this->client->request('GET', $seite);
            self::assertCount(1, $crawler->filter($hinweis), $seite);
            self::assertStringContainsString('Deine Tagesmail ist aus', $crawler->filter($hinweis)->text());
            self::assertSame('/einstellungen#tagesmail', $crawler->filter($hinweis.' a')->attr('href'), $seite);
        }

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->tagesmailEinschalten(new \DateTimeImmutable(self::JETZT));
        $konto->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        foreach (['/einstellungen', '/bewerbungen'] as $seite) {
            $crawler = $this->client->request('GET', $seite);
            self::assertCount(0, $crawler->filter('.versand-ohne-tagesmail'), $seite.': bei eingeschalteter Tagesmail kein Hinweis');
        }
    }

    public function testOhneKandidatenprofilNenntDieSeiteWarumNichtsVorbereitetWird(): void
    {
        $this->anmelden(Versandmodus::Probelauf);

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertStringContainsString('Kandidatenprofil', $crawler->filter('.automatisch-gesperrt')->text());
    }

    /**
     * #344, Regel 1 und 8: „Merken“ stößt nichts an; bei eingeschaltetem Versand steht daran, dass sich der Jobfinder ab
     * der Schwelle trotzdem bewirbt. „Bewerben“ beschreibt, was passiert, im Probelauf mit dem Hinweis auf die eigene
     * Adresse.
     */
    public function testMerkenUndBewerbenBeschreibenSichInListeUndDetailansicht(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $sichtung = $this->treffer($anna, 'Wunsch GmbH');

        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSame('ab Score 75 bewirbt sich der Jobfinder trotzdem', $crawler->filter('#treffer-'.$sichtung->getId().' .merken-hinweis')->text());
        self::assertSame('Probelauf: geprüft an deine eigene Adresse', $crawler->filter('#treffer-'.$sichtung->getId().' .bewerben-hinweis')->text());
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertStringContainsString('„Gemerkt“ startet selbst keine Bewerbung, ab Score 75 bewirbt sich der Jobfinder aber trotzdem', $crawler->filter('.detail-merken-hinweis')->text());
        self::assertStringContainsString('Probelauf: Die Mail geht nur an deine eigene Adresse.', $crawler->filter('#detail-bewerben-hinweis')->text());

        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('#treffer-'.$sichtung->getId().' form.aktion-merken')->form());
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class), 'Merken stößt nichts an');
        self::assertSame(Bewerbungsstand::Interessant, $this->em()->find(Sichtung::class, $sichtung->getId())?->getBewerbungsstand());

        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->versandSchalten(Versandmodus::Aus, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $andere = $this->treffer($anna, 'Andere GmbH');
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('.merken-hinweis'), 'bei „Aus“ kein Hinweis');
        self::assertStringContainsString('Versand aus', $crawler->filter('#treffer-'.$andere->getId().' .bewerben-hinweis')->text());
        $crawler = $this->client->request('GET', '/treffer/'.$andere->getId());
        self::assertCount(0, $crawler->filter('.detail-merken-hinweis'));
    }

    /**
     * #344, Regel 3 und 8: „Bewerben“ aus der Trefferliste stößt die Vorbereitung sofort an und geht mit Filtern zurück
     * zur Liste; die Meldung nennt den Probelauf. Danach steht statt des Knopfs „Bewerbung angestoßen“, und die
     * Detailansicht bietet „Stoppen“.
     */
    public function testBewerbenAusDerTrefferlisteStoesstSofortAn(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $sichtung = $this->treffer($anna, 'Wunsch GmbH');

        $crawler = $this->client->request('GET', '/?stand=alle');
        $this->client->submit($crawler->filter('#treffer-'.$sichtung->getId().' form.aktion-bewerben')->form());

        self::assertResponseRedirects('/?stand=alle', 303);
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class), 'sofort angestoßen');
        $gespeichert = $this->em()->find(Sichtung::class, $sichtung->getId()) ?? self::fail();
        $this->em()->refresh($gespeichert);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $gespeichert->getBewerbenGewuenschtAm());
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand(), 'der Stand bleibt');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Probelauf: Die Mail geht nur an deine eigene Adresse, an keine Firma.', $crawler->filter('.hinweis.erfolg')->text());
        self::assertSame('Bewerbung angestoßen', $crawler->filter('#treffer-'.$sichtung->getId().' .aktion-bewerben-laeuft')->text());
        self::assertCount(0, $crawler->filter('#treffer-'.$sichtung->getId().' form.aktion-bewerben'));

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertCount(1, $crawler->filter('form.automatische-bewerbung-stoppen'));
        $this->client->submit($crawler->filter('form.automatische-bewerbung-stoppen')->form());
        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#automatische-bewerbung', 303);
        $gespeichert = $this->em()->find(Sichtung::class, $sichtung->getId()) ?? self::fail();
        $this->em()->refresh($gespeichert);
        self::assertNotNull($gespeichert->getBewerbungGestopptAm());
        self::assertNull($gespeichert->getBewerbenGewuenschtAm());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Diese Bewerbung geht nicht raus', $crawler->filter('.automatische-bewerbung-gestoppt')->text());
        self::assertCount(1, $crawler->filter('form.detail-bewerben'), '„Bewerben“ startet sie wieder');
    }

    /**
     * #344, Prüfung: Bei einem Treffer, dessen Stelle nicht mehr ausgeschrieben ist, gibt es „Bewerben“ nicht, denn
     * vorbereitet und verschickt wird nur bei ausgeschriebener Stelle (§ 4.12, „Welche Treffer“, „Letzte Prüfung“).
     * Die Detailansicht sagt das; ein Aufruf von einer älteren Seite wird abgelehnt, ohne Wunsch und ohne Anstoß.
     */
    public function testBewerbenGibtEsNichtBeiNichtMehrAusgeschriebenerStelle(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);
        $sichtung = $this->treffer($anna, 'Vorbei GmbH');
        $alteSeite = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $formular = $alteSeite->filter('form.detail-bewerben')->form();
        $stelle = $this->em()->find(Stelle::class, $sichtung->getStelle()->getId()) ?? self::fail();
        $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-12-29 10:00:00'));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertCount(0, $crawler->filter('form.detail-bewerben'));
        self::assertSame(BewerbenController::MELDUNG_NICHT_AUSGESCHRIEBEN, $crawler->filter('.detail-bewerben-nicht-ausgeschrieben')->text());
        self::assertCount(0, $crawler->filter('.detail-merken-hinweis'), 'ab der Schwelle bewirbt sich der Jobfinder hier auch nicht');
        $crawler = $this->client->request('GET', '/?stand=alle&nicht_mehr_ausgeschrieben=1');
        self::assertCount(1, $crawler->filter('#treffer-'.$sichtung->getId()));
        self::assertCount(0, $crawler->filter('#treffer-'.$sichtung->getId().' form.aktion-bewerben'));
        self::assertCount(1, $crawler->filter('#treffer-'.$sichtung->getId().' form.aktion-merken'));
        self::assertCount(0, $crawler->filter('#treffer-'.$sichtung->getId().' .merken-hinweis'));

        $this->client->submit($formular);

        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#automatische-bewerbung', 303);
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class));
        $gespeichert = $this->em()->find(Sichtung::class, $sichtung->getId()) ?? self::fail();
        $this->em()->refresh($gespeichert);
        self::assertNull($gespeichert->getBewerbenGewuenschtAm());
        $crawler = $this->client->followRedirect();
        self::assertSame(BewerbenController::MELDUNG_NICHT_AUSGESCHRIEBEN, $crawler->filter('.hinweis.fehler')->text());
        self::assertCount(0, $crawler->filter('.hinweis.erfolg'));
    }

    /**
     * #344, Regel 6: Ist die Tagesgrenze erreicht, sagt die Meldung nach „Bewerben“, dass die Bewerbung morgen als Erste
     * rausgeht.
     */
    public function testBewerbenBeiErreichterTagesgrenzeSagtEsInDerMeldung(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->bewerbungsgrenzenAendern(75, 1);
        $this->em()->flush();
        $schon = $this->treffer($anna, 'Schon GmbH');
        $bewerbung = new AutomatischeBewerbung($this->em()->find(Sichtung::class, $schon->getId()) ?? self::fail(), new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($bewerbung);
        $this->em()->flush();
        self::getContainer()->get(AutomatischeBewerbungRepository::class)->versandVermerken($bewerbung, AutomatischeBewerbungZustand::WirdVorbereitet, false, new \DateTimeImmutable(self::JETZT));
        $sichtung = $this->treffer($anna, 'Wunsch GmbH');

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $this->client->submit($crawler->filter('form.detail-bewerben')->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#automatische-bewerbung', 303);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Deine Tagesgrenze ist heute erreicht; die Bewerbung geht morgen als Erste raus.', $crawler->filter('.hinweis.erfolg')->text());
    }

    /**
     * #344, Regel 9: Ist der Versand aus, führt „Bewerben“ zum Abschnitt „Anschreiben“ und sagt, dass nichts von selbst
     * rausgeht; ohne Freigabe genauso. Angestoßen und gespeichert wird nichts.
     */
    public function testBewerbenBeiVersandAusFuehrtZumAnschreiben(): void
    {
        $anna = $this->anmelden(Versandmodus::Aus);
        $sichtung = $this->treffer($anna, 'Wunsch GmbH');

        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('#treffer-'.$sichtung->getId().' form.aktion-bewerben')->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#anschreiben', 303);
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class));
        self::assertNull($this->em()->find(Sichtung::class, $sichtung->getId())?->getBewerbenGewuenschtAm());
        $crawler = $this->client->followRedirect();
        self::assertSame(BewerbenController::MELDUNG_NICHTS_VON_SELBST, $crawler->filter('.hinweis.fehler')->text());
    }

    public function testBewerbenOhneFreigabeFuehrtZumAnschreiben(): void
    {
        $anna = $this->anmelden(Versandmodus::Aus, freigegeben: false);
        $sichtung = $this->treffer($anna, 'Wunsch GmbH');

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $this->client->submit($crawler->filter('form.detail-bewerben')->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#anschreiben', 303);
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class));
        $crawler = $this->client->followRedirect();
        self::assertSame(BewerbenController::MELDUNG_NICHT_FREIGEGEBEN, $crawler->filter('.hinweis.fehler')->text());
    }

    /**
     * Ein freigegebenes, aber ruhendes Konto (wartend) führt „Bewerben“ ebenso zum Anschreiben; die Meldung nennt das
     * Ruhen statt einer fehlenden Freigabe. Der Hinweis am Knopf spricht ohne Freigabe oder beim Ruhen nicht vom Versand.
     */
    public function testBewerbenBeiRuhendemFreigegebenemKontoNenntDasRuhen(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt, zugelassen: false);
        $sichtung = $this->treffer($anna, 'Wunsch GmbH');

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertStringNotContainsString('Versand', $crawler->filter('#detail-bewerben-hinweis')->text());
        $this->client->submit($crawler->filter('form.detail-bewerben')->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#anschreiben', 303);
        self::assertNull($this->em()->find(Sichtung::class, $sichtung->getId())?->getBewerbenGewuenschtAm());
        $crawler = $this->client->followRedirect();
        self::assertSame(BewerbenController::MELDUNG_KONTO_RUHT, $crawler->filter('.hinweis.fehler')->text());
    }

    public function testHinweisAmKnopfOhneFreigabeSprichtNichtVomVersand(): void
    {
        $anna = $this->anmelden(Versandmodus::Aus, freigegeben: false);
        $sichtung = $this->treffer($anna, 'Wunsch GmbH');

        $crawler = $this->client->request('GET', '/');
        $hinweis = $crawler->filter('#bewerben-hinweis-'.$sichtung->getId())->text();
        self::assertStringNotContainsString('Versand aus', $hinweis);
        self::assertStringContainsString('Anschreiben', $hinweis);
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertStringNotContainsString('Versand', $crawler->filter('#detail-bewerben-hinweis')->text());
    }

    /**
     * #344, Regel 7: Ging an dieselbe Firma in den letzten 90 Tagen schon eine Bewerbung, kommt vor „Bewerben“ eine eigene
     * Seite (auch ohne JavaScript) mit Stelle und Datum. „Abbrechen“ ändert nichts, „Ja“ bewirbt mit Bestätigung.
     */
    public function testBewerbenFragtBeiFruehererBewerbungAnDieselbeFirmaNach(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);
        $frueher = $this->treffer($anna, 'Muster GmbH', titel: 'Frontend-Entwickler (m/w/d)');
        $gespeichert = $this->em()->find(Sichtung::class, $frueher->getId()) ?? self::fail();
        $gespeichert->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-12-20 10:00:00'));
        $this->em()->flush();
        $sichtung = $this->treffer($anna, 'Muster GmbH');

        $crawler = $this->client->request('GET', '/?stand=alle');
        $this->client->submit($crawler->filter('#treffer-'.$sichtung->getId().' form.aktion-bewerben')->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'/bewerben/firma?ziel=liste&stand=alle', 303);
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class), 'vor dem Ja nichts');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('20.12.2026', $crawler->filter('.bewerben-firma-datum')->text());
        self::assertSame('Frontend-Entwickler (m/w/d)', $crawler->filter('.bewerben-firma-stelle')->text());
        self::assertSame('/?stand=alle', $crawler->filter('.bewerben-firma-bestaetigen a.knopf')->attr('href'), 'Abbrechen führt ohne Änderung zurück');
        self::assertNull($this->em()->find(Sichtung::class, $sichtung->getId())?->getBewerbenGewuenschtAm());

        $this->client->submit($crawler->filter('form.bewerben-firma-bestaetigen')->form());

        self::assertResponseRedirects('/?stand=alle', 303);
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class));
        $nachher = $this->em()->find(Sichtung::class, $sichtung->getId()) ?? self::fail();
        $this->em()->refresh($nachher);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $nachher->getBewerbenGewuenschtAm());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $nachher->getFirmaBestaetigtAm());
    }

    public function testSchwelleUndTagesgrenzeInDenEinstellungen(): void
    {
        $anna = $this->anmelden(Versandmodus::Aus);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSame('75', $crawler->filter('#bewerbung_schwelle')->attr('value'));
        self::assertSame('5', $crawler->filter('#bewerbung_tagesgrenze')->attr('value'));
        $this->client->submit($crawler->filter('form.bewerbungsgrenzen')->form(['schwelle' => '80', 'tagesgrenze' => '3']));
        self::assertResponseRedirects('/einstellungen#versand', 303);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        self::assertSame(80, $konto->getBewerbungSchwelle());
        self::assertSame(3, $konto->getBewerbungTagesgrenze());

        // Die Grenzen selbst gelten: Schwelle 0 und 100, Tagesgrenze 1 und 50
        foreach ([['0', '1'], ['100', '50'], ['80', '3']] as [$schwelle, $tagesgrenze]) {
            $crawler = $this->client->request('GET', '/einstellungen');
            $this->client->submit($crawler->filter('form.bewerbungsgrenzen')->form(['schwelle' => $schwelle, 'tagesgrenze' => $tagesgrenze]));
            self::assertResponseRedirects('/einstellungen#versand', 303);
            $this->em()->clear();
            $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
            self::assertSame((int) $schwelle, $konto->getBewerbungSchwelle(), $schwelle.'/'.$tagesgrenze);
            self::assertSame((int) $tagesgrenze, $konto->getBewerbungTagesgrenze(), $schwelle.'/'.$tagesgrenze);
        }

        foreach ([['101', '3'], ['80', '0'], ['80', '51'], ['abc', '3'], ['-1', '3']] as [$schwelle, $tagesgrenze]) {
            $crawler = $this->client->request('GET', '/einstellungen');
            $token = $crawler->filter('form.bewerbungsgrenzen input[name="_token"]')->attr('value');
            $this->client->request('POST', '/einstellungen/bewerbungsgrenzen', ['_token' => $token, 'schwelle' => $schwelle, 'tagesgrenze' => $tagesgrenze]);
            self::assertResponseRedirects('/einstellungen#versand', 303);
            $this->em()->clear();
            $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
            self::assertSame(80, $konto->getBewerbungSchwelle(), $schwelle.'/'.$tagesgrenze);
            self::assertSame(3, $konto->getBewerbungTagesgrenze(), $schwelle.'/'.$tagesgrenze);
        }
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Nichts geändert', $crawler->filter('.flash-fehler, .flash.fehler, [class*="fehler"]')->text());
    }

    private function anmelden(Versandmodus $versand, bool $freigegeben = true, bool $zugelassen = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: $zugelassen);
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-28 09:00:00'));
        }
        $jobsuchender->versandSchalten($versand, new \DateTimeImmutable('2026-12-28 10:00:00'));
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $this->em()->persist(new Postfach($jobsuchender, 'anna@example.org', $verschluesselung->verschluesseln('geheim'), 'smtp.example.org', 465, new \DateTimeImmutable('2026-12-28 10:00:00')));
        $this->em()->flush();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function treffer(Jobsuchender $jobsuchender, string $firma, string $beschreibung = 'Wir suchen eine PHP-Entwicklerin.', ?string $link = null, string $titel = 'PHP-Entwickler (m/w/d)'): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle($firma, $titel, $am);
        $stelle->setBeschreibung($beschreibung);
        $this->em()->persist($stelle);
        if (null !== $link) {
            $anzeige = new Anzeige($stelle, 'ba', '10000-'.md5($firma), $am);
            $anzeige->setUrl($link);
            $this->em()->persist($anzeige);
        }
        $sichtung = new Sichtung($konto, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * Eine vorbereitete Bewerbung (#302): ohne Gründe versandfertig, sonst wartend; die Prüfsumme ist die des Texts der
     * Vorbereitung (MAILTEXT), ein anderer Text ist ein eigenes Anschreiben.
     *
     * @param list<Wartegrund> $gruende
     */
    private function bewerbung(Jobsuchender $jobsuchender, string $firma, array $gruende, string $text, ?string $beschreibung = null, ?string $link = null): AutomatischeBewerbung
    {
        $domain = strtolower(explode(' ', $firma)[0]);
        $sichtung = $this->treffer($jobsuchender, $firma, $beschreibung ?? \sprintf('Bitte senden Sie Ihre Bewerbung an jobs@%s.example.', $domain), $link);
        $am = new \DateTimeImmutable('2026-12-20 10:00:00');
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $anschreiben = new Anschreiben($sichtung, $am);
        $anschreiben->textAendern($verschluesselung->verschluesseln($text), $am);
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        $bewerbung->geschrieben(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), 4, 'Bewerbung als PHP-Entwickler (m/w/d)', false, false, $am);
        $maengel = [] === $gruende ? null : $verschluesselung->verschluesseln((string) json_encode(['Der Text nennt drei Jahre Symfony, der Lebenslauf belegt keine.']));
        $bewerbung->abschliessen($gruende, $maengel, $am);
        $this->em()->persist($anschreiben);
        $this->em()->persist($bewerbung);
        $this->em()->flush();

        return $bewerbung;
    }

    /**
     * Eine Bewerbung, die nur auf die Bewerbungsadresse wartet (#365), mit dem Stand der Suche für $grund: Die KI hat den
     * Anzeigentext gelesen (außer bei „Suche läuft“), dazu Originalanzeige und Webseite der Firma.
     */
    private function ohneAdresse(Jobsuchender $jobsuchender, string $grund): AutomatischeBewerbung
    {
        $firma = ['formular' => 'Formular GmbH', 'allgemeine_adresse' => 'Allgemein GmbH', 'suche_laeuft' => 'Suche GmbH', 'nicht_erreichbar' => 'Fern GmbH', 'nichts_gefunden' => 'Leer GmbH'][$grund];
        $domain = 'https://www.'.strtolower(explode(' ', $firma)[0]).'-gmbh.example/';
        $beschreibung = 'Wir suchen eine PHP-Entwicklerin.';
        $bewerbung = $this->bewerbung($jobsuchender, $firma, [Wartegrund::KeineBewerbungsadresse], self::MAILTEXT, beschreibung: $beschreibung, link: $domain.'stelle');
        $anzeige = $this->em()->getRepository(Anzeige::class)->findOneBy(['stelle' => $bewerbung->getSichtung()->getStelle()]) ?? self::fail();
        $am = new \DateTimeImmutable('2026-12-30 10:00:00');
        if ('suche_laeuft' !== $grund) {
            self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($beschreibung), Adressauswahl::gewaehlt(null, 'Keine Adresse.')));
        }
        $gelesen = static fn (?Adressfund $fund = null, ?string $formular = null): Webseitensuche => self::webseiteGelesen($domain, $am, $fund, $formular);
        $originalanzeigen = self::getContainer()->get(Originalanzeigenablage::class);
        $original = new Originalanzeige($domain.'stelle', $am, 'nicht_erreichbar' === $grund ? Abrufergebnis::Fehlgeschlagen : Abrufergebnis::Gelesen, new Adressergebnis([], false));
        if ('suche_laeuft' !== $grund) {
            $originalanzeigen->speichern($anzeige, $original);
        }
        $info = new Adressfund('info@allgemein-gmbh.example', Adresseinordnung::AndererZweck, 'Allgemein GmbH, Handelsregister HRB 1, info@allgemein-gmbh.example', false, Fundort::Webseite);
        self::getContainer()->get(Webseitenablage::class)->speichern($anzeige, match ($grund) {
            'formular' => $gelesen(null, $domain.'karriere/bewerben'),
            'allgemeine_adresse' => $gelesen($info),
            'suche_laeuft' => Webseitensuche::sucheOffen((int) $bewerbung->getSichtung()->getId(), $am),
            'nicht_erreichbar' => Webseitensuche::keineSeite(false, $am),
            default => $gelesen(),
        });
        $this->em()->flush();

        return $bewerbung;
    }

    /** Die Webseite der Firma ist abgerufen (eine Seite, Firmenname genannt), die KI fand keine Bewerbungsadresse (#365). */
    private static function webseiteGelesen(string $domain, \DateTimeImmutable $am, ?Adressfund $fund, ?string $formular): Webseitensuche
    {
        $funde = null === $fund ? [] : [$fund];

        return Webseitensuche::abrufOffen(1, $am, [$domain], false)
            ->abgerufen($am, [new Webseite($domain.'kontakt', Abrufergebnis::Gelesen, true)], new Adressergebnis($funde, false), null === $fund ? [] : [$fund->adresse => $domain.'kontakt'], $formular)
            ->mitAuswahl(Adressauswahl::gewaehlt(null, 'Keine Adresse zum Bewerben.'));
    }

    /** Für heute stehen Beginn (7:09:41) und der Abstand nach der vorigen Mail (14:07:12) fest (#333). */
    private function abstandFestlegen(Jobsuchender $jobsuchender): void
    {
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $konto->versandbeginnFestlegen(new \DateTimeImmutable('2026-12-30 07:09:41', new \DateTimeZone('Europe/Berlin')));
        $konto->naechstenVersandFestlegen(new \DateTimeImmutable('2026-12-30 14:07:12', new \DateTimeZone('Europe/Berlin')));
        $this->em()->flush();
    }

    private function neu(Sichtung $sichtung): Sichtung
    {
        $this->em()->clear();

        return $this->em()->find(Sichtung::class, $sichtung->getId()) ?? self::fail();
    }

    private function neuBewerbung(AutomatischeBewerbung $bewerbung): AutomatischeBewerbung
    {
        $this->em()->clear();

        return $this->em()->find(AutomatischeBewerbung::class, $bewerbung->getId()) ?? self::fail();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

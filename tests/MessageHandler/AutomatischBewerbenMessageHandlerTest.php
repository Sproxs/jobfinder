<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Anschreiben;
use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Message\AutomatischBewerben;
use App\MessageHandler\AutomatischBewerbenMessageHandler;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Repository\BewertungRepository;
use App\Service\Ansprechpartner\AnsprechpartnerAusAnzeige;
use App\Service\Ansprechpartner\Ansprechpartnerlauf;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Bewerbungsauswahl;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Hostdrossel;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use App\Service\Bewerbungsadresse\Originalanzeigenlauf;
use App\Service\Bewerbungsadresse\RobotsPruefung;
use App\Service\Bewerbungsadresse\Textlesungen;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\AdresswahlAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\TextwahlAttrappe;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Der Lauf des automatischen Bewerbens (Konzept § 4.12, #304) ruft je Lauf höchstens 100 Seiten der Firmen ab, und
 * zwar gemeinsam: die Abrufe vor dem Anstoßen (Bewerbungsauswahl) und die für die übrigen passenden Treffer
 * (Originalanzeigenlauf) zählen zusammen. Ohne Netz (SeitenabrufAttrappe).
 */
final class AutomatischBewerbenMessageHandlerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 14:00:00';
    private const string EINGESCHALTET = '2026-12-29 10:00:00';

    private SeitenabrufAttrappe $seiten;
    private AdresswahlAttrappe $wahl;
    private TextwahlAttrappe $textwahl;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->seiten = new SeitenabrufAttrappe();
        $this->wahl = new AdresswahlAttrappe();
        $this->textwahl = new TextwahlAttrappe();
        $this->seiten->seite = new AbgerufeneSeite('<p>Wir freuen uns auf dich.</p>', 'text/html', 'utf-8');
    }

    public function testHoechstens100AbrufeJeLauf(): void
    {
        self::assertSame(100, AutomatischBewerbenMessageHandler::HOECHSTENS_ABRUFE);
    }

    public function testAuswahlUndOriginalanzeigenTeilenSichDasLimitDesLaufs(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf);
        $this->treffer($anna, 'anna-95', 95);
        $this->treffer($anna, 'anna-90', 90);
        // Versand aus: nur Schritt 2 ruft für ihn ab
        $ben = $this->konto('ben@example.org', Versandmodus::Aus);
        $this->treffer($ben, 'ben-85', 85);
        $this->treffer($ben, 'ben-80', 80);
        $this->treffer($ben, 'ben-75', 75);

        $this->handler(3)(new AutomatischBewerben());

        self::assertSame([
            'https://anna-95.firma.example/stelle',
            'https://anna-90.firma.example/stelle',
            'https://ben-85.firma.example/stelle',
        ], $this->abgerufeneSeiten(), 'zwei Abrufe vor dem Anstoßen, danach bleibt für Schritt 2 nur einer');

        // Der nächste Lauf macht mit dem Rest weiter
        $this->seiten->urls = [];
        $this->handler(3)(new AutomatischBewerben());
        self::assertSame([
            'https://ben-80.firma.example/stelle',
            'https://ben-75.firma.example/stelle',
        ], $this->abgerufeneSeiten());
    }

    public function testVerbrauchtDieAuswahlDasLimitRuftSchritt2NichtsAb(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf);
        $this->treffer($anna, 'anna-95', 95);
        $this->treffer($anna, 'anna-90', 90);
        $this->treffer($anna, 'anna-85', 85);
        $ben = $this->konto('ben@example.org', Versandmodus::Aus);
        $this->treffer($ben, 'ben-99', 99);

        $this->handler(2)(new AutomatischBewerben());

        self::assertSame([
            'https://anna-95.firma.example/stelle',
            'https://anna-90.firma.example/stelle',
        ], $this->abgerufeneSeiten());
        self::assertEquals(2, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM automatische_bewerbung'), 'der dritte Treffer wird erst beim nächsten Lauf angestoßen');
    }

    /**
     * Entscheidung des PO vom 30.12.2026 (Korrektur zu #300): Auch für passende Treffer eines Kontos mit Versand „Aus“
     * wählt die KI im Lauf unter den Adressen der Originalanzeige, wie der Abruf.
     */
    public function testDieKiWaehltAuchFuerKontenMitVersandAus(): void
    {
        $this->seiten->seite = new AbgerufeneSeite('<p>Bewerbungen an jobs@firma.example.</p>', 'text/html', 'utf-8');
        $ben = $this->konto('ben@example.org', Versandmodus::Aus);
        $this->treffer($ben, 'ben-85', 85);

        $this->handler(3)(new AutomatischBewerben());

        self::assertSame(['https://ben-85.firma.example/stelle'], $this->abgerufeneSeiten());
        self::assertCount(1, $this->wahl->aufrufe, 'die KI-Auswahl läuft trotz Versand „Aus“');
        self::assertSame($ben->getId(), $this->wahl->aufrufe[0][0]->getJobsuchender()->getId());
    }

    /**
     * #326: Schon eingelesene passende Treffer liest die KI im Lauf nach, je Anzeige einmal (F5). Die Auswahl kommt
     * zuerst: innerhalb eines Kontos mit Versand „Interessant“ zuerst und danach der höhere Score; erst danach liest der
     * Schritt „Ansprechpartner“ (#331) die übrigen (Ben mit 85 nach Annas 80). Solange die KI liest, wird die
     * Originalanzeige nicht abgerufen, die Bewerbung aber schon vorbereitet.
     */
    public function testDieKiLiestSchonEingeleseneTrefferNachInteressantZuerstUndJeAnzeigeEinmal(): void
    {
        $this->textwahl->auswahl = Adressauswahl::offen(1, new \DateTimeImmutable(self::JETZT));
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf);
        $this->treffer($anna, 'anna-80', 80);
        $this->treffer($anna, 'anna-90', 90);
        $this->treffer($anna, 'anna-60', 60, Bewerbungsstand::Interessant);
        $ben = $this->konto('ben@example.org', Versandmodus::Aus);
        $this->treffer($ben, 'ben-85', 85);

        $this->handler(10)(new AutomatischBewerben());

        $gelesen = array_map(static fn (array $aufruf): string => $aufruf[0]->getStelle()->getFirma(), $this->textwahl->aufrufe);
        self::assertSame(['Firma anna-60', 'Firma anna-90', 'Firma anna-80', 'Firma ben-85'], $gelesen);
        self::assertSame([], $this->abgerufeneSeiten(), 'solange die KI liest, keine Originalanzeige');
        self::assertEquals(3, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM automatische_bewerbung'), 'Annas Bewerbungen sind schon angestoßen');

        $this->textwahl->aufrufe = [];
        $this->handler(10)(new AutomatischBewerben());
        self::assertSame([], $this->textwahl->aufrufe, 'je Anzeige einmal');
    }

    /**
     * F13 (#331, Entscheidung des PO vom 01.01.2027): Das Vorbereiten wartet nicht auf die Ansprechpartner. Die Auswahl
     * läuft vor dem Schritt „Ansprechpartner“, und ist das halbe Tageslimit für Anschreiben schon verbraucht, liest die KI
     * nur wegen der Ansprechpartner nicht mehr (hier: die Bewerbung), der passende Treffer wird trotzdem gelesen und
     * vorbereitet.
     */
    public function testDasVorbereitenWartetNichtAufDieAnsprechpartner(): void
    {
        $this->textwahl->auswahl = Adressauswahl::gewaehlt(null, 'Keine eindeutige.', personen: []);
        $this->textwahl->nurWegenAnsprechpartnernErlaubt = false;
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf);
        $this->treffer($anna, 'anna-beworben', 90, Bewerbungsstand::Beworben);
        $this->treffer($anna, 'anna-90', 90);

        $this->handler(10)(new AutomatischBewerben());

        $gelesen = array_map(static fn (array $aufruf): string => $aufruf[0]->getStelle()->getFirma(), $this->textwahl->aufrufe);
        self::assertSame(['Firma anna-90'], $gelesen, 'nur das Lesen für die Adresse, nicht das nur wegen der Ansprechpartner');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM automatische_bewerbung'), 'die Bewerbung ist angestoßen');
    }

    /**
     * F13 und Entscheidung des PO vom 01.01.2027 (Frage 1, „der Schritt läuft nach der Auswahl“): Nennt der Text nach
     * den Regeln schon eine Bewerbungsadresse und ist das halbe Tageslimit frei, liest die KI nur wegen der
     * Ansprechpartner, und zwar erst im Schritt „Ansprechpartner“: Die Vorbereitung ist dann schon angestoßen.
     */
    public function testBeiAdresseNachDenRegelnLiestDieKiErstNachDemAnstossen(): void
    {
        $this->textwahl->auswahl = Adressauswahl::gewaehlt(null, 'Keine eindeutige.', personen: []);
        $this->textwahl->nurWegenAnsprechpartnernErlaubt = true;
        $angestossenBeimLesen = [];
        $this->textwahl->beimWaehlen = function () use (&$angestossenBeimLesen): void {
            $angestossenBeimLesen[] = \count($this->em()->getConnection()->fetchFirstColumn('SELECT id FROM automatische_bewerbung'));
        };
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf);
        $this->treffer($anna, 'anna-90', 90, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.');

        $this->handler(10)(new AutomatischBewerben());

        self::assertSame([1], $angestossenBeimLesen, 'genau eine Lesung, und die erst, nachdem die Vorbereitung angestoßen ist');
    }

    /**
     * #333: Bewerbungen, die nur auf eine Bewerbungsadresse warten, macht weiter der Lauf alle 15 Minuten wieder
     * versandfertig (#325), nicht die Prüfung jede Minute (BewerbungenVerschicken).
     */
    public function testDerLaufMachtNurAufDieAdresseWartendeWiederVersandfertig(): void
    {
        $anna = $this->konto('anna@example.org', Versandmodus::Probelauf);
        $bewerbung = $this->wartendeOhneAdresse($anna, 'Bitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.');

        $this->handler(3)(new AutomatischBewerben());

        $this->em()->clear();
        $danach = $this->em()->find(AutomatischeBewerbung::class, $bewerbung->getId()) ?? self::fail();
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $danach->getZustand());
        self::assertSame([], $danach->getGruende());
    }

    private function handler(int $hoechstensAbrufe): AutomatischBewerbenMessageHandler
    {
        $container = self::getContainer();
        $uhr = new MockClock(self::JETZT);
        $drossel = new Hostdrossel($uhr);
        $textlesungen = new Textlesungen($this->textwahl, $container->get(Textlesungsablage::class), $container->get(OffeneAdressauswahlen::class), $container->get(Bewerbungsadressenablage::class), $container->get(AnsprechpartnerAusAnzeige::class), new NullLogger());
        $abruf = new Originalanzeigenabruf(
            $this->seiten,
            new RobotsPruefung($this->seiten, $drossel),
            $drossel,
            new Bewerbungsadresssuche(),
            $container->get(Bewerbungsadressenablage::class),
            $container->get(Originalanzeigenablage::class),
            $this->wahl,
            $textlesungen,
            $uhr,
            new NullLogger(),
        );
        $auswahl = new Bewerbungsauswahl(
            $this->em(),
            $container->get(AutomatischeBewerbungRepository::class),
            $container->get(AnschreibenRepository::class),
            $container->get(BewertungRepository::class),
            $container->get(Bewerbungsvorbereitung::class),
            $abruf,
            $container->get(Bewerbungsadressen::class),
            $container->get(MessageBusInterface::class),
            $uhr,
            new NullLogger(),
        );

        return new AutomatischBewerbenMessageHandler(
            new Ansprechpartnerlauf($textlesungen, $this->em(), $container->get(BewertungRepository::class)),
            $auswahl,
            new Originalanzeigenlauf($abruf, $this->em(), $container->get(BewertungRepository::class)),
            $container->get(AutomatischeBewerbungVersand::class),
            new NullLogger(),
            $hoechstensAbrufe,
        );
    }

    /**
     * @return list<string>
     */
    private function abgerufeneSeiten(): array
    {
        return array_values(array_filter($this->seiten->urls, static fn (string $url): bool => !str_ends_with($url, '/robots.txt')));
    }

    private function konto(string $email, Versandmodus $versand): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-28 10:00:00'));
        $jobsuchender->versandSchalten($versand, new \DateTimeImmutable(self::EINGESCHALTET));
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function treffer(Jobsuchender $jobsuchender, string $name, int $score, ?Bewerbungsstand $stand = null, string $beschreibung = 'Wir freuen uns auf dich.'): void
    {
        $am = new \DateTimeImmutable('2026-12-30 09:00:00');
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle('Firma '.$name, 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung($beschreibung, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ba-'.$name, $am);
        $anzeige->setUrl('https://'.$name.'.firma.example/stelle');
        $this->seiten->proUrl['https://'.$name.'.firma.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $sichtung = new Sichtung($konto, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (null !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        // „Gemerkt“ allein zählt seit #344 nur ab der Schwelle; Vorrang und kein Mindest-Score gelten mit dem Wunsch „Bewerben“
        if (Bewerbungsstand::Interessant === $stand) {
            $sichtung->bewerbenWuenschen($am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->persist(new Bewertung($sichtung, Bewertungsantwort::pruefen([
            'score' => $score, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => [],
        ]), 'claude-haiku-5-5', 1, $am));
        $this->em()->flush();
    }

    /**
     * Eine geprüfte Bewerbung, die nur mit „Keine Bewerbungsadresse“ wartet; der Text der Stelle nennt inzwischen eine.
     */
    private function wartendeOhneAdresse(Jobsuchender $jobsuchender, string $beschreibung): AutomatischeBewerbung
    {
        $am = new \DateTimeImmutable('2026-12-20 10:00:00');
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($konto, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $text = 'Sehr geehrte Damen und Herren, ich bewerbe mich.';
        $anschreiben = new Anschreiben($sichtung, $am);
        $anschreiben->textAendern(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln($text), $am);
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        $bewerbung->geschrieben(Bewerbungsvorbereitung::pruefsumme($text), 4, 'Bewerbung als PHP-Entwickler', false, false, $am);
        $bewerbung->abschliessen([Wartegrund::KeineBewerbungsadresse], null, $am);
        foreach ([$stelle, $sichtung, $anschreiben, $bewerbung] as $neu) {
            $this->em()->persist($neu);
        }
        $this->em()->flush();

        return $bewerbung;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Message\AutomatischBewerben;
use App\Message\AutomatischeBewerbungAnstossen;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\Message\BewerbungenVerschicken;
use App\MessageHandler\AutomatischBewerbenMessageHandler;
use App\MessageHandler\AutomatischeBewerbungAnstossenMessageHandler;
use App\MessageHandler\AutomatischeBewerbungVorbereitenMessageHandler;
use App\MessageHandler\BewerbungenVerschickenMessageHandler;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Bewerben;
use App\Service\AutomatischeBewerbung\Bewerbungsauswahl;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Postfach\Bewerbungsmailversand;
use App\Service\Sichtung\Bewerbungsstandwechsel;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\Namensaufloesung;
use App\Tests\AsyncNachrichten;
use App\Tests\BewerbungsmailversandAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\NamensaufloesungAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\Webseitenfund;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Auswahl der Treffer für das automatische Bewerben (Konzept § 4.12, #304, #325, #344): Treffer bei „Neu“ und „Gemerkt“
 * mit Score ab der Schwelle des Jobsuchenden, die von vor dem Einschalten des Versands nur mit Bewerbungsadresse, und
 * alle mit Wunsch „Bewerben“, diese zuerst, danach nach Score (Festlegung 6), alte und neue zusammen. Vorbereitet wird ohne Tagesgrenze; ruhende, nicht freigegebene Konten und Konten mit
 * ausgeschaltetem Versand bekommen nichts.
 */
final class BewerbungsauswahlTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 14:00:00';
    private const string EINGESCHALTET = '2026-12-29 10:00:00';
    private const string BESCHREIBUNG_MUSTER = "Wir suchen eine PHP-Entwicklerin.\nBitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.";
    private const string MAILTEXT = "Sehr geehrte Damen und Herren,\n\nich arbeite seit 2015 mit PHP.\n\nMit freundlichen Grüßen\nErika Musterfrau";

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
    }

    public function testNeueTrefferAbDemEinschaltenMitScoreAbSchwelleUndAlleMitWunschInDieserReihenfolge(): void
    {
        $anna = $this->konto();
        $vorher = $this->treffer($anna, 'Vorher GmbH', '2026-12-28 10:00:00', score: 95);
        $neu80 = $this->treffer($anna, 'Achtzig GmbH', '2026-12-29 12:00:00', score: 80);
        $neu90 = $this->treffer($anna, 'Neunzig GmbH', '2026-12-30 09:00:00', score: 90);
        $neu74 = $this->treffer($anna, 'Knapp GmbH', '2026-12-30 09:00:00', score: 74);
        $neuOhneScore = $this->treffer($anna, 'Unbewertet GmbH', '2026-12-30 09:00:00');
        $neu75 = $this->treffer($anna, 'Grenze GmbH', '2026-12-30 09:00:00', score: 75);
        $wunschAlt = $this->treffer($anna, 'Alt AG', '2026-11-01 10:00:00', score: 20, stand: Bewerbungsstand::Interessant, bewerben: true);
        $wunschOhneScore = $this->treffer($anna, 'Wunsch AG', '2026-11-02 10:00:00', bewerben: true);
        $gemerkt85 = $this->treffer($anna, 'Gemerkt GmbH', '2026-12-30 09:00:00', score: 85, stand: Bewerbungsstand::Interessant);
        $gemerkt20 = $this->treffer($anna, 'Gemerkt AG', '2026-12-30 09:00:00', score: 20, stand: Bewerbungsstand::Interessant);
        $this->treffer($anna, 'Verworfen AG', '2026-12-30 09:00:00', score: 99, stand: Bewerbungsstand::Verworfen);
        $this->treffer($anna, 'Beworben AG', '2026-12-30 09:00:00', score: 99, stand: Bewerbungsstand::Beworben);
        $schonVorbereitet = $this->treffer($anna, 'Schon AG', '2026-12-30 09:00:00', score: 99);
        $this->em()->persist(new AutomatischeBewerbung($schonVorbereitet, new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();

        $ausgewaehlt = $this->ids($this->auswahl()->auswaehlen());

        self::assertSame([$wunschAlt->getId(), $wunschOhneScore->getId(), $neu90->getId(), $gemerkt85->getId(), $neu80->getId(), $neu75->getId()], $ausgewaehlt, 'Wunsch „Bewerben“ zuerst (nach Score, ohne Score zuletzt), dann neue und gemerkte ab Schwelle nach Score; ohne: vor dem Einschalten, unter 75, ohne Bewertung, andere Stände, schon vorbereitet');
        self::assertNotContains($gemerkt20->getId(), $ausgewaehlt, 'gemerkt unter der Schwelle: nur „Bewerben“ startet');
        self::assertNotContains($vorher->getId(), $ausgewaehlt);
        self::assertNotContains($neu74->getId(), $ausgewaehlt);
        self::assertNotContains($neuOhneScore->getId(), $ausgewaehlt);
    }

    public function testAeltereTrefferKommenMitBewerbungsadresseInFrageOhneNicht(): void
    {
        $anna = $this->konto();
        $imText = $this->treffer($anna, 'Text GmbH', '2026-12-01 10:00:00', score: 90, beschreibung: self::BESCHREIBUNG_MUSTER);
        $eigene = $this->treffer($anna, 'Eigen GmbH', '2026-12-01 10:00:00', score: 85);
        $eigene->bewerbungsadresseSetzen(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('jobs@eigen.example'), new \DateTimeImmutable(self::JETZT));
        $ohneAdresse = $this->treffer($anna, 'Ohne GmbH', '2026-12-01 10:00:00', score: 95);
        $entfernt = $this->treffer($anna, 'Entfernt GmbH', '2026-12-01 10:00:00', score: 95, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@entfernt.example.');
        $entfernt->bewerbungsadresseSetzen(null, new \DateTimeImmutable(self::JETZT));
        $unterSchwelle = $this->treffer($anna, 'Knapp GmbH', '2026-12-01 10:00:00', score: 74, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@knapp.example.');
        $weg = $this->treffer($anna, 'Weg GmbH', '2026-12-01 10:00:00', score: 95, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@weg.example.');
        $weg->getStelle()->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-12-30 10:00:00'));
        $verworfen = $this->treffer($anna, 'Verworfen GmbH', '2026-12-01 10:00:00', score: 95, stand: Bewerbungsstand::Verworfen, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@verworfen.example.');
        $this->em()->flush();

        $ausgewaehlt = $this->ids($this->auswahl()->auswaehlen());

        self::assertSame([$imText->getId(), $eigene->getId()], $ausgewaehlt, 'ältere Treffer nur mit Bewerbungsadresse, erkannt oder eigene Angabe (F8)');
        foreach ([$ohneAdresse, $entfernt, $unterSchwelle, $weg, $verworfen] as $nicht) {
            self::assertNotContains($nicht->getId(), $ausgewaehlt);
        }

        // Neue Treffer werden wie bisher auch ohne Adresse vorbereitet
        $neuOhne = $this->treffer($anna, 'Neu GmbH', '2026-12-30 09:00:00', score: 80);
        self::assertContains($neuOhne->getId(), $this->ids($this->auswahl()->auswaehlen()));
    }

    public function testAeltereTrefferWerdenVorbereitetSobaldSieEineBewerbungsadresseHaben(): void
    {
        $anna = $this->konto();
        $treffer = $this->treffer($anna, 'Spaeter GmbH', '2026-12-01 10:00:00', score: 90);

        $this->lauf();
        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        self::assertNull($repository->vonSichtung($this->neu($treffer)), 'ohne Adresse nicht vorbereitet');

        $sichtung = $this->neu($treffer);
        $sichtung->bewerbungsadresseSetzen(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('jobs@spaeter.example'), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->lauf();

        self::assertNotNull($repository->vonSichtung($this->neu($treffer)), 'mit eingetragener Adresse beim nächsten Lauf vorbereitet');
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    /**
     * #327 mit E6: Ein älterer Treffer von vor dem Einschalten wird vorbereitet, sobald die Webseite der Firma eine
     * Bewerbungsadresse ergab (nachdem die KI den Anzeigentext gelesen und nichts gefunden hat).
     */
    public function testAeltereTrefferMitAdresseVonDerWebseiteDerFirmaKommenInFrage(): void
    {
        $anna = $this->konto();
        $text = 'Wir suchen eine PHP-Entwicklerin.';
        $treffer = $this->treffer($anna, 'Webseite GmbH', '2026-12-01 10:00:00', score: 90, beschreibung: $text);
        $anzeige = new Anzeige($treffer->getStelle(), 'ba', 'ba-327', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->persist($anzeige);
        self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), Adressauswahl::gewaehlt(null, 'Keine Adresse.')));
        $this->em()->flush();
        self::assertNotContains($treffer->getId(), $this->ids($this->auswahl()->auswaehlen()), 'ohne Adresse nicht');

        self::getContainer()->get(Webseitenablage::class)->speichern($anzeige, Webseitenfund::gewaehlt('bewerbung@webseite-gmbh.example'));
        $this->em()->flush();

        self::assertContains($treffer->getId(), $this->ids($this->auswahl()->auswaehlen()));
    }

    public function testAlteUndNeueTrefferInEinerReihenfolgeWunschZuerstDannScore(): void
    {
        $anna = $this->konto();
        $alt95 = $this->treffer($anna, 'Alt95 GmbH', '2026-12-01 10:00:00', score: 95, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@alt95.example.');
        $neu80 = $this->treffer($anna, 'Neu80 GmbH', '2026-12-30 09:00:00', score: 80);
        $alt85 = $this->treffer($anna, 'Alt85 GmbH', '2026-12-01 10:00:00', score: 85, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@alt85.example.');
        $neu90 = $this->treffer($anna, 'Neu90 GmbH', '2026-12-30 09:00:00', score: 90);
        $wunsch = $this->treffer($anna, 'Wunsch AG', '2026-11-01 10:00:00', score: 30, stand: Bewerbungsstand::Interessant, bewerben: true);

        self::assertSame(
            [$wunsch->getId(), $alt95->getId(), $neu90->getId(), $alt85->getId(), $neu80->getId()],
            $this->ids($this->auswahl()->auswaehlen()),
        );
    }

    public function testDieTagesgrenzeGiltFuerAlteUndNeueZusammen(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $anna->bewerbungsgrenzenAendern(75, 2);
        $this->em()->flush();
        $this->postfachUndLebenslauf($anna);
        $alt95 = $this->treffer($anna, 'Alt GmbH', '2026-12-01 10:00:00', score: 95, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@alt.example.');
        $neu80 = $this->treffer($anna, 'Achtzig GmbH', '2026-12-30 09:00:00', score: 80, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@achtzig.example.');
        $neu90 = $this->treffer($anna, 'Neunzig GmbH', '2026-12-30 09:00:00', score: 90, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@neunzig.example.');

        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();

        $empfaenger = array_map(static fn (array $m): string => $m['mail']->getTo()[0]->getAddress(), $mailserver->mails);
        self::assertSame(['jobs@alt.example', 'jobs@neunzig.example'], $empfaenger, 'höchstens 2 am Tag, der ältere Treffer mit höherem Score zuerst');
        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $repository->vonSichtung($this->neu($neu80))?->getZustand(), 'der dritte wartet auf den nächsten Tag');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $repository->vonSichtung($this->neu($alt95))?->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $repository->vonSichtung($this->neu($neu90))?->getZustand());
    }

    public function testDieSchwelleStelltDerJobsuchendeEin(): void
    {
        $anna = $this->konto();
        $anna->bewerbungsgrenzenAendern(60, 5);
        $this->em()->flush();
        $sechzig = $this->treffer($anna, 'Sechzig GmbH', '2026-12-30 09:00:00', score: 60);
        $this->treffer($anna, 'Fuenfzig GmbH', '2026-12-30 09:00:00', score: 59);

        self::assertSame([$sechzig->getId()], $this->ids($this->auswahl()->auswaehlen()));
    }

    public function testNichtMehrAusgeschriebeneStellenNicht(): void
    {
        $anna = $this->konto();
        $treffer = $this->treffer($anna, 'Weg GmbH', '2026-12-30 09:00:00', score: 90);
        $treffer->getStelle()->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-12-30 10:00:00'));
        $this->em()->flush();

        self::assertSame([], $this->auswahl()->auswaehlen());
    }

    public function testDerLaufStoesstJedeVorbereitungAnOhneTagesgrenze(): void
    {
        $anna = $this->konto();
        $anna->bewerbungsgrenzenAendern(75, 2);
        $this->em()->flush();
        $treffer = [];
        for ($i = 1; $i <= 4; ++$i) {
            $treffer[] = $this->treffer($anna, 'Firma '.$i, '2026-12-30 09:00:00', score: 80 + $i);
        }

        $this->lauf();

        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        foreach ($treffer as $sichtung) {
            self::assertNotNull($repository->vonSichtung($this->neu($sichtung)), 'alle vier werden vorbereitet, die Tagesgrenze 2 gilt nur für den Versand');
        }
        self::assertCount(4, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));

        // Ein zweiter Lauf stößt nichts doppelt an
        $this->lauf();
        self::assertCount(4, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    public function testAuchBeimErreichtenTageslimitDerKiWirdAngestossenDerRestFolgtAmNaechstenTag(): void
    {
        self::getContainer()->set(Llm::class, $this->llmBauen(new LlmAnbieterAttrappe(), standardTageslimitAnschreiben: 0));
        $anna = $this->konto();
        $treffer = $this->treffer($anna, 'Firma GmbH', '2026-12-30 09:00:00', score: 90);

        $this->lauf();
        $this->workerArbeitet();

        $bewerbung = self::getContainer()->get(AutomatischeBewerbungRepository::class)->vonSichtung($this->neu($treffer));
        self::assertNotNull($bewerbung);
        self::assertNotNull($bewerbung->getTageslimitErreichtAm(), 'angehalten, am nächsten Tag geht es von selbst weiter (AutomatischeBewerbungenFortsetzen)');
    }

    public function testOhneVersandRuhendeUndNichtFreigegebeneKontenBekommenNichts(): void
    {
        $aus = $this->konto('aus@example.org', Versandmodus::Aus);
        $this->treffer($aus, 'Aus GmbH', '2026-12-30 09:00:00', score: 90, stand: Bewerbungsstand::Interessant);

        $nichtFreigegeben = $this->konto('nicht@example.org', freigegeben: false);
        $this->treffer($nichtFreigegeben, 'Nicht GmbH', '2026-12-30 09:00:00', score: 90, stand: Bewerbungsstand::Interessant);

        $loeschfrist = $this->konto('loesch@example.org');
        $loeschfrist->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->treffer($loeschfrist, 'Loesch GmbH', '2026-12-30 09:00:00', score: 90, stand: Bewerbungsstand::Interessant);

        $wartend = $this->konto('wartend@example.org', zugelassen: false);
        self::assertTrue($wartend->istWartend());
        $this->treffer($wartend, 'Wartend GmbH', '2026-12-30 09:00:00', score: 90, stand: Bewerbungsstand::Interessant);

        self::assertSame([], $this->auswahl()->auswaehlen());
        $this->lauf();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM automatische_bewerbung'));

        // Auch ein Wunsch „Bewerben“ stößt bei ihnen nichts an
        foreach ([$aus, $nichtFreigegeben, $loeschfrist, $wartend] as $konto) {
            $neuer = $this->treffer($konto, 'Spaeter GmbH '.$konto->getId(), '2026-12-30 09:00:00', score: 90);
            self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($neuer, Bewerbungsstand::Interessant);
            self::getContainer()->get(Bewerben::class)->bewerben($neuer);
        }
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class));
    }

    public function testOhneEigenenKeyUndOhneAboWirdNichtsAngestossen(): void
    {
        $anna = $this->konto(apiKey: false);
        $this->treffer($anna, 'Firma GmbH', '2026-12-30 09:00:00', score: 90);

        $this->lauf();

        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
        self::assertSame('Automatische Bewerbungen schreibt die KI nur über deinen eigenen API-Key. Hinterlege in den Einstellungen einen gültigen.', $this->auswahl()->kontoSperrgrund($this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail()));
    }

    /**
     * #344, Regel 1 und 2: „Merken“ stößt selbst nichts an; unter der Schwelle und ohne Bewertung startet auch der Lauf
     * alle 15 Minuten nichts, im Probelauf wie bei „Echt“.
     */
    #[DataProvider('eingeschalteteVersandmodi')]
    public function testMerkenStoesstNichtsAnUndDerLaufUnterDerSchwelleAuchNicht(Versandmodus $versand): void
    {
        $anna = $this->konto(versand: $versand);
        $unter = $this->treffer($anna, 'Knapp GmbH', '2026-12-30 09:00:00', score: 74);
        $ohne = $this->treffer($anna, 'Unbewertet GmbH', '2026-12-30 09:00:00');

        foreach ([$unter, $ohne] as $treffer) {
            self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($treffer, Bewerbungsstand::Interessant);
        }
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class), 'Merken stößt nichts an');
        self::assertNull($this->neu($unter)->getBewerbenGewuenschtAm());

        $this->lauf();

        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
        self::assertEquals(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM automatische_bewerbung'));
    }

    /**
     * @return iterable<string, array{Versandmodus}>
     */
    public static function eingeschalteteVersandmodi(): iterable
    {
        yield 'Probelauf' => [Versandmodus::Probelauf];
        yield 'Echt' => [Versandmodus::Echt];
    }

    /**
     * #344, Regel 2: Ab der Schwelle nimmt der Lauf einen gemerkten Treffer wie einen neuen, nach Score und ohne Vorrang;
     * bei 74 nicht. (Dass er mit Abstand rausgeht, prüft VersandabstandTest.).
     */
    public function testGemerkteTrefferAbDerSchwelleWieNeueOhneVorrang(): void
    {
        $anna = $this->konto();
        $gemerkt74 = $this->treffer($anna, 'Vierundsiebzig GmbH', '2026-12-30 09:00:00', score: 74, stand: Bewerbungsstand::Interessant);
        $gemerkt75 = $this->treffer($anna, 'Fuenfundsiebzig GmbH', '2026-12-30 09:00:00', score: 75, stand: Bewerbungsstand::Interessant);
        $neu80 = $this->treffer($anna, 'Achtzig GmbH', '2026-12-30 09:00:00', score: 80);

        self::assertSame([$neu80->getId(), $gemerkt75->getId()], $this->ids($this->auswahl()->auswaehlen()), 'gemerkt 75 nach dem neuen mit 80, gemerkt 74 gar nicht');

        $this->lauf();
        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        self::assertNotNull($repository->vonSichtung($this->neu($gemerkt75)));
        self::assertNull($repository->vonSichtung($this->neu($gemerkt74)));
    }

    /**
     * #344, Regel 3: „Bewerben“ stößt die Vorbereitung sofort an, aus „Neu“ und aus „Gemerkt“, auch unter der Schwelle,
     * ohne Bewertung und bei einem älteren Treffer ohne Bewerbungsadresse.
     */
    #[DataProvider('staendeFuerBewerben')]
    public function testBewerbenStoesstDieVorbereitungSofortAn(Bewerbungsstand $stand, ?int $score): void
    {
        $anna = $this->konto();
        $treffer = $this->treffer($anna, 'Wunsch GmbH', '2026-11-01 10:00:00', score: $score, stand: $stand);
        self::assertSame([], $this->auswahl()->auswaehlen(), 'ohne „Bewerben“ käme er nicht in Frage');

        self::getContainer()->get(Bewerben::class)->bewerben($treffer);

        $nachrichten = $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class);
        self::assertCount(1, $nachrichten);
        self::assertSame($treffer->getId(), $nachrichten[0]->sichtungId);

        self::getContainer()->get(AutomatischeBewerbungAnstossenMessageHandler::class)($nachrichten[0]);

        self::assertNotNull(self::getContainer()->get(AutomatischeBewerbungRepository::class)->vonSichtung($this->neu($treffer)));
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'die Vorbereitung ist angestoßen, ohne auf den nächsten Lauf zu warten');
        self::assertSame($stand, $this->neu($treffer)->getBewerbungsstand(), 'der Stand bleibt');
    }

    /**
     * @return iterable<string, array{Bewerbungsstand, ?int}>
     */
    public static function staendeFuerBewerben(): iterable
    {
        yield 'Neu, unter der Schwelle' => [Bewerbungsstand::Neu, 30];
        yield 'Neu, ohne Bewertung' => [Bewerbungsstand::Neu, null];
        yield 'Gemerkt, unter der Schwelle' => [Bewerbungsstand::Interessant, 40];
        yield 'Gemerkt, ohne Bewertung' => [Bewerbungsstand::Interessant, null];
    }

    /**
     * #344, Regel 5: Stoppen und Verwerfen verhindern den Versand in jedem Zustand vor dem Verschicken (hier: während der
     * Vorbereitung, versandfertig, wartend, gescheitert, im Probelauf verschickt); danach startet der Lauf nichts neu, „Bewerben“
     * dagegen schon.
     */
    #[DataProvider('stopparten')]
    public function testStoppenUndVerwerfenVerhindernDenVersandUndNurBewerbenStartetNeu(string $wann, bool $verwerfen): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: 'probelauf' === $wann ? Versandmodus::Probelauf : Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $beschreibung = 'wartet' === $wann ? 'Wir suchen eine PHP-Entwicklerin.' : self::BESCHREIBUNG_MUSTER;
        $treffer = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 90, beschreibung: $beschreibung);
        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        $probelaufMails = 0;

        $this->lauf();
        if ('vorbereitung' !== $wann) {
            $this->workerArbeitet();
            if ('probelauf' === $wann) {
                $this->lauf();
                self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $repository->vonSichtung($this->neu($treffer))?->getZustand());
                $probelaufMails = \count($mailserver->mails);
            }
            if ('wartet' === $wann) {
                $this->lauf();
                self::assertSame(AutomatischeBewerbungZustand::Wartet, $repository->vonSichtung($this->neu($treffer))?->getZustand());
            }
            if ('gescheitert' === $wann) {
                ($repository->vonSichtung($this->neu($treffer)) ?? self::fail())->scheitern('Die KI hat nicht geantwortet.', new \DateTimeImmutable(self::JETZT));
                $this->em()->flush();
            }
        }
        self::assertCount($probelaufMails, $mailserver->mails);
        $angestossenAm = $repository->vonSichtung($this->neu($treffer))?->getAngestossenAm();

        $this->stoppen($treffer, $verwerfen);

        if ('vorbereitung' === $wann) {
            $this->workerArbeitet();
        }
        if ('probelauf' === $wann) {
            $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
            $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
            $this->em()->flush();
        }
        if ('wartet' === $wann) {
            // Die Adresse kommt nach: Eine gestoppte Bewerbung wird davon nicht wieder versandfertig
            $sichtung = $this->neu($treffer);
            $sichtung->bewerbungsadresseSetzen(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('jobs@muster-gmbh.example'), new \DateTimeImmutable(self::JETZT));
            $this->em()->flush();
        }
        if ($verwerfen) {
            // Zurück auf „Gemerkt“ (Merken) startet ebenfalls nichts
            self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($this->neu($treffer), Bewerbungsstand::Interessant);
        }
        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();

        self::assertCount($probelaufMails, $mailserver->mails, 'gestoppt: nichts geht raus');
        self::assertEquals(1, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM automatische_bewerbung'), 'der Lauf stößt keine neue an');
        self::assertEquals($angestossenAm, $repository->vonSichtung($this->neu($treffer))?->getAngestossenAm(), 'und bereitet nicht neu vor');

        self::getContainer()->get(Bewerben::class)->bewerben($this->neu($treffer));
        if ('wartet' === $wann) {
            // Sie wartete auf die Adresse; die hat sie jetzt, der Lauf macht sie wieder versandfertig
            $this->lauf();
        }
        $this->workerArbeitet();
        $this->lauf();

        self::assertCount($probelaufMails + 1, $mailserver->mails, '„Bewerben“ startet sie wieder');
        self::assertSame('jobs@muster-gmbh.example', $mailserver->mails[$probelaufMails]['mail']->getTo()[0]->getAddress());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function stopparten(): iterable
    {
        foreach (['vorbereitung', 'bereit', 'wartet', 'gescheitert', 'probelauf'] as $wann) {
            yield 'Stoppen, '.$wann => [$wann, false];
            yield 'Verwerfen, '.$wann => [$wann, true];
        }
    }

    /**
     * #344, Regel 5: Auch ein Stopp, der erst nach dem Laden der Bewerbung und kurz vor dem Vermerk kommt, hält sie an
     * (letzte Prüfung auf gesperrt neu geladenen Daten).
     */
    public function testEinStoppKurzVorDemVermerkHaeltSieAn(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $treffer = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 90, beschreibung: self::BESCHREIBUNG_MUSTER, bewerben: true);
        self::getContainer()->get(Bewerbungsauswahl::class)->einzelnAnstossen($this->neu($treffer));
        $this->workerArbeitet();
        $bewerbung = self::getContainer()->get(AutomatischeBewerbungRepository::class)->vonSichtung($this->neu($treffer)) ?? self::fail();
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());

        // Ein anderer Request stoppt, während der Versand die Bewerbung schon geladen hat
        $this->em()->getConnection()->executeStatement('UPDATE sichtung SET bewerbung_gestoppt_am = :am, bewerben_gewuenscht_am = NULL WHERE id = :id', ['am' => self::JETZT, 'id' => $treffer->getId()]);
        self::getContainer()->get(AutomatischeBewerbungVersand::class)->verschicken($bewerbung);

        self::assertSame([], $mailserver->mails);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->em()->getRepository(AutomatischeBewerbung::class)->find($bewerbung->getId())?->getZustand());
    }

    /**
     * #344, Regel 6 (E9): Ist die Tagesgrenze erreicht, geht eine Bewerbung nach „Bewerben“ am nächsten Tag als Erste raus,
     * vor Bewerbungen mit höherem Score.
     */
    public function testBewerbenBeiErreichterTagesgrenzeGehtAmNaechstenTagAlsErsteRaus(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $anna->bewerbungsgrenzenAendern(75, 1);
        $this->em()->flush();
        $this->postfachUndLebenslauf($anna);
        $this->treffer($anna, 'Erste GmbH', '2026-12-30 09:00:00', score: 99, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@erste.example.');
        $hoch = $this->treffer($anna, 'Hoch GmbH', '2026-12-30 09:00:00', score: 98, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@hoch.example.');
        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();
        self::assertCount(1, $mailserver->mails, 'Tagesgrenze 1 erreicht');

        $wunsch = $this->treffer($anna, 'Wunsch GmbH', '2026-12-30 09:00:00', score: 40, stand: Bewerbungsstand::Interessant, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@wunsch.example.');
        self::assertTrue(self::getContainer()->get(Bewerben::class)->tagesgrenzeErreicht($wunsch));
        self::getContainer()->get(Bewerben::class)->bewerben($wunsch);
        foreach ($this->asyncNachrichten(AutomatischeBewerbungAnstossen::class) as $nachricht) {
            self::getContainer()->get(AutomatischeBewerbungAnstossenMessageHandler::class)($nachricht);
        }
        $this->workerArbeitet();
        $this->lauf();
        self::assertCount(1, $mailserver->mails, 'heute geht auch nach „Bewerben“ nichts mehr raus');
        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $repository->vonSichtung($this->neu($wunsch))?->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $repository->vonSichtung($this->neu($hoch))?->getZustand());

        // Nächster Tag, nach dem Beginn (spätestens 7:15 Uhr)
        self::mockTime(new \DateTimeImmutable('2026-12-31 07:20:00', new \DateTimeZone('Europe/Berlin')));
        $this->lauf();

        self::assertCount(2, $mailserver->mails);
        self::assertSame('jobs@wunsch.example', $mailserver->mails[1]['mail']->getTo()[0]->getAddress(), 'als Erste des Tages, vor dem höheren Score');
    }

    /**
     * #344, Regel 7 (E10): Nach bestätigter Rückfrage geht die Bewerbung trotz einer früheren an dieselbe Firma raus; eine
     * danach dazugekommene lässt sie warten. Die Automatik (ohne Bestätigung) wartet wie bisher.
     */
    public function testBestaetigteFirmaGehtRausEineSpaetereBewerbungLaesstSieWarten(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $frueher = $this->treffer($anna, 'Muster GmbH', '2026-12-01 09:00:00', score: 50, titel: 'Frontend-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($frueher, Bewerbungsstand::Beworben);
        // Eine Stunde später
        self::mockTime(new \DateTimeImmutable('2026-12-30 15:00:00', new \DateTimeZone('Europe/Berlin')));
        $bestaetigt = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 40, titel: 'PHP-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        $ohne = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 30, titel: 'Backend-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);

        $bewerben = self::getContainer()->get(Bewerben::class);
        $rueckfrage = $bewerben->rueckfrage($bestaetigt) ?? self::fail('Rückfrage erwartet');
        self::assertSame($frueher->getId(), $rueckfrage->sichtung->getId());
        self::assertSame('2026-12-30 14:00', $rueckfrage->am->format('Y-m-d H:i'));

        $bewerben->bewerben($this->neu($ohne));
        $bewerben->bewerben($this->neu($bestaetigt), firmaBestaetigt: true);
        self::assertNull($bewerben->rueckfrage($this->neu($bestaetigt)), 'nach dem Ja keine Rückfrage mehr');
        foreach ($this->asyncNachrichten(AutomatischeBewerbungAnstossen::class) as $nachricht) {
            self::getContainer()->get(AutomatischeBewerbungAnstossenMessageHandler::class)($nachricht);
        }
        $this->workerArbeitet();
        $this->lauf();

        self::assertSame(['Bewerbung als PHP-Entwickler (m/w/d)'], array_map(static fn (array $m): string => (string) $m['mail']->getSubject(), $mailserver->mails), 'nur die bestätigte geht raus');
        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        $wartet = $repository->vonSichtung($this->neu($ohne)) ?? self::fail();
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $wartet->getGruende(), 'ohne Bestätigung wartet sie wie bisher');

        // Eine dritte Bestätigung später: Die gerade verschickte kam nach der früheren Bestätigung dazu
        $spaeter = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 20, titel: 'DevOps (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        $sichtung = $this->neu($spaeter);
        $sichtung->bewerbenWuenschen(new \DateTimeImmutable('2026-12-30 14:30:00'), firmaBestaetigt: true);
        $this->em()->flush();
        self::assertNotNull($bewerben->rueckfrage($this->neu($spaeter)), 'eine nach der Bestätigung dazugekommene Bewerbung zählt');
    }

    public function testMehrereTrefferDerselbenFirmaWerdenAlleVorbereitetUndNurEinerGehtRaus(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $achtzig = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 80, titel: 'PHP-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        $fuenfundneunzig = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 95, titel: 'Symfony-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        $fuenfundachtzig = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 85, titel: 'Backend-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);

        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();

        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        foreach ([$achtzig, $fuenfundneunzig, $fuenfundachtzig] as $sichtung) {
            self::assertNotNull($repository->vonSichtung($this->neu($sichtung)), 'alle drei Treffer derselben Firma werden vorbereitet');
        }
        self::assertCount(1, $mailserver->mails, 'an dieselbe Firma geht nur eine Bewerbung');
        self::assertSame('Bewerbung als Symfony-Entwickler (m/w/d)', $mailserver->mails[0]['mail']->getSubject(), 'der höchste Score geht raus');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $repository->vonSichtung($this->neu($fuenfundneunzig))?->getZustand());
        foreach ([$achtzig, $fuenfundachtzig] as $sichtung) {
            $bewerbung = $repository->vonSichtung($this->neu($sichtung)) ?? self::fail();
            self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
            self::assertSame([Wartegrund::FirmaInNeunzigTagen], $bewerbung->getGruende());
        }

        // Ein weiterer Lauf schickt nichts nach
        $this->lauf();
        self::assertCount(1, $mailserver->mails);
    }

    public function testBeiMehrerenTrefferDerselbenFirmaGewinntDerWunschVorDemHoeherenScore(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $hoch = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 98, titel: 'PHP-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        $interessant = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 40, stand: Bewerbungsstand::Interessant, titel: 'Symfony-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER, bewerben: true);

        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();

        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        self::assertCount(1, $mailserver->mails);
        self::assertSame('Bewerbung als Symfony-Entwickler (m/w/d)', $mailserver->mails[0]['mail']->getSubject(), '„Bewerben“ geht vor, auch vor dem höheren Score');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $repository->vonSichtung($this->neu($interessant))?->getZustand());
        $wartet = $repository->vonSichtung($this->neu($hoch)) ?? self::fail();
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $wartet->getZustand());
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $wartet->getGruende());
    }

    /**
     * #344, E4: Der Vorrang an derselben Firma hängt am Wunsch, nicht am Stand „Gemerkt“.
     */
    public function testBeiMehrerenTrefferDerselbenFirmaGewinntNeuMitWunschVorGemerktOhneWunsch(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $gemerkt = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 98, stand: Bewerbungsstand::Interessant, titel: 'PHP-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        $wunsch = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 40, titel: 'Symfony-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER, bewerben: true);

        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();

        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        self::assertCount(1, $mailserver->mails);
        self::assertSame('Bewerbung als Symfony-Entwickler (m/w/d)', $mailserver->mails[0]['mail']->getSubject(), '„Bewerben“ geht vor „Gemerkt“ mit höherem Score');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $repository->vonSichtung($this->neu($wunsch))?->getZustand());
        $wartet = $repository->vonSichtung($this->neu($gemerkt)) ?? self::fail();
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $wartet->getZustand());
        self::assertSame([Wartegrund::FirmaInNeunzigTagen], $wartet->getGruende());
    }

    /**
     * Mailserver und Namensauflösung als Attrappe, ohne Netz; die KI schreibt jeden Text, die zweite KI lässt ihn
     * bestehen.
     */
    private function versandVorbereiten(): BewerbungsmailversandAttrappe
    {
        $mailserver = new BewerbungsmailversandAttrappe();
        self::getContainer()->set(Bewerbungsmailversand::class, $mailserver);
        self::getContainer()->set(Namensaufloesung::class, new NamensaufloesungAttrappe(['smtp.example.org' => '93.184.216.34']));
        $anbieter = new LlmAnbieterAttrappe(modell: 'claude-sonnet-5-5');
        $anbieter->beiAnfrage = static function (LlmAnfrage $anfrage) use ($anbieter): void {
            $anbieter->daten = 'bewerbung_pruefen' === $anfrage->zweck->value
                ? ['bestanden' => true, 'maengel' => []]
                : ['anschreiben' => self::MAILTEXT, 'referenznummer' => null, 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false];
        };
        self::getContainer()->set(Llm::class, $this->llmBauen($anbieter));

        return $mailserver;
    }

    private function stoppen(Sichtung $treffer, bool $verwerfen): void
    {
        $sichtung = $this->neu($treffer);
        if ($verwerfen) {
            self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($sichtung, Bewerbungsstand::Verworfen);
        } else {
            self::assertTrue(self::getContainer()->get(Bewerben::class)->stoppbar($sichtung));
            self::getContainer()->get(Bewerben::class)->stoppen($sichtung);
        }
        self::assertNotNull($this->neu($treffer)->getBewerbungGestopptAm());
    }

    private function postfachUndLebenslauf(Jobsuchender $jobsuchender): void
    {
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $this->em()->persist(new Postfach($konto, 'anna@example.org', self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('geheimes-app-passwort'), 'smtp.example.org', 465, new \DateTimeImmutable('2026-12-28 10:00:00')));
        $this->em()->flush();
        self::getContainer()->get(Dokumentenablage::class)->hochladen(
            $konto,
            (string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/mappe/lebenslauf-1.7.pdf'),
            'Lebenslauf.pdf',
            DokumentArt::Lebenslauf,
            'Lebenslauf',
            true,
        );
    }

    /**
     * Ein Lauf alle 15 Minuten (Auswahl und Abruf) samt den Prüfungen jede Minute bis zum nächsten, die verschicken
     * (#333); die Uhr steht danach 15 Minuten später.
     */
    private function lauf(): void
    {
        self::getContainer()->get(AutomatischBewerbenMessageHandler::class)(new AutomatischBewerben());
        $this->em()->clear();
        $jetzt = Clock::get()->now();
        for ($minute = 0; $minute < 15; ++$minute) {
            self::mockTime($jetzt->modify(\sprintf('+%d minutes', $minute)));
            self::getContainer()->get(BewerbungenVerschickenMessageHandler::class)(new BewerbungenVerschicken());
            $this->em()->clear();
        }
        self::mockTime($jetzt->modify('+15 minutes'));
    }

    /**
     * Verarbeitet die wartenden Messages zum Vorbereiten, wie der Worker.
     */
    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $handler = self::getContainer()->get(AutomatischeBewerbungVorbereitenMessageHandler::class);
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof AutomatischeBewerbungVorbereiten) {
                $handler($nachricht);
                $async->ack($umschlag);
            }
        }
        $this->em()->clear();
    }

    private function konto(string $email = 'anna@example.org', Versandmodus $versand = Versandmodus::Probelauf, bool $freigegeben = true, bool $apiKey = true, bool $zugelassen = true): Jobsuchender
    {
        $jobsuchender = $zugelassen ? $this->jobsuchendenAnlegen($email) : $this->wartendenAnlegen($email);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-28 10:00:00'));
        }
        $jobsuchender->versandSchalten($versand, new \DateTimeImmutable(self::EINGESCHALTET));
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function wartendenAnlegen(string $email): Jobsuchender
    {
        return $this->jobsuchendenAnlegen($email, zugelassen: false);
    }

    private function treffer(Jobsuchender $jobsuchender, string $firma, string $trefferSeit, ?int $score = null, Bewerbungsstand $stand = Bewerbungsstand::Neu, string $titel = 'PHP-Entwickler (m/w/d)', string $beschreibung = 'Wir suchen eine PHP-Entwicklerin.', bool $bewerben = false): Sichtung
    {
        $am = new \DateTimeImmutable($trefferSeit);
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle($firma, $titel, $am);
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($konto, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        if ($bewerben) {
            $sichtung->bewerbenWuenschen($am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        if (null !== $score) {
            $antwort = Bewertungsantwort::pruefen(['score' => $score, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
            $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, $am));
        }
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @param list<Sichtung> $sichtungen
     *
     * @return list<?int>
     */
    private function ids(array $sichtungen): array
    {
        return array_map(static fn (Sichtung $sichtung): ?int => $sichtung->getId(), $sichtungen);
    }

    private function neu(Sichtung $sichtung): Sichtung
    {
        $this->em()->clear();

        return $this->em()->find(Sichtung::class, $sichtung->getId()) ?? self::fail();
    }

    private function auswahl(): Bewerbungsauswahl
    {
        return self::getContainer()->get(Bewerbungsauswahl::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

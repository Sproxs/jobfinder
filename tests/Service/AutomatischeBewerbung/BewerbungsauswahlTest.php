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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Auswahl der Treffer für das automatische Bewerben (Konzept § 4.12, #304, #325): Treffer bei „Neu“ mit Score ab der
 * Schwelle des Jobsuchenden, die von vor dem Einschalten des Versands nur mit Bewerbungsadresse, und alle bei
 * „Interessant“, „Interessant“ zuerst, danach nach Score (Festlegung 6), alte und neue zusammen. Vorbereitet wird ohne Tagesgrenze; ruhende, nicht freigegebene Konten und Konten mit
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

    public function testNeueTrefferAbDemEinschaltenMitScoreAbSchwelleUndAlleBeiInteressantInDieserReihenfolge(): void
    {
        $anna = $this->konto();
        $vorher = $this->treffer($anna, 'Vorher GmbH', '2026-12-28 10:00:00', score: 95);
        $neu80 = $this->treffer($anna, 'Achtzig GmbH', '2026-12-29 12:00:00', score: 80);
        $neu90 = $this->treffer($anna, 'Neunzig GmbH', '2026-12-30 09:00:00', score: 90);
        $neu74 = $this->treffer($anna, 'Knapp GmbH', '2026-12-30 09:00:00', score: 74);
        $neuOhneScore = $this->treffer($anna, 'Unbewertet GmbH', '2026-12-30 09:00:00');
        $neu75 = $this->treffer($anna, 'Grenze GmbH', '2026-12-30 09:00:00', score: 75);
        $interessantAlt = $this->treffer($anna, 'Alt AG', '2026-11-01 10:00:00', score: 20, stand: Bewerbungsstand::Interessant);
        $interessantOhneScore = $this->treffer($anna, 'Wunsch AG', '2026-11-02 10:00:00', stand: Bewerbungsstand::Interessant);
        $this->treffer($anna, 'Verworfen AG', '2026-12-30 09:00:00', score: 99, stand: Bewerbungsstand::Verworfen);
        $this->treffer($anna, 'Beworben AG', '2026-12-30 09:00:00', score: 99, stand: Bewerbungsstand::Beworben);
        $schonVorbereitet = $this->treffer($anna, 'Schon AG', '2026-12-30 09:00:00', score: 99);
        $this->em()->persist(new AutomatischeBewerbung($schonVorbereitet, new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();

        $ausgewaehlt = $this->ids($this->auswahl()->auswaehlen());

        self::assertSame([$interessantAlt->getId(), $interessantOhneScore->getId(), $neu90->getId(), $neu80->getId(), $neu75->getId()], $ausgewaehlt, 'Interessant zuerst (nach Score, ohne Score zuletzt), dann neue ab Schwelle; ohne: vor dem Einschalten, unter 75, ohne Bewertung, andere Stände, schon vorbereitet');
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

    public function testAlteUndNeueTrefferInEinerReihenfolgeInteressantZuerstDannScore(): void
    {
        $anna = $this->konto();
        $alt95 = $this->treffer($anna, 'Alt95 GmbH', '2026-12-01 10:00:00', score: 95, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@alt95.example.');
        $neu80 = $this->treffer($anna, 'Neu80 GmbH', '2026-12-30 09:00:00', score: 80);
        $alt85 = $this->treffer($anna, 'Alt85 GmbH', '2026-12-01 10:00:00', score: 85, beschreibung: 'Bitte senden Sie Ihre Bewerbung an jobs@alt85.example.');
        $neu90 = $this->treffer($anna, 'Neu90 GmbH', '2026-12-30 09:00:00', score: 90);
        $interessant = $this->treffer($anna, 'Wunsch AG', '2026-11-01 10:00:00', score: 30, stand: Bewerbungsstand::Interessant);

        self::assertSame(
            [$interessant->getId(), $alt95->getId(), $neu90->getId(), $alt85->getId(), $neu80->getId()],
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

        // Auch der Wechsel auf „Interessant“ stößt bei ihnen nichts an
        foreach ([$aus, $nichtFreigegeben, $loeschfrist, $wartend] as $konto) {
            $neuer = $this->treffer($konto, 'Spaeter GmbH '.$konto->getId(), '2026-12-30 09:00:00', score: 90);
            self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($neuer, Bewerbungsstand::Interessant);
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

    public function testDerWechselAufInteressantStoesstDieBewerbungSofortAn(): void
    {
        $anna = $this->konto();
        // Vor dem Einschalten entstanden und ohne Score: kommt nur über „Interessant“ in Frage
        $treffer = $this->treffer($anna, 'Wunsch GmbH', '2026-11-01 10:00:00');

        self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($treffer, Bewerbungsstand::Interessant);

        $nachrichten = $this->asyncNachrichten(AutomatischeBewerbungAnstossen::class);
        self::assertCount(1, $nachrichten);
        self::assertSame($treffer->getId(), $nachrichten[0]->sichtungId);

        self::getContainer()->get(AutomatischeBewerbungAnstossenMessageHandler::class)($nachrichten[0]);

        self::assertNotNull(self::getContainer()->get(AutomatischeBewerbungRepository::class)->vonSichtung($this->neu($treffer)));
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'die Vorbereitung ist angestoßen, ohne auf den nächsten Lauf zu warten');

        // Ein zweites „Interessant“ (etwa nach „Verworfen“) stößt keine zweite Vorbereitung an
        self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($this->neu($treffer), Bewerbungsstand::Verworfen);
        self::getContainer()->get(Bewerbungsstandwechsel::class)->wechseln($this->neu($treffer), Bewerbungsstand::Interessant);
        foreach ($this->asyncNachrichten(AutomatischeBewerbungAnstossen::class) as $nachricht) {
            self::getContainer()->get(AutomatischeBewerbungAnstossenMessageHandler::class)($nachricht);
        }
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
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

    public function testBeiMehrerenTrefferDerselbenFirmaGewinntInteressantVorDemHoeherenScore(): void
    {
        $mailserver = $this->versandVorbereiten();
        $anna = $this->konto(versand: Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $hoch = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 98, titel: 'PHP-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);
        $interessant = $this->treffer($anna, 'Muster GmbH', '2026-12-30 09:00:00', score: 40, stand: Bewerbungsstand::Interessant, titel: 'Symfony-Entwickler (m/w/d)', beschreibung: self::BESCHREIBUNG_MUSTER);

        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();

        $repository = self::getContainer()->get(AutomatischeBewerbungRepository::class);
        self::assertCount(1, $mailserver->mails);
        self::assertSame('Bewerbung als Symfony-Entwickler (m/w/d)', $mailserver->mails[0]['mail']->getSubject(), '„Interessant“ geht vor, auch vor dem höheren Score');
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $repository->vonSichtung($this->neu($interessant))?->getZustand());
        $wartet = $repository->vonSichtung($this->neu($hoch)) ?? self::fail();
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

    private function treffer(Jobsuchender $jobsuchender, string $firma, string $trefferSeit, ?int $score = null, Bewerbungsstand $stand = Bewerbungsstand::Neu, string $titel = 'PHP-Entwickler (m/w/d)', string $beschreibung = 'Wir suchen eine PHP-Entwicklerin.'): Sichtung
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

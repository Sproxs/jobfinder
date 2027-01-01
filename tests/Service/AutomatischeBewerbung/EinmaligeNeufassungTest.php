<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Entity\Anschreiben;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Message\AutomatischeBewerbungenFortsetzen;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\MessageHandler\AutomatischeBewerbungenFortsetzenMessageHandler;
use App\MessageHandler\AutomatischeBewerbungVorbereitenMessageHandler;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\AutomatischeBewerbung\EinmaligeNeufassung;
use App\Service\AutomatischeBewerbung\Versandausgang;
use App\Service\AutomatischeBewerbung\Zufall;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Postfach\Bewerbungsmailversand;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\Namensaufloesung;
use App\Tests\AsyncNachrichten;
use App\Tests\BewerbungsmailversandAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\NamensaufloesungAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\ZufallAttrappe;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Mime\Email;

/**
 * Einmalige Neufassung der Mailtexte aus der Zeit vor `prompts/bewerbung-mail.md` prompt_version 4 (#341, Konzept
 * § 4.12, „Vorbereiten auf Knopfdruck“): Der stündliche Lauf (AutomatischeBewerbungenFortsetzen) stößt betroffene
 * Bewerbungen von selbst neu an, höchstens einmal; bis dahin geht kein alter Text an eine Firma.
 */
final class EinmaligeNeufassungTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 14:00:00';
    private const string POSTFACH = 'anna@example.org';
    private const string FIRMA_ADRESSE = 'jobs@muster-gmbh.example';
    private const string BESCHREIBUNG = "Wir suchen eine PHP-Entwicklerin.\nBitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.";
    private const string ALTER_TEXT = "Sehr geehrte Damen und Herren,\n\nich bewerbe mich. PHP seit 2015. Remote.\n\nMit freundlichen Grüßen\nErika Musterfrau";
    private const string NEUER_TEXT = "Sehr geehrte Damen und Herren,\n\nseit 2015 entwickle ich mit PHP, und Ihre Stelle passt gut dazu.\n\nMit freundlichen Grüßen\nErika Musterfrau";

    private BewerbungsmailversandAttrappe $mailserver;
    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->mailserver = new BewerbungsmailversandAttrappe();
        self::getContainer()->set(Bewerbungsmailversand::class, $this->mailserver);
        self::getContainer()->set(Zufall::class, new ZufallAttrappe());
        self::getContainer()->set(Namensaufloesung::class, new NamensaufloesungAttrappe(['smtp.example.org' => '93.184.216.34']));
        $this->anbieter = new LlmAnbieterAttrappe(modell: 'claude-sonnet-5-5');
        $anbieter = $this->anbieter;
        $anbieter->beiAnfrage = static function (LlmAnfrage $anfrage) use ($anbieter): void {
            $anbieter->daten = 'bewerbung_pruefen' === $anfrage->zweck->value
                ? ['bestanden' => true, 'maengel' => []]
                : ['anschreiben' => self::NEUER_TEXT, 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false];
        };
        self::getContainer()->set(Llm::class, $this->llmBauen($anbieter));
    }

    public function testBetroffeneBewerbungenWerdenVonSelbstNeuAngestossen(): void
    {
        $anna = $this->konto(Versandmodus::Aus);
        $bereit = $this->alteBewerbung($anna, 'Bereit GmbH');
        $interessant = $this->alteBewerbung($anna, 'Interessant GmbH', stand: Bewerbungsstand::Interessant);
        $wartet = $this->alteBewerbung($anna, 'Wartet GmbH', gruende: [Wartegrund::PruefungNichtBestanden]);
        $probelauf = $this->alteBewerbung($anna, 'Probelauf GmbH', probelaufVerschickt: true);
        $mitV3 = $this->alteBewerbung($anna, 'Version3 GmbH', promptVersion: 3);
        $ohneVersand = $this->alteBewerbung($this->konto(Versandmodus::Aus, 'bernd@example.org'), 'Aus GmbH');

        $this->stuendlicherLauf();

        foreach ([$bereit, $interessant, $wartet, $probelauf, $mitV3, $ohneVersand] as $bewerbung) {
            self::assertSame(AutomatischeBewerbungZustand::WirdVorbereitet, $this->neu($bewerbung)->getZustand(), 'betroffen: '.$bewerbung->getSichtung()->getStelle()->getFirma());
        }
        self::assertCount(6, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'ohne Befehl auf dem Server, auch bei ausgeschaltetem Versand');
    }

    public function testNichtBetroffeneBleibenUnberuehrt(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $unberuehrt = [
            'neuer Prompt' => $this->alteBewerbung($anna, 'Neu GmbH', promptVersion: EinmaligeNeufassung::PROMPT_VERSION),
            'eigener Text' => $this->alteBewerbung($anna, 'Eigen GmbH', anschreibenText: 'Mein eigener Text.'),
            'von Hand geschrieben' => $this->alteBewerbung($anna, 'Hand GmbH', promptVersion: null),
            // „Entwerfen“ (prompts/anschreiben.md, Version unter 4): vor der Vorbereitung entworfen, die ihn nur geprüft hat
            'entworfen, nur geprüft' => $this->alteBewerbung($anna, 'Entwurf GmbH', gruende: [Wartegrund::EigenesAnschreiben], promptVersion: 3, nurGeprueft: true),
            // … oder nach der Vorbereitung per Entwurf ersetzt: die Prüfsumme gehört zum Text der Vorbereitung
            'entworfen, danach ersetzt' => $this->alteBewerbung($anna, 'Ersetzt GmbH', entwurfDanach: 'Ein entworfenes Anschreiben.'),
            'übernommen' => $this->alteBewerbung($anna, 'Uebernommen GmbH', uebernommen: true),
            'Abschicken' => $this->alteBewerbung($anna, 'Abschicken GmbH', gruende: [Wartegrund::EigenesAnschreiben], freigeben: true),
            'Beworben' => $this->alteBewerbung($anna, 'Beworben GmbH', stand: Bewerbungsstand::Beworben),
            'Verworfen' => $this->alteBewerbung($anna, 'Verworfen GmbH', stand: Bewerbungsstand::Verworfen),
            'unklar' => $this->alteBewerbung($anna, 'Unklar GmbH', versandUnklar: true),
            'unklar im Probelauf' => $this->alteBewerbung($anna, 'UnklarProbe GmbH', probelaufVerschickt: true, versandUnklar: true),
            'gescheitert' => $this->alteBewerbung($anna, 'Gescheitert GmbH', gescheitert: true),
        ];
        $echt = $this->alteBewerbung($anna, 'Echt GmbH');
        $this->em()->getConnection()->executeStatement("UPDATE automatische_bewerbung SET zustand = 'verschickt' WHERE id = ?", [$echt->getId()]);
        $unberuehrt['echt verschickt'] = $echt;
        $unberuehrt['nicht freigegeben'] = $this->alteBewerbung($this->konto(Versandmodus::Aus, 'bernd@example.org', freigegeben: false), 'Nicht GmbH');
        $vorher = [];
        foreach ($unberuehrt as $fall => $bewerbung) {
            $vorher[$fall] = $this->neu($bewerbung)->getZustand();
        }

        $this->stuendlicherLauf();

        foreach ($unberuehrt as $fall => $bewerbung) {
            self::assertSame($vorher[$fall], $this->neu($bewerbung)->getZustand(), $fall);
        }
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    public function testNachUeberarbeitenUndRueckgaengigZaehltDieVersionDerVorbereitung(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        // Die Vorbereitung schrieb mit Version 2; die Überarbeitung (eigener Prompt, Version 3) hinterlässt ihre Version
        // am Anschreiben, „Rückgängig“ holt den Text der Vorbereitung zurück
        $alt = $this->alteBewerbung($anna, 'Alt GmbH', promptVersion: 2, ueberarbeitetUndZurueckgeholtMit: 3);
        // Früher die Lücke der Stichtag-Regel: mit Version 2 geschrieben, erst später fortgesetzt (neues `angestossenAm`)
        $spaetFortgesetzt = $this->alteBewerbung($anna, 'Fortgesetzt GmbH', promptVersion: 2, ueberarbeitetUndZurueckgeholtMit: 3, am: new \DateTimeImmutable('2027-01-02 10:00:00'));
        // Mit Version 4 geschrieben, auch wenn das Anschreiben das nicht mehr zeigt, gleich wann angestoßen
        $neu = $this->alteBewerbung($anna, 'Neu GmbH', promptVersion: EinmaligeNeufassung::PROMPT_VERSION, ueberarbeitetUndZurueckgeholtMit: 3, am: new \DateTimeImmutable('2027-01-02 10:00:00'));
        $neuFrueh = $this->alteBewerbung($anna, 'Frueh GmbH', promptVersion: EinmaligeNeufassung::PROMPT_VERSION, ueberarbeitetUndZurueckgeholtMit: 3, am: new \DateTimeImmutable('2027-01-01 14:20:00'));
        self::assertSame(self::ALTER_TEXT, $this->text($alt));
        self::assertSame(3, $this->anschreiben($alt)->getPromptVersion());
        foreach ([$alt, $spaetFortgesetzt] as $bewerbung) {
            self::assertTrue(EinmaligeNeufassung::alterGepruefterText($this->neu($bewerbung)), 'der Versand hält den alten Text zurück');
        }
        foreach ([$neu, $neuFrueh] as $bewerbung) {
            self::assertFalse(EinmaligeNeufassung::alterGepruefterText($this->neu($bewerbung)), 'der Versand hält den neuen Text nicht zurück');
        }

        self::mockTime(new \DateTimeImmutable('2027-01-05 10:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->stuendlicherLauf();

        self::assertSame(AutomatischeBewerbungZustand::WirdVorbereitet, $this->neu($alt)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::WirdVorbereitet, $this->neu($spaetFortgesetzt)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($neu)->getZustand());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($neuFrueh)->getZustand());
        self::assertCount(2, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));

        // Neu geschrieben und danach wieder überarbeitet und zurückgeholt: kein zweites Mal
        $this->workerArbeitet();
        self::assertSame(self::NEUER_TEXT, $this->text($alt));
        self::assertSame(EinmaligeNeufassung::PROMPT_VERSION, $this->neu($alt)->getMailtextPromptVersion());
        $anschreiben = $this->anschreiben($alt);
        $anschreiben->ueberarbeitungUebernehmen($this->verschluesselung()->verschluesseln('Überarbeiteter Text.'), 'claude-sonnet-5-5', 3, new \DateTimeImmutable('2027-01-05 11:00:00'));
        self::assertTrue($anschreiben->rueckgaengig(new \DateTimeImmutable('2027-01-05 11:01:00')));
        $this->em()->flush();
        $this->em()->clear();
        self::assertFalse(EinmaligeNeufassung::alterGepruefterText($this->neu($alt)));
        $this->stuendlicherLauf();
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($alt)->getZustand());
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    /**
     * Die Migration (Version20270101141000) kennt die Version der Vorbereitung bei bestehenden Bewerbungen nicht sicher
     * und lässt den Merker leer, auch wenn am Anschreiben schon Version 4 steht. Ein solcher Text gilt als alt und wird
     * einmal neu geschrieben.
     */
    public function testEinTextMitUnbekannterVersionAusDerZeitVorDemMerkerGiltAlsAlt(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $unbekannt = $this->alteBewerbung($anna, 'Unbekannt GmbH', promptVersion: EinmaligeNeufassung::PROMPT_VERSION, ueberarbeitetUndZurueckgeholtMit: 3);
        $this->em()->getConnection()->executeStatement('UPDATE automatische_bewerbung SET mailtext_prompt_version = NULL WHERE id = ?', [$unbekannt->getId()]);

        self::assertTrue(EinmaligeNeufassung::alterGepruefterText($this->neu($unbekannt)));
        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($this->neu($unbekannt)));
        self::assertSame([], $this->mailserver->mails, 'kein Text mit unbekannter Version an eine Firma');

        $this->stuendlicherLauf();
        $this->workerArbeitet();
        self::assertSame(EinmaligeNeufassung::PROMPT_VERSION, $this->neu($unbekannt)->getMailtextPromptVersion());
        $this->stuendlicherLauf();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'nur einmal');
        $this->allesVerschicken();
        self::assertCount(1, $this->mailserver->mails);
        self::assertStringContainsString(self::NEUER_TEXT, (string) $this->mailserver->mails[0]['mail']->getTextBody());
    }

    public function testEineLaufendeVorbereitungMitAltemTextKommtDranSobaldSieFertigIst(): void
    {
        $anna = $this->konto(Versandmodus::Aus);
        $bewerbung = $this->alteBewerbung($anna, 'Laufend GmbH');
        // Vor dem Deployment geschrieben, die Prüfung läuft noch
        $this->em()->getConnection()->executeStatement("UPDATE automatische_bewerbung SET zustand = 'wird_vorbereitet', naechster_schritt = 'pruefen', geaendert_am = ? WHERE id = ?", [self::JETZT, $bewerbung->getId()]);

        $this->stuendlicherLauf();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'läuft noch');

        $laufend = $this->neu($bewerbung);
        $laufend->abschliessen([], null, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->stuendlicherLauf();

        self::assertSame(AutomatischeBewerbungZustand::WirdVorbereitet, $this->neu($bewerbung)->getZustand());
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    public function testJedeBewerbungWirdHoechstensEinmalAngestossen(): void
    {
        $anna = $this->konto(Versandmodus::Aus);
        $gelingt = $this->alteBewerbung($anna, 'Gelingt GmbH');

        $this->stuendlicherLauf();
        $this->stuendlicherLauf();
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'der zweite Lauf stößt die laufende nicht noch einmal an');

        $this->workerArbeitet();
        $fertig = $this->neu($gelingt);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $fertig->getZustand());
        self::assertSame(self::NEUER_TEXT, $this->text($fertig));
        $this->stuendlicherLauf();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'neu geschrieben: nichts mehr');

        // Scheitert das Neuschreiben, steht der Grund da, und nichts wird von selbst wiederholt
        $scheitert = $this->alteBewerbung($anna, 'Scheitert GmbH');
        $this->stuendlicherLauf();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529');
        $this->workerArbeitet();
        $gescheitert = $this->neu($scheitert);
        self::assertSame(AutomatischeBewerbungZustand::Gescheitert, $gescheitert->getZustand());
        self::assertNotNull($gescheitert->getHinweis());
        $this->stuendlicherLauf();
        $this->stuendlicherLauf();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
        self::assertSame(AutomatischeBewerbungZustand::Gescheitert, $this->neu($scheitert)->getZustand());

        // Auch eine, die nach dem Neuschreiben die Prüfung nicht besteht, bleibt, wie sie ist
        $this->anbieter->fehler = null;
        $maengel = $this->alteBewerbung($anna, 'Maengel GmbH');
        $anbieter = $this->anbieter;
        $anbieter->beiAnfrage = static function (LlmAnfrage $anfrage) use ($anbieter): void {
            $anbieter->daten = 'bewerbung_pruefen' === $anfrage->zweck->value
                ? ['bestanden' => false, 'maengel' => [['art' => 'nicht_belegt', 'beschreibung' => 'Remote steht nicht im Lebenslauf.']]]
                : ['anschreiben' => self::NEUER_TEXT, 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false];
        };
        $this->stuendlicherLauf();
        $this->workerArbeitet();
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $this->neu($maengel)->getZustand());
        $this->stuendlicherLauf();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    public function testGruendeUndMaengelWerdenNeuErmitteltAuchOhneBewerbungsadresse(): void
    {
        $anna = $this->konto(Versandmodus::Aus);
        $ohneAdresse = $this->alteBewerbung($anna, 'Ohne GmbH', gruende: [Wartegrund::KeineBewerbungsadresse], beschreibung: 'Wir suchen eine PHP-Entwicklerin.');
        $mitMaengeln = $this->alteBewerbung($anna, 'Maengel GmbH', gruende: [Wartegrund::PruefungNichtBestanden, Wartegrund::GehaltswunschFehlt], maengel: ['Nicht belegt: Remote']);

        $this->stuendlicherLauf();
        $this->workerArbeitet();

        foreach ([$ohneAdresse, $mitMaengeln] as $bewerbung) {
            $neu = $this->neu($bewerbung);
            self::assertSame(AutomatischeBewerbungZustand::Bereit, $neu->getZustand(), 'Gründe neu ermittelt');
            self::assertSame([], $neu->getGruende());
            self::assertNull($neu->getMaengel(), 'Mängel neu ermittelt');
            self::assertSame(self::NEUER_TEXT, $this->text($neu));
            self::assertSame(EinmaligeNeufassung::PROMPT_VERSION, $this->anschreiben($neu)->getPromptVersion());
        }
    }

    public function testEinAlterTextGehtNichtAnEineFirmaErstDerNeueGepruefte(): void
    {
        $anna = $this->konto(Versandmodus::Echt);
        $this->postfachUndLebenslauf($anna);
        $bereit = $this->alteBewerbung($anna, 'Bereit GmbH');
        $ausDemProbelauf = $this->alteBewerbung($anna, 'Probelauf GmbH', probelaufVerschickt: true);
        // Eine, die nur auf die Adresse wartete und jetzt eine bekommt, geht auch nicht mit dem alten Text raus
        $nachgetragen = $this->alteBewerbung($anna, 'Nachgetragen GmbH', gruende: [Wartegrund::KeineBewerbungsadresse]);

        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($this->neu($bereit)));
        self::assertSame(Versandausgang::Uebersprungen, $this->versand()->verschicken($this->neu($ausDemProbelauf)));
        $this->versand()->offeneVerschicken();
        self::assertSame([], $this->mailserver->mails, 'kein alter Text an eine Firma');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->neu($nachgetragen)->getZustand(), 'Adresse nachgetragen, aber nicht verschickt');
        self::assertNotNull($this->neu($bereit)->getHinweis(), 'die Bewerbung sagt, warum sie nicht rausgeht');

        $this->stuendlicherLauf();
        $this->workerArbeitet();
        $this->allesVerschicken();

        self::assertCount(3, $this->mailserver->mails);
        foreach ($this->mailserver->mails as $gesendet) {
            self::assertSame([self::FIRMA_ADRESSE], self::empfaenger($gesendet['mail']));
            self::assertStringContainsString(self::NEUER_TEXT, (string) $gesendet['mail']->getTextBody());
            self::assertStringNotContainsString('PHP seit 2015. Remote.', (string) $gesendet['mail']->getTextBody());
        }
        self::assertSame(AutomatischeBewerbungZustand::Verschickt, $this->neu($bereit)->getZustand());
    }

    public function testImProbelaufGehtDieNeuGeschriebeneNochEinmalAnDieEigeneAdresseUndZaehltZurTagesgrenze(): void
    {
        $anna = $this->konto(Versandmodus::Probelauf);
        $this->postfachUndLebenslauf($anna);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->bewerbungsgrenzenAendern(75, 1);
        $this->em()->flush();
        $erste = $this->alteBewerbung($anna, 'Erste GmbH', probelaufVerschickt: true);
        $zweite = $this->alteBewerbung($anna, 'Zweite GmbH', probelaufVerschickt: true);
        self::assertSame(2, $this->versand()->nachzuholende($anna), 'die Rückfrage vor „Echt“ zählt sie vor dem Neuschreiben als nachzuholende');

        $this->stuendlicherLauf();
        $this->workerArbeitet();
        $this->allesVerschicken();

        self::assertCount(1, $this->mailserver->mails, 'Tagesgrenze 1: die zweite folgt morgen');
        $gesendet = $this->mailserver->mails[0]['mail'];
        self::assertSame([self::POSTFACH], self::empfaenger($gesendet), 'noch einmal an die eigene Adresse');
        self::assertStringContainsString(self::NEUER_TEXT, (string) $gesendet->getTextBody());
        $verschickt = array_values(array_filter([$this->neu($erste), $this->neu($zweite)], static fn (AutomatischeBewerbung $b): bool => 2 === \count($b->getVerschickteMails())));
        self::assertCount(1, $verschickt);
        $nochmal = $verschickt[0] ?? self::fail();
        $mails = $nochmal->getVerschickteMails();
        self::assertSame(AutomatischeBewerbungZustand::ProbelaufVerschickt, $nochmal->getZustand());
        self::assertSame(self::ALTER_TEXT, $this->verschluesselung()->entschluesseln($mails[0]->getText()), 'die frühere Mail bleibt festgehalten');
        self::assertSame(self::NEUER_TEXT, $this->verschluesselung()->entschluesseln($mails[1]->getText()));

        self::mockTime(new \DateTimeImmutable('2026-12-31 09:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->allesVerschicken();
        self::assertCount(2, $this->mailserver->mails, 'am nächsten Tag die zweite');
    }

    private function stuendlicherLauf(): void
    {
        self::getContainer()->get(AutomatischeBewerbungenFortsetzenMessageHandler::class)(new AutomatischeBewerbungenFortsetzen());
        $this->em()->clear();
    }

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

    /**
     * @return array<string, int>
     */
    private function allesVerschicken(): array
    {
        $summe = [];
        do {
            $this->em()->getConnection()->executeStatement('UPDATE jobsuchender SET naechster_versand_ab = NULL');
            $this->em()->clear();
            $zahlen = $this->versand()->offeneVerschicken();
            foreach ($zahlen as $ausgang => $anzahl) {
                $summe[$ausgang] = ($summe[$ausgang] ?? 0) + $anzahl;
            }
        } while ($zahlen[Versandausgang::Verschickt->value] + $zahlen[Versandausgang::ProbelaufVerschickt->value] > 0);

        return $summe;
    }

    private function konto(Versandmodus $versand, string $email = self::POSTFACH, bool $freigegeben = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-28 10:00:00'));
        }
        $jobsuchender->versandSchalten($versand, new \DateTimeImmutable('2026-12-28 10:00:00'));
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function postfachUndLebenslauf(Jobsuchender $jobsuchender): void
    {
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $this->em()->persist(new Postfach($konto, self::POSTFACH, $this->verschluesselung()->verschluesseln('geheimes-app-passwort'), 'smtp.example.org', 465, new \DateTimeImmutable('2026-12-28 10:00:00')));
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
     * Eine Bewerbung, deren Mailtext die Vorbereitung vor #340 geschrieben hat (prompt_version 2 oder 3).
     *
     * @param list<Wartegrund> $gruende
     * @param list<string>     $maengel
     */
    private function alteBewerbung(
        Jobsuchender $jobsuchender,
        string $firma,
        Bewerbungsstand $stand = Bewerbungsstand::Neu,
        array $gruende = [],
        array $maengel = [],
        bool $probelaufVerschickt = false,
        ?int $promptVersion = 2,
        ?string $anschreibenText = null,
        bool $uebernommen = false,
        bool $freigeben = false,
        bool $versandUnklar = false,
        bool $gescheitert = false,
        string $beschreibung = self::BESCHREIBUNG,
        ?int $ueberarbeitetUndZurueckgeholtMit = null,
        \DateTimeImmutable $am = new \DateTimeImmutable('2026-12-20 10:00:00'),
        bool $nurGeprueft = false,
        ?string $entwurfDanach = null,
    ): AutomatischeBewerbung {
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle($firma, 'PHP-Entwickler (m/w/d)', new \DateTimeImmutable('2026-12-01 10:00:00'));
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($konto, $stelle, new \DateTimeImmutable('2026-12-01 10:00:00'));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), new \DateTimeImmutable('2026-12-01 10:00:00'));
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable('2026-12-02 10:00:00'));
        }
        $anschreiben = new Anschreiben($sichtung, $am);
        $verschluesselt = $this->verschluesselung()->verschluesseln(self::ALTER_TEXT);
        if (null === $promptVersion) {
            $anschreiben->textAendern($verschluesselt, $am);
        } else {
            $anschreiben->entwurfUebernehmen($verschluesselt, 'claude-sonnet-5-5', $promptVersion, $am);
        }
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        if ($nurGeprueft || null === $promptVersion) {
            // Ein Anschreiben gab es schon vorher: Die Vorbereitung schreibt nicht und hinterlässt keine Prüfsumme
            $bewerbung->ohneSchreibenPruefen('Bewerbung als PHP-Entwickler (m/w/d)', $am);
        } else {
            $bewerbung->geschrieben(Bewerbungsvorbereitung::pruefsumme(self::ALTER_TEXT), $promptVersion, 'Bewerbung als PHP-Entwickler (m/w/d)', false, false, $am);
        }
        if ($uebernommen) {
            $bewerbung->geprueftenTextUebernehmen(Bewerbungsvorbereitung::pruefsumme(self::ALTER_TEXT));
        }
        $bewerbung->abschliessen($gruende, [] === $maengel ? null : $this->verschluesselung()->verschluesseln((string) json_encode($maengel)), $am);
        if ($freigeben) {
            $bewerbung->freigeben(Bewerbungsvorbereitung::pruefsumme(self::ALTER_TEXT), $am);
        }
        if ($probelaufVerschickt) {
            $bewerbung->verschickt(true, $this->verschluesselung()->verschluesseln(self::FIRMA_ADRESSE), false, $verschluesselt, [], new \DateTimeImmutable('2026-12-21 10:00:00'));
        }
        if ($versandUnklar) {
            $bewerbung->versandUnklar($am);
        }
        if ($gescheitert) {
            $bewerbung->scheitern('Anthropic war nicht erreichbar.', $am);
        }
        if (null !== $ueberarbeitetUndZurueckgeholtMit) {
            // „Überarbeiten“ (eigener Prompt, eigene prompt_version), danach „Rückgängig“: der Text der Vorbereitung ist zurück
            $anschreiben->ueberarbeitungUebernehmen($this->verschluesselung()->verschluesseln('Überarbeiteter Text.'), 'claude-sonnet-5-5', $ueberarbeitetUndZurueckgeholtMit, $am->modify('+1 day'));
            self::assertTrue($anschreiben->rueckgaengig($am->modify('+1 day +1 minute')));
        }
        if (null !== $entwurfDanach) {
            // „Neu entwerfen“ mit prompts/anschreiben.md (Version unter 4) ersetzt den Text der Vorbereitung
            $anschreiben->entwurfUebernehmen($this->verschluesselung()->verschluesseln($entwurfDanach), 'claude-sonnet-5-5', 3, $am->modify('+1 day'));
        }
        if (null !== $anschreibenText) {
            $anschreiben->textAendern($this->verschluesselung()->verschluesseln($anschreibenText), $am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->persist($anschreiben);
        $this->em()->persist($bewerbung);
        $this->em()->flush();
        if ($probelaufVerschickt) {
            $this->em()->getConnection()->executeStatement('UPDATE automatische_bewerbung SET versand_vermerkt_am = ? WHERE id = ?', ['2026-12-21 10:00:00', $bewerbung->getId()]);
        }

        return $bewerbung;
    }

    private function text(AutomatischeBewerbung $bewerbung): string
    {
        return $this->verschluesselung()->entschluesseln((string) $this->anschreiben($bewerbung)->getText());
    }

    private function anschreiben(AutomatischeBewerbung $bewerbung): Anschreiben
    {
        return self::getContainer()->get(AnschreibenRepository::class)->vonSichtung($bewerbung->getSichtung()) ?? self::fail();
    }

    private function neu(AutomatischeBewerbung $bewerbung): AutomatischeBewerbung
    {
        $this->em()->clear();

        return self::getContainer()->get(AutomatischeBewerbungRepository::class)->find($bewerbung->getId()) ?? self::fail();
    }

    /**
     * @return list<string>
     */
    private static function empfaenger(Email $mail): array
    {
        return array_values(array_map(static fn ($adresse): string => $adresse->getAddress(), $mail->getTo()));
    }

    private function versand(): AutomatischeBewerbungVersand
    {
        return self::getContainer()->get(AutomatischeBewerbungVersand::class);
    }

    private function verschluesselung(): ApiKeyVerschluesselung
    {
        return self::getContainer()->get(ApiKeyVerschluesselung::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\KiFreigabe;

use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\KiFunktion;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\BewertungenNachholen;
use App\Message\TrefferBewerten;
use App\Message\TrefferNeuBewerten;
use App\MessageHandler\BewertungenNachholenMessageHandler;
use App\MessageHandler\TrefferBewertenMessageHandler;
use App\MessageHandler\TrefferNeuBewertenMessageHandler;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\AeltereTreffer;
use App\Service\Bewertung\NeuBewerten;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\Llm\Kalendertag;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Trefferliste\ErsteSchritteAbfrage;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Bewerten, Nachholen, „ältere Treffer bewerten“ und „alle offenen neu bewerten“ über eine aktive KI-Freigabe
 * (ADR 0008, #196): mit dem Key des Admins, automatisch nur Treffer nach der Zustimmung (K7 analog), und nach dem
 * Ausschalten enden eingereihte Messages ohne Call und ohne Fehler.
 */
final class KiFreigabeBewertenTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use AsyncNachrichten;
    use ClockSensitiveTrait;

    private const string KEY_ADMIN = 'sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz';
    /** Zustimmung zur Freigabe */
    private const string ZUGESTIMMT = '2026-12-05 10:00:00';

    private LlmAnbieterAttrappe $anbieter;
    private Jobsuchender $admin;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'score' => 70,
            'begruendung' => 'Passt.',
            'pro' => ['Symfony'],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ]);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        $this->admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($this->admin, self::KEY_ADMIN);
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->em()->persist(new Kandidatenprofil($this->anna, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable('2026-11-01')));
        $this->em()->flush();
        $this->kiFreigabeAnlegen($this->anna, $this->admin, zugestimmtAm: self::ZUGESTIMMT);
    }

    public function testEinNeuerTrefferWirdMitDemKeyDesAdminsBewertetEinAeltererNicht(): void
    {
        $neu = $this->trefferAnlegen('Nach der Zustimmung', '2026-12-06 10:00:00');
        $alt = $this->trefferAnlegen('Vor der Zustimmung', '2026-12-04 10:00:00');
        $handler = self::getContainer()->get(TrefferBewertenMessageHandler::class);

        $handler(new TrefferBewerten((int) $neu->getId()));
        $handler(new TrefferBewerten((int) $alt->getId()));

        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertSame([$neu->getId()], $this->bewertete());
        $verbrauch = $this->em()->getRepository(LlmVerbrauch::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmKeyHerkunft::Admin, $verbrauch[0]->getKeyHerkunft());
    }

    public function testDasNachholenNimmtNurTrefferNachDerZustimmungImTageslimitDerFreigabe(): void
    {
        $this->em()->clear();
        $freigabe = self::getContainer()->get(KiFreigaben::class)->offeneVon($this->neu($this->anna));
        self::assertNotNull($freigabe);
        $freigabe->tageslimitAendern(2);
        $this->em()->flush();
        $this->trefferAnlegen('Vor der Zustimmung', '2026-12-04 10:00:00');
        $erster = $this->trefferAnlegen('Danach 1', '2026-12-06 10:00:00');
        $zweiter = $this->trefferAnlegen('Danach 2', '2026-12-07 10:00:00');
        $this->trefferAnlegen('Danach 3', '2026-12-08 10:00:00');
        // Ein anderer ohne Key und ohne Freigabe hält nichts auf
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->trefferAnlegen('Bert', '2026-12-06 10:00:00', $bert);

        $this->nachholen();

        self::assertSame([self::KEY_ADMIN, self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertSame([$erster->getId(), $zweiter->getId()], $this->bewertete(), 'zwei Calls, dann ist das Tageslimit der Freigabe erreicht');
    }

    /**
     * Anschreiben über den Key des Admins haben ihr eigenes Tageslimit (#288): Sie halten auch das Nachholen nicht auf.
     */
    public function testAnschreibenUeberDenAdminZaehlenBeimNachholenNichtInsTageslimitDerFreigabe(): void
    {
        $this->em()->clear();
        $freigabe = self::getContainer()->get(KiFreigaben::class)->offeneVon($this->neu($this->anna));
        self::assertNotNull($freigabe);
        $freigabe->tageslimitAendern(1);
        $this->em()->flush();
        $this->em()->persist(new LlmVerbrauch($this->neu($this->anna), LlmZweck::Anschreiben, 'claude-sonnet-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00'), $this->neu($this->admin)));
        $this->em()->persist(new LlmVerbrauch($this->neu($this->anna), LlmZweck::Ueberarbeiten, 'claude-sonnet-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:30:00'), $this->neu($this->admin)));
        $this->em()->flush();
        $treffer = $this->trefferAnlegen('Danach', '2026-12-06 10:00:00');

        $this->nachholen();

        self::assertSame([$treffer->getId()], $this->bewertete());
    }

    /**
     * Lässt sich der eigene Key nicht entschlüsseln, läuft der Call über die Freigabe (LlmWegwahl). Dann gelten auch
     * fürs Nachholen deren Grenze („zugestimmt am“) und deren Tageslimit, nicht „hinterlegt am“ und das eigene Limit.
     */
    public function testMitNichtEntschluesselbaremEigenemKeyHoltDasNachholenUeberDieFreigabeNach(): void
    {
        // Hinterlegt nach der Zustimmung; das eigene Tageslimit würde nur einen Call erlauben
        $this->apiKeyNichtEntschluesselbar($this->anna, '2026-12-08 10:00:00');
        $this->jobsuchenderAendern($this->anna, static fn (Jobsuchender $j) => $j->setTageslimit(1));
        $this->trefferAnlegen('Vor der Zustimmung', '2026-12-04 10:00:00');
        $erster = $this->trefferAnlegen('Nach der Zustimmung, vor dem Hinterlegen 1', '2026-12-06 10:00:00');
        $zweiter = $this->trefferAnlegen('Nach der Zustimmung, vor dem Hinterlegen 2', '2026-12-07 10:00:00');
        $dritter = $this->trefferAnlegen('Nach dem Hinterlegen', '2026-12-09 10:00:00');

        $this->nachholen();

        self::assertSame([self::KEY_ADMIN, self::KEY_ADMIN, self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertSame([$erster->getId(), $zweiter->getId(), $dritter->getId()], $this->bewertete());
    }

    /**
     * Gegenprobe: Mit gültigem eigenem Key gelten weiter „hinterlegt am“ und das eigene Tageslimit, auch wenn eine
     * Freigabe aktiv ist; Treffer zwischen Zustimmung und Hinterlegen bleiben dem Bewerten von Hand.
     */
    public function testMitGueltigemEigenemKeyHoltDasNachholenNurNachDessenGrenzeUndLimitNach(): void
    {
        $this->apiKeyHinterlegen($this->anna, self::TEST_API_KEY, '2026-12-08 10:00:00');
        $this->jobsuchenderAendern($this->anna, static fn (Jobsuchender $j) => $j->setTageslimit(1));
        $this->trefferAnlegen('Nach der Zustimmung, vor dem Hinterlegen', '2026-12-06 10:00:00');
        $erster = $this->trefferAnlegen('Nach dem Hinterlegen 1', '2026-12-09 10:00:00');
        $this->trefferAnlegen('Nach dem Hinterlegen 2', '2026-12-09 11:00:00');

        $this->nachholen();

        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys, 'eigenes Tageslimit 1');
        self::assertSame([$erster->getId()], $this->bewertete());
    }

    public function testRuhtDieFreigabeHoltDasNachholenNichtsNach(): void
    {
        $this->apiKeyAlsUngueltigMarkieren($this->admin, new \DateTimeImmutable('2026-12-09 10:00:00'));
        $this->trefferAnlegen('Danach', '2026-12-06 10:00:00');

        $this->nachholen();

        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testNachDemAusschaltenEndenEingereihteMessagesOhneCallUndOhneFehler(): void
    {
        $neu = $this->trefferAnlegen('Nach der Zustimmung', '2026-12-06 10:00:00');
        $offen = $this->trefferAnlegen('Noch offen', '2026-12-07 10:00:00');
        self::getContainer()->get(KiFreigaben::class)->schalten($this->neu($this->admin), $this->neu($this->anna), [], 300);

        self::getContainer()->get(TrefferBewertenMessageHandler::class)(new TrefferBewerten((int) $neu->getId()));
        self::getContainer()->get(TrefferNeuBewertenMessageHandler::class)(new TrefferNeuBewerten((int) $offen->getId(), new \DateTimeImmutable()));
        self::getContainer()->get(BewertungenNachholenMessageHandler::class)(new BewertungenNachholen());

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewertete());
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class), 'nichts auf den nächsten Tag verschoben');
    }

    public function testAeltereTrefferSindDieVorDerZustimmungUndWerdenUeberDenAdminBewertet(): void
    {
        $alt = $this->trefferAnlegen('Vor der Zustimmung', '2026-12-04 10:00:00');
        $this->trefferAnlegen('Nach der Zustimmung', '2026-12-06 10:00:00');
        $aeltere = self::getContainer()->get(AeltereTreffer::class);

        self::assertNull($aeltere->sperrgrund($this->anna));
        self::assertSame(1, $aeltere->anzahl($this->anna));
        self::assertSame(300, $aeltere->rueckfrage($this->anna)->tageslimit, 'Tageslimit der Freigabe');
        self::assertSame(1, $aeltere->bewerten($this->anna));
        $handler = self::getContainer()->get(TrefferNeuBewertenMessageHandler::class);
        foreach ($this->asyncNachrichten(TrefferNeuBewerten::class) as $nachricht) {
            $handler($nachricht);
        }

        self::assertSame([self::KEY_ADMIN], $this->anbieter->apiKeys);
        self::assertSame([$alt->getId()], $this->bewertete());
    }

    public function testAlleOffenenNeuBewertenGehtUeberDieFreigabe(): void
    {
        $this->trefferAnlegen('Vor der Zustimmung', '2026-12-04 10:00:00');
        $this->trefferAnlegen('Nach der Zustimmung', '2026-12-06 10:00:00');
        $neuBewerten = self::getContainer()->get(NeuBewerten::class);

        self::assertNull($neuBewerten->sperrgrund($this->anna));
        self::assertSame(2, $neuBewerten->alleOffenen($this->anna));
        $handler = self::getContainer()->get(TrefferNeuBewertenMessageHandler::class);
        foreach ($this->asyncNachrichten(TrefferNeuBewerten::class) as $nachricht) {
            $handler($nachricht);
        }

        self::assertSame([self::KEY_ADMIN, self::KEY_ADMIN], $this->anbieter->apiKeys);
    }

    /**
     * Je Funktion (#287): Wer über die Freigabe nur Vorausfüllen hat, gilt für Bewertung, Nachholen, „neu bewerten“,
     * „ältere Treffer bewerten“, „Erste Schritte“ und Tagesmail als Konto ohne KI.
     */
    public function testWerNurVorausfuellenHatGiltFuersBewertenAlsKontoOhneKi(): void
    {
        $this->funktionenSetzen([KiFunktion::Vorausfuellen]);
        $treffer = $this->trefferAnlegen('Nach der Zustimmung', '2026-12-06 10:00:00');
        $this->trefferAnlegen('Vor der Zustimmung', '2026-12-04 10:00:00');
        $anna = $this->neu($this->anna);

        self::getContainer()->get(TrefferBewertenMessageHandler::class)(new TrefferBewerten((int) $treffer->getId()));
        $this->nachholen();
        self::assertSame([], $this->anbieter->anfragen, 'weder bewertet noch nachgeholt');
        self::assertNull(self::getContainer()->get(SichtungRepository::class)->naechsterTrefferZumNachholen(Kalendertag::beginn(new \DateTimeImmutable()), 300), 'die Datenbankabfrage beim Nachholen');

        self::assertStringContainsString('Bewerten ist in deiner KI-Freigabe nicht freigegeben', (string) self::getContainer()->get(NeuBewerten::class)->sperrgrund($anna));
        self::assertNotNull(self::getContainer()->get(AeltereTreffer::class)->sperrgrund($anna));
        self::assertSame(0, self::getContainer()->get(AeltereTreffer::class)->anzahl($anna));
        $ersteSchritte = self::getContainer()->get(ErsteSchritteAbfrage::class)->abfragen($this->jobsuchendenOhneTreffer(), []);
        self::assertNotNull($ersteSchritte);
        self::assertFalse($ersteSchritte->kiFreigabeAktiv, 'Erste Schritte');
        self::assertFalse(self::getContainer()->get(Tagesmailauswahl::class)->bewertungAbWann($anna), 'Tagesmail: Konto ohne KI');
    }

    /**
     * Automatisch bewertet und nachgeholt werden Treffer ab der Zustimmung zu Bewerten, nicht ab der zu Vorausfüllen
     * (#287), auch in der Datenbankabfrage beim Nachholen.
     */
    public function testAutomatischBewertetWirdAbDerZustimmungZumBewerten(): void
    {
        $this->funktionenSetzen([KiFunktion::Vorausfuellen]);
        $this->funktionenSetzen(KiFunktion::cases(), zustimmenAm: '2026-12-07 10:00:00');
        $davor = $this->trefferAnlegen('Nach Vorausfüllen, vor Bewerten', '2026-12-06 10:00:00');
        $danach = $this->trefferAnlegen('Nach der Zustimmung zum Bewerten', '2026-12-08 10:00:00');

        $this->nachholen();

        self::assertSame([$danach->getId()], $this->bewertete());
        self::assertSame(1, self::getContainer()->get(AeltereTreffer::class)->anzahl($this->neu($this->anna)), 'der davor gehört zu „ältere Treffer bewerten“');
        self::assertNotNull($davor->getId());
        self::assertEquals(new \DateTimeImmutable('2026-12-07 10:00:00'), self::getContainer()->get(Tagesmailauswahl::class)->bewertungAbWann($this->neu($this->anna)));
    }

    /**
     * Deployment und Rollback (Konzept § 4.10): Die Version vor #287 liest `zugestimmt_am` als Zustimmung zur ganzen
     * Freigabe, also auch zum Vorausfüllen. Hat der Jobsuchende nur dem Bewerten zugestimmt, bleibt die Spalte leer;
     * die neue Version bewertet und holt trotzdem nach. Erst mit der Zustimmung zum Vorausfüllen steht sie, mit der
     * späteren der beiden Zustimmungen.
     */
    public function testDieVersionDavorLiestKeineZustimmungSolangeVorausfuellenNichtZugestimmtIst(): void
    {
        $this->funktionenSetzen([KiFunktion::Bewerten]);
        $this->funktionenSetzen(KiFunktion::cases());
        $verbindung = $this->em()->getConnection();
        $zugestimmtAm = fn (): mixed => $verbindung->fetchOne('SELECT zugestimmt_am FROM ki_freigabe WHERE jobsuchender_id = ?', [$this->anna->getId()]);
        self::assertNull($zugestimmtAm(), 'Vorausfüllen wartet: die Version davor sieht keine Zustimmung');
        $treffer = $this->trefferAnlegen('Nach der Zustimmung zum Bewerten', '2026-12-06 10:00:00');

        $this->nachholen();

        self::assertSame([$treffer->getId()], $this->bewertete(), 'die neue Version bewertet über die Freigabe');
        self::assertFalse(self::getContainer()->get(Llm::class)->zustand($this->neu($this->anna), KiFunktion::Vorausfuellen)->istBereit());

        $this->em()->clear();
        $freigabe = self::getContainer()->get(KiFreigaben::class)->offeneVon($this->neu($this->anna));
        self::assertNotNull($freigabe);
        $freigabe->zustimmen([KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-08 10:00:00'));
        $this->em()->flush();

        self::assertSame('2026-12-08 10:00:00', $zugestimmtAm());
    }

    public function testNachDemAbschaltenVonBewertenEndenEingereihteMessagesOhneCallUndOhneFehler(): void
    {
        $neu = $this->trefferAnlegen('Nach der Zustimmung', '2026-12-06 10:00:00');
        $offen = $this->trefferAnlegen('Noch offen', '2026-12-07 10:00:00');
        self::getContainer()->get(KiFreigaben::class)->schalten($this->neu($this->admin), $this->neu($this->anna), [KiFunktion::Vorausfuellen], 300);

        self::getContainer()->get(TrefferBewertenMessageHandler::class)(new TrefferBewerten((int) $neu->getId()));
        self::getContainer()->get(TrefferNeuBewertenMessageHandler::class)(new TrefferNeuBewerten((int) $offen->getId(), new \DateTimeImmutable()));
        self::getContainer()->get(BewertungenNachholenMessageHandler::class)(new BewertungenNachholen());

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewertete());
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class), 'nichts auf den nächsten Tag verschoben');
    }

    /**
     * Rollback (Konzept § 4.10): Die Version vor #287 beendet die Freigabe und erteilt sie neu, ohne die Spalten je
     * Funktion zu kennen; dort stehen noch die alten Zustimmungen. Nach dem erneuten Deployment gelten sie nicht: Erst
     * die Zustimmung zur neuen Freigabe (in der Version davor für beide Funktionen) macht sie wirksam.
     */
    public function testNachEinemRollbackGeltenAlteZustimmungenNichtFuerEineNeuErteilteFreigabe(): void
    {
        $verbindung = $this->em()->getConnection();
        $anna = ['jobsuchender_id' => $this->anna->getId()];
        // Wie die Version davor: beenden() setzt nur „beendet am“, neuErteilen() „erteilt am“ neu und „zugestimmt am“ auf null
        $verbindung->update('ki_freigabe', ['beendet_am' => '2026-12-06 09:00:00'], $anna);
        $verbindung->update('ki_freigabe', ['erteilt_am' => '2026-12-07 09:00:00', 'zugestimmt_am' => null, 'beendet_am' => null], $anna);
        $this->em()->clear();
        $treffer = $this->trefferAnlegen('Nach der neuen Freigabe', '2026-12-08 10:00:00');

        self::getContainer()->get(TrefferBewertenMessageHandler::class)(new TrefferBewerten((int) $treffer->getId()));
        $this->nachholen();
        self::assertSame([], $this->anbieter->anfragen, 'ohne Zustimmung zur neuen Freigabe kein Call über den Admin');
        self::assertNull(self::getContainer()->get(SichtungRepository::class)->naechsterTrefferZumNachholen(Kalendertag::beginn(new \DateTimeImmutable()), 300), 'die Datenbankabfrage beim Nachholen');
        $llm = self::getContainer()->get(Llm::class);
        foreach (KiFunktion::cases() as $funktion) {
            self::assertFalse($llm->zustand($this->neu($this->anna), $funktion)->istBereit(), $funktion->value);
        }

        // Stimmt Anna in der Version davor zu, gilt die neue Freigabe für beide Funktionen ab da
        $verbindung->update('ki_freigabe', ['zugestimmt_am' => '2026-12-09 09:00:00'], $anna);
        $this->em()->clear();
        $danach = $this->trefferAnlegen('Nach der neuen Zustimmung', '2026-12-09 10:00:00');

        $this->nachholen();

        self::assertSame([$danach->getId()], $this->bewertete());
        foreach ([KiFunktion::Bewerten, KiFunktion::Vorausfuellen] as $funktion) {
            self::assertTrue($llm->zustand($this->neu($this->anna), $funktion)->istBereit(), $funktion->value);
        }
        self::assertFalse($llm->zustand($this->neu($this->anna), KiFunktion::Anschreiben)->istBereit(), 'Anschreiben gibt die Version davor nicht frei');
    }

    /**
     * Setzt die Funktionen der Freigabe wie der Admin; dazugekommene stimmt der Jobsuchende zu $zustimmenAm zu.
     *
     * @param list<KiFunktion> $funktionen
     */
    private function funktionenSetzen(array $funktionen, ?string $zustimmenAm = null): void
    {
        $this->em()->clear();
        $freigabe = self::getContainer()->get(KiFreigaben::class)->offeneVon($this->neu($this->anna));
        self::assertNotNull($freigabe);
        [$dazu] = $freigabe->funktionenSetzen($funktionen, new \DateTimeImmutable('2026-12-06 09:00:00'));
        if (null !== $zustimmenAm) {
            $freigabe->zustimmen($dazu, new \DateTimeImmutable($zustimmenAm));
        }
        $this->em()->flush();
    }

    /**
     * Ein zweites Konto ohne Treffer mit derselben Freigabe nur für Vorausfüllen, für „Erste Schritte“.
     */
    private function jobsuchendenOhneTreffer(): Jobsuchender
    {
        $carla = $this->jobsuchendenAnlegen('carla@example.org');
        $this->kiFreigabeAnlegen($carla, $this->admin, funktionen: [KiFunktion::Vorausfuellen]);

        return $this->neu($carla);
    }

    /**
     * Ein ganzer Lauf des Nachholens: die Message des Schedulers und jeder Schritt, den sie hinterherschickt.
     */
    private function nachholen(): void
    {
        $handler = self::getContainer()->get(BewertungenNachholenMessageHandler::class);
        $handler(new BewertungenNachholen());
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(TransportInterface::class, $transport);
        self::assertInstanceOf(MessageCountAwareInterface::class, $transport);
        for ($runde = 0; $runde < 50 && $transport->getMessageCount() > 0; ++$runde) {
            foreach ($transport->get() as $umschlag) {
                $transport->ack($umschlag);
                $schritt = $umschlag->getMessage();
                if ($schritt instanceof BewertungenNachholen) {
                    $handler($schritt);
                }
            }
        }
        self::assertSame(0, $transport->getMessageCount(), 'Das Nachholen endet.');
    }

    private function trefferAnlegen(string $titel, string $trefferSeit, ?Jobsuchender $jobsuchender = null): Sichtung
    {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $sichtung = new Sichtung($this->neu($jobsuchender ?? $this->anna), $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @return list<int|null>
     */
    private function bewertete(): array
    {
        $this->em()->clear();

        return array_map(
            static fn (Bewertung $bewertung): ?int => $bewertung->getSichtung()->getId(),
            $this->em()->getRepository(Bewertung::class)->findBy([], ['id' => 'ASC']),
        );
    }

    private function neu(Jobsuchender $jobsuchender): Jobsuchender
    {
        $geladen = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($geladen);

        return $geladen;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

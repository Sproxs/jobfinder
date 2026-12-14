<?php

declare(strict_types=1);

namespace App\Tests\Service\KiFreigabe;

use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\BewertungenNachholen;
use App\Message\TrefferBewerten;
use App\Message\TrefferNeuBewerten;
use App\MessageHandler\BewertungenNachholenMessageHandler;
use App\MessageHandler\TrefferBewertenMessageHandler;
use App\MessageHandler\TrefferNeuBewertenMessageHandler;
use App\Service\Bewertung\AeltereTreffer;
use App\Service\Bewertung\NeuBewerten;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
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
        self::getContainer()->get(KiFreigaben::class)->schalten($this->neu($this->admin), $this->neu($this->anna), false, 300);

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

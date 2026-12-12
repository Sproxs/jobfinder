<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Service\Status\Ampel;
use App\Service\Status\Auslastung;
use App\Service\Status\Auslastungsabfrage;
use App\Service\Status\Speicherplatz;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\SpeicherplatzAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Auslastung für die Statusseite (#136, Konzept § 4.7): Warteschlange, BA-Läufe, Umfang, Speicherplatz, Ampel.
 */
final class AuslastungsabfrageTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const int GB = 1024 * 1024 * 1024;

    private EntityManagerInterface $em;
    private bool $speicherplatzGesetzt = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        // in der Zeitzone von PHP, wie die Zeitpunkte der Läufe; so laufen die Tests in jeder Zeitzone gleich
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:00:00'));
    }

    private function auslastung(?int $frei = 50 * self::GB, bool $heartbeatUeberfaellig = false): Auslastung
    {
        // nur einmal je Test: Ein schon benutzter Dienst lässt sich nicht mehr ersetzen
        if (!$this->speicherplatzGesetzt) {
            self::getContainer()->set(Speicherplatz::class, new SpeicherplatzAttrappe($frei));
            $this->speicherplatzGesetzt = true;
        }

        return self::getContainer()->get(Auslastungsabfrage::class)->abfragen($heartbeatUeberfaellig);
    }

    private function laufAnlegen(string $gestartet, ?string $beendet, QuellenLaufArt $art = QuellenLaufArt::Regulaer): void
    {
        $lauf = new QuellenLauf('ba', $art, 'was=PHP', new \DateTimeImmutable($gestartet), 'schluessel');
        if (null !== $beendet) {
            $lauf->beenden(new \DateTimeImmutable($beendet), abgerufen: 1, neu: 0, aktualisiert: 1, vollstaendig: true);
        }
        $this->em->persist($lauf);
        $this->em->flush();
    }

    /**
     * Der Doctrine-Transport speichert seine Zeitpunkte in UTC; die Angabe hier ist Ortszeit (Zeitzone von PHP).
     */
    private function messageAnlegen(string $faelligAb, ?string $inArbeitSeit = null): void
    {
        $utc = new \DateTimeZone('UTC');
        $faelligAbUtc = (new \DateTimeImmutable($faelligAb))->setTimezone($utc)->format('Y-m-d H:i:s');
        self::getContainer()->get(Connection::class)->insert('messenger_messages', [
            'body' => '{}',
            'headers' => '{}',
            'queue_name' => 'default',
            'created_at' => $faelligAbUtc,
            'available_at' => $faelligAbUtc,
            'delivered_at' => null === $inArbeitSeit ? null : (new \DateTimeImmutable($inArbeitSeit))->setTimezone($utc)->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords, bool $aktiv = true): void
    {
        $am = new \DateTimeImmutable('2026-11-20 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 25;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $jobsuchender->setWohnort('München', 48.137, 11.575);
        $this->em->persist($suchprofil);
        $this->em->flush();
    }

    public function testOhneDatenIstAllesLeerUndGruen(): void
    {
        $auslastung = $this->auslastung();

        self::assertSame(Ampel::Gruen, $auslastung->ampel->ampel);
        self::assertCount(1, $auslastung->warteschlangen);
        self::assertSame(0, $auslastung->warteschlangen[0]->wartend);
        self::assertNull($auslastung->regulaererLauf);
        self::assertNull($auslastung->offenerRegulaererLauf);
        self::assertNull($auslastung->vollAbgleich);
        self::assertNull($auslastung->offenerVollAbgleich);
        self::assertSame(4 * 3600, $auslastung->taktSekunden);
        self::assertSame(0, $auslastung->umfang->jobsuchende);
        self::assertSame(0, $auslastung->umfang->aktiveSuchprofile);
        self::assertSame(0, $auslastung->umfang->baAbfragenProLauf);
        self::assertSame(0, $auslastung->umfang->stellenMitAktiverAnzeige);
        self::assertSame(50 * self::GB, $auslastung->freierSpeicherBytes);
        self::assertGreaterThan(1024 * 1024, $auslastung->datenbankBytes);
    }

    public function testUmfangZaehltServerweit(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->jobsuchendenAnlegen('ohne-suchprofil@example.org');
        // Unbestätigte Konten zählen nicht zum Umfang (Konzept § 4.7: bestätigte Jobsuchende)
        $this->em->persist(new Jobsuchender('unbestaetigt@example.org', new \DateTimeImmutable('2026-11-25 08:00:00')));
        $this->suchprofilAnlegen($anna, ['PHP', 'Symfony']);
        $this->suchprofilAnlegen($anna, ['Java'], aktiv: false);
        // dieselbe Abfrage wie bei Anna: wird zusammengelegt
        $this->suchprofilAnlegen($ben, ['PHP']);

        $gesehen = new \DateTimeImmutable('2026-11-25 08:00:00');
        $mitZweiAnzeigen = new Stelle('Muster GmbH', 'Entwicklerin', $gesehen);
        $this->em->persist($mitZweiAnzeigen);
        $this->em->persist(new Anzeige($mitZweiAnzeigen, 'ba', 'A-1', $gesehen));
        $this->em->persist(new Anzeige($mitZweiAnzeigen, Anzeige::QUELLE_MANUELL, 'M-1', $gesehen, $anna));
        // nur eine manuelle Anzeige (privat, #140): zählt serverweit mit, „gleich welcher Quelle“
        $nurManuell = new Stelle('Privat GmbH', 'Entwicklerin', $gesehen);
        $this->em->persist($nurManuell);
        $this->em->persist(new Anzeige($nurManuell, Anzeige::QUELLE_MANUELL, 'M-2', $gesehen, $ben));
        $teilsVerschwunden = new Stelle('Beispiel AG', 'Entwickler', $gesehen);
        $this->em->persist($teilsVerschwunden);
        $verschwunden = new Anzeige($teilsVerschwunden, 'ba', 'A-2', $gesehen);
        $verschwunden->alsVerschwundenMarkieren($gesehen);
        $this->em->persist($verschwunden);
        $this->em->persist(new Anzeige($teilsVerschwunden, 'arbeitnow', 'A-3', $gesehen));
        $ohneAktive = new Stelle('Alt GmbH', 'Entwickler', $gesehen);
        $this->em->persist($ohneAktive);
        $weg = new Anzeige($ohneAktive, 'ba', 'A-4', $gesehen);
        $weg->alsVerschwundenMarkieren($gesehen);
        $this->em->persist($weg);
        $this->em->flush();

        $umfang = $this->auslastung()->umfang;

        self::assertSame(3, $umfang->jobsuchende);
        self::assertSame(2, $umfang->aktiveSuchprofile);
        self::assertSame(2, $umfang->baAbfragenProLauf);
        self::assertSame(3, $umfang->stellenMitAktiverAnzeige);
    }

    public function testLaufzeitenDerBaLaeufeUndVergleichMitDemTakt(): void
    {
        $this->laufAnlegen('2026-11-25 04:30:00', '2026-11-25 04:40:00');
        $this->laufAnlegen('2026-11-25 04:30:00', '2026-11-25 05:18:00');
        $this->laufAnlegen('2026-11-21 03:00:00', '2026-11-21 05:30:00', QuellenLaufArt::VollAbgleich);

        $auslastung = $this->auslastung();

        self::assertNotNull($auslastung->regulaererLauf);
        self::assertSame(2, $auslastung->regulaererLauf->abfragen);
        self::assertSame(48 * 60, $auslastung->regulaererLauf->sekunden($auslastung->zeitpunkt));
        self::assertSame(20, $auslastung->prozentDesTakts($auslastung->regulaererLauf));
        self::assertNull($auslastung->offenerRegulaererLauf);
        self::assertNotNull($auslastung->vollAbgleich);
        self::assertSame(9000, $auslastung->vollAbgleich->sekunden($auslastung->zeitpunkt));
        self::assertSame(Ampel::Gruen, $auslastung->ampel->ampel, 'der Voll-Abgleich darf länger dauern als der Takt');
    }

    public function testEinLangerRegulaererLaufFaerbtDieAmpel(): void
    {
        $this->laufAnlegen('2026-11-25 04:30:00', '2026-11-25 07:00:00');

        $ampel = $this->auslastung()->ampel;

        self::assertSame(Ampel::Gelb, $ampel->ampel);
        self::assertStringContainsString('2 Std. 30 Min.', $ampel->gruende[0]->text);
    }

    public function testEinOffenerLaufZaehltMitSeinerBisherigenLaufzeit(): void
    {
        $this->laufAnlegen('2026-11-25 00:30:00', '2026-11-25 00:40:00');
        $this->laufAnlegen('2026-11-25 04:30:00', '2026-11-25 04:31:00');
        $this->laufAnlegen('2026-11-25 04:30:00', null);

        $auslastung = $this->auslastung();

        self::assertNotNull($auslastung->regulaererLauf);
        self::assertSame('00:30', $auslastung->regulaererLauf->gestartet->format('H:i'));
        self::assertNotNull($auslastung->offenerRegulaererLauf);
        self::assertSame(2, $auslastung->offenerRegulaererLauf->abfragen);
        self::assertSame(1, $auslastung->offenerRegulaererLauf->beendeteAbfragen);
        // seit 04:30 offen, jetzt 10:00: länger als der Takt von 4 Stunden
        self::assertSame(Ampel::Rot, $auslastung->ampel->ampel);
    }

    public function testStauInDerWarteschlangeFaerbtDieAmpelMessagesFuerSpaeterNicht(): void
    {
        $this->messageAnlegen('2026-11-26 00:00:00');
        self::assertSame(Ampel::Gruen, $this->auslastung()->ampel->ampel);

        $this->messageAnlegen('2026-11-25 09:40:00');
        self::assertSame(Ampel::Gelb, $this->auslastung()->ampel->ampel);

        $this->messageAnlegen('2026-11-25 08:59:00');
        self::assertSame(Ampel::Rot, $this->auslastung()->ampel->ampel);
    }

    public function testEineMessageInArbeitIstKeinStau(): void
    {
        // der Worker arbeitet seit 08:01 an einer einzigen langen Message, sonst wartet nichts
        $this->messageAnlegen('2026-11-25 08:00:00', inArbeitSeit: '2026-11-25 08:01:00');

        $auslastung = $this->auslastung();

        self::assertSame(Ampel::Gruen, $auslastung->ampel->ampel);
        self::assertSame([], $auslastung->ampel->gruende);
        self::assertSame(0, $auslastung->warteschlangen[0]->wartend);
        self::assertSame(1, $auslastung->warteschlangen[0]->inArbeit);
    }

    public function testUeberfaelligerHeartbeatIstRot(): void
    {
        self::assertSame(Ampel::Rot, $this->auslastung(heartbeatUeberfaellig: true)->ampel->ampel);
    }

    public function testWenigFreierSpeicherplatzIstRot(): void
    {
        $auslastung = $this->auslastung(frei: self::GB);

        self::assertSame(Ampel::Rot, $auslastung->ampel->ampel);
        self::assertSame(self::GB, $auslastung->freierSpeicherBytes);
    }
}

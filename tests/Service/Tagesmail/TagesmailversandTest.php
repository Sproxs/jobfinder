<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\EventSubscriber\TagesmailScheitern;
use App\Message\TagesmailSenden;
use App\Repository\JobsuchenderRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Konto\Mailversand;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Status\Tagesmailversandabfrage;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Tagesmail\Tagesmail;
use App\Service\Tagesmail\TagesmailAbbestellung;
use App\Service\Tagesmail\TagesmailNichtVerschickt;
use App\Service\Tagesmail\Tagesmailversand;
use App\Service\Termin\TerminAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\MailTransportAttrappe;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface as SymfonyEventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Regelmäßiger Versand der Tagesmail (Konzept § 4.8, #260): fällige Konten einplanen, je Konto ein Durchlauf, jeder
 * Treffer wird einmal geprüft, vermerkt wird erst nach angenommenem Versand.
 */
final class TagesmailversandTest extends KernelTestCase
{
    use LlmBauen;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-25 07:00:00';
    private const string EINGESCHALTET = '2026-12-24 10:00:00';
    private const string KEY_AM = '2026-12-01 00:00:00';

    /** Zeitzone von PHP vor dem Test; die CI läuft in UTC, Container und Server in Europe/Berlin (docker/php/php.ini) */
    private string $zeitzoneVorher;

    protected function setUp(): void
    {
        // Die Tagesmail rechnet in Europe/Berlin, die Zeitpunkte in der Datenbank stehen in der Zeitzone von PHP: wie
        // in Produktion beides Europe/Berlin, damit die Uhrzeiten der Tests eindeutig sind.
        $this->zeitzoneVorher = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->set(Llm::class, $this->llmBauen(new LlmAnbieterAttrappe(daten: [])));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->zeitzoneVorher);
    }

    public function testVermerktDieTrefferDerMailAuchDieWeiterenUndDieGescheitertenAberNichtDieWartenden(): void
    {
        $anna = $this->konto('anna@example.org');
        $inDerMail = [];
        for ($i = 1; $i <= 16; ++$i) {
            $inDerMail[] = $this->bewerten($this->treffer($anna, 'Treffer '.$i, '2026-12-24 12:00:00'), 80);
        }
        $gescheitert = [
            $this->bewerten($this->treffer($anna, 'Score 50', '2026-12-24 12:00:00'), 50),
            $this->bewerten($this->treffer($anna, 'Interessant', '2026-12-24 12:00:00', Bewerbungsstand::Interessant), 95),
            $this->treffer($anna, 'Verworfen ohne Bewertung', '2026-12-24 12:00:00', Bewerbungsstand::Verworfen),
            $this->bewerten($this->treffer($anna, 'Nicht mehr ausgeschrieben', '2026-12-24 12:00:00', anzeigeVerschwunden: true), 95),
            $this->treffer($anna, 'Nicht mehr ausgeschrieben ohne Bewertung', '2026-12-24 12:00:00', anzeigeVerschwunden: true),
            $this->bewerten($this->treffer($anna, 'Manuell aufgenommen', '2026-12-24 12:00:00', manuellAufgenommen: true), 95),
        ];
        $wartet = $this->treffer($anna, 'Wartet auf Bewertung', '2026-12-24 12:00:00');
        $vorDemEinschalten = $this->bewerten($this->treffer($anna, 'Vor dem Einschalten', '2026-12-24 09:59:59'), 95);
        $keinTreffer = $this->bewerten($this->treffer($anna, 'Kein Treffer', '2026-12-24 12:00:00', treffer: false), 95);
        $bernds = $this->bewerten($this->treffer($this->konto('bernd@example.org'), 'Bernds Treffer', '2026-12-24 12:00:00'), 95);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertEmailCount(1);
        $mail = $this->letzteMail();
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('Jobfinder: 16 neue Treffer', $mail->getSubject());
        self::assertStringContainsString('und 1 weiterer', (string) $mail->getTextBody());

        foreach ([...$inDerMail, ...$gescheitert] as $sichtung) {
            self::assertSame(self::JETZT, $this->geprueftAm($sichtung), $sichtung->getStelle()->getTitel());
        }
        foreach ([$wartet, $vorDemEinschalten, $keinTreffer, $bernds] as $sichtung) {
            self::assertNull($this->geprueftAm($sichtung), $sichtung->getStelle()->getTitel());
        }

        $anna = $this->neuGeladen($anna);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anna->getTagesmailZuletztGeprueftAm());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anna->getLetzteTagesmailAm());
    }

    public function testEinGepruefterTrefferKommtNieWiederAuchNachNeuerBewertungOderWennErWiederTrefferWird(): void
    {
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $mailserver = new MailTransportAttrappe($this->dispatcher());
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $gemeldet = $this->bewerten($this->treffer($anna, 'Gemeldet', '2026-12-24 12:00:00'), 80);
        $zuNiedrig = $this->bewerten($this->treffer($anna, 'Zu niedrig', '2026-12-24 12:00:00'), 60);
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(1, $mailserver->angenommen);
        self::assertSame(['Gemeldet'], $this->titelInDerMail($mailserver->angenommen[0]));

        // Am nächsten Tag: beide neu bewertet, der gemeldete fällt zurück und wird wieder Treffer
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $this->bewerten($gemeldet, 99, '2026-12-25 20:00:00');
        $this->bewerten($zuNiedrig, 90, '2026-12-25 20:00:00');
        $gemeldet->ergebnisUebernehmen(new Sichtungsergebnis([], []), new \DateTimeImmutable('2026-12-25 21:00:00'));
        $this->em()->flush();
        self::assertFalse($gemeldet->istTreffer());
        $gemeldet->ergebnisUebernehmen(new Sichtungsergebnis([$this->standardSuchprofilId($anna)], []), new \DateTimeImmutable('2026-12-25 22:00:00'));
        $this->em()->flush();
        self::assertTrue($gemeldet->istTreffer());

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertCount(1, $mailserver->angenommen, 'keine zweite Mail');
        self::assertSame(self::JETZT, $this->geprueftAm($gemeldet), 'bleibt beim ersten Vermerk');
        self::assertSame(self::JETZT, $this->geprueftAm($zuNiedrig));
    }

    public function testEinWartenderTrefferKommtNachSeinerBewertungInDieNaechsteMail(): void
    {
        $anna = $this->konto('anna@example.org');
        $wartet = $this->treffer($anna, 'Wartet', '2026-12-24 12:00:00');
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertEmailCount(0);
        self::assertNull($this->geprueftAm($wartet));

        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $this->bewerten($wartet, 75, '2026-12-25 12:00:00');
        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertEmailCount(1);
        self::assertSame(['Wartet'], $this->titelInDerMail($this->letzteMail()));
        self::assertSame('2026-12-26 07:00:00', $this->geprueftAm($wartet));
    }

    /** Beispiel aus Kriterium 3: Ein Treffer, der um 8:30 Uhr entsteht, kommt erst in die nächste Mail. */
    public function testEinTrefferNachDemDurchlaufKommtErstInDieMailDesNaechstenTags(): void
    {
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $mailserver = new MailTransportAttrappe($this->dispatcher());
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $this->bewerten($this->treffer($anna, 'Von gestern', '2026-12-24 12:00:00'), 80);

        // 7:00 Uhr: Durchlauf mit dem Treffer von gestern
        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(1, $mailserver->angenommen);
        self::assertSame(['Von gestern'], $this->titelInDerMail($mailserver->angenommen[0]));

        // 8:30 Uhr: neuer Treffer, kurz darauf bewertet
        self::mockTime(new \DateTimeImmutable('2026-12-25 08:30:00'));
        $spaeter = $this->bewerten($this->treffer($anna, 'Um halb neun', '2026-12-25 08:30:00'), 85, '2026-12-25 08:35:00');

        // Die stündlichen Prüfungen am selben Tag planen nichts mehr ein
        foreach (['2026-12-25 09:00:00', '2026-12-25 12:00:00', '2026-12-25 23:00:00'] as $pruefung) {
            self::mockTime(new \DateTimeImmutable($pruefung));
            self::assertSame(0, $this->versand()->faelligeEinplanen(), $pruefung);
        }
        self::assertCount(1, $mailserver->angenommen, 'keine zweite Mail am selben Tag');
        self::assertNull($this->geprueftAm($spaeter));

        // Am nächsten Tag um 7:00 Uhr steht er in der Mail
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertCount(2, $mailserver->angenommen);
        self::assertSame(['Um halb neun'], $this->titelInDerMail($mailserver->angenommen[1]));
        self::assertSame('2026-12-26 07:00:00', $this->geprueftAm($spaeter));
    }

    /**
     * #263: Ein Termin allein löst eine Mail aus und darf in mehreren Mails stehen (morgen, dann heute); an „jeder
     * Treffer höchstens einmal“ ändert das nichts. Ist seine Uhrzeit beim Versand vorbei, fehlt er.
     */
    public function testEinTerminLoestAlleinEineMailAusUndStehtAuchInDerNaechstenDerTrefferNurEinmal(): void
    {
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $mailserver = new MailTransportAttrappe($this->dispatcher());
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $sichtung = $this->bewerten($this->treffer($anna, 'Mit Termin', '2026-12-24 12:00:00'), 80);
        $this->termin($sichtung, '2026-12-26', '10:00');
        $this->termin($sichtung, '2026-12-27', '07:30');

        // Freitag: der Treffer und der Termin von morgen
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(1, $mailserver->angenommen);
        self::assertSame('Jobfinder: 1 Termin, 1 neuer Treffer', $mailserver->angenommen[0]->getSubject());
        self::assertStringContainsString('morgen, 10:00 Uhr · Gespräch', (string) $mailserver->angenommen[0]->getTextBody());
        self::assertStringNotContainsString('07:30', (string) $mailserver->angenommen[0]->getTextBody(), 'übermorgen gehört in die nächste Mail');

        // Samstag: nur noch die Termine, der Treffer ist schon geprüft
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(2, $mailserver->angenommen, 'ein Termin allein löst eine Mail aus');
        $samstag = $mailserver->angenommen[1];
        self::assertSame('Jobfinder: 2 Termine', $samstag->getSubject());
        self::assertStringContainsString('heute, 10:00 Uhr · Gespräch', (string) $samstag->getTextBody());
        self::assertStringContainsString('morgen, 07:30 Uhr · Gespräch', (string) $samstag->getTextBody());
        self::assertStringNotContainsString('neue', (string) $samstag->getTextBody());
        self::assertSame(self::JETZT, $this->geprueftAm($sichtung), 'der Treffer bleibt beim ersten Vermerk');
        self::assertEquals(new \DateTimeImmutable('2026-12-26 07:00:00'), $this->neuGeladen($anna)->getLetzteTagesmailAm());

        // Sonntag, verspäteter Durchlauf um 8 Uhr: der Termin um 7:30 Uhr ist vorbei, es gibt nichts zu melden
        self::mockTime(new \DateTimeImmutable('2026-12-27 08:00:00'));
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(2, $mailserver->angenommen);
    }

    public function testTermineAnTrefferImStandVerworfenOderAbsageLoesenKeineMailAus(): void
    {
        $anna = $this->konto('anna@example.org');
        $this->termin($this->treffer($anna, 'Verworfen', '2026-11-01 12:00:00', Bewerbungsstand::Verworfen), '2026-12-25', null);
        $this->termin($this->treffer($anna, 'Absage', '2026-11-01 12:00:00', Bewerbungsstand::Absage), '2026-12-26', '10:00');

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertEmailCount(0);
    }

    public function testTrefferNurAusgenommenerSuchprofileGeltenAlsGeprueftUndKommenNichtNachWennDasHaekchenSpaeterKommt(): void
    {
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $mailserver = new MailTransportAttrappe($this->dispatcher());
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $ausgenommen = $this->suchprofilDirektAnlegen($anna, 'Ausgenommen', inTagesmail: false);
        $nurAusgenommen = $this->bewerten($this->treffer($anna, 'Nur ausgenommen', '2026-12-24 12:00:00', suchprofile: [(int) $ausgenommen->getId()]), 90);
        $wartetAusgenommen = $this->treffer($anna, 'Ausgenommen ohne Bewertung', '2026-12-24 12:00:00', suchprofile: [(int) $ausgenommen->getId()]);
        $mitHaekchen = $this->bewerten($this->treffer($anna, 'Mit Häkchen', '2026-12-24 12:00:00'), 80);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertCount(1, $mailserver->angenommen);
        self::assertSame(['Mit Häkchen'], $this->titelInDerMail($mailserver->angenommen[0]));
        self::assertSame(self::JETZT, $this->geprueftAm($mitHaekchen));
        self::assertSame(self::JETZT, $this->geprueftAm($nurAusgenommen), 'gilt als geprüft');
        self::assertSame(self::JETZT, $this->geprueftAm($wartetAusgenommen), 'wartet nicht auf eine Bewertung, die nie in die Mail käme');

        // Am nächsten Tag: Häkchen gesetzt, der Treffer kommt nicht nach
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $angaben = SuchprofilAngaben::aus($ausgenommen);
        $angaben->inTagesmail = true;
        $ausgenommen->aendern($angaben, new \DateTimeImmutable('2026-12-25 20:00:00'));
        $this->bewerten($wartetAusgenommen, 95, '2026-12-25 20:00:00');
        $this->em()->flush();

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertCount(1, $mailserver->angenommen, 'keine zweite Mail');
        self::assertSame(self::JETZT, $this->geprueftAm($nurAusgenommen));
    }

    public function testTermineUndFunkstilleKommenUnabhaengigVomHaekchen(): void
    {
        $anna = $this->konto('anna@example.org');
        $ausgenommen = (int) $this->suchprofilDirektAnlegen($anna, 'Ausgenommen', inTagesmail: false)->getId();
        $mitTermin = $this->treffer($anna, 'Mit Termin', '2026-12-20 12:00:00', Bewerbungsstand::Interessant, suchprofile: [$ausgenommen]);
        $this->termin($mitTermin, '2026-12-26', '10:00');
        $this->treffer($anna, 'Still', '2026-12-01 12:00:00', Bewerbungsstand::Beworben, suchprofile: [$ausgenommen]);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertEmailCount(1);
        $mail = $this->letzteMail();
        self::assertSame('Jobfinder: 1 Termin, 1 Bewerbung mit Funkstille', $mail->getSubject());
        self::assertStringContainsString('Mit Termin', (string) $mail->getTextBody());
        self::assertStringContainsString('Still', (string) $mail->getTextBody());
    }

    public function testOhneNeuesGehtKeineMailRausDerDurchlaufZaehltTrotzdem(): void
    {
        $anna = $this->konto('anna@example.org');
        $zuNiedrig = $this->bewerten($this->treffer($anna, 'Zu niedrig', '2026-12-24 12:00:00'), 69);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertEmailCount(0);
        self::assertSame(self::JETZT, $this->geprueftAm($zuNiedrig));
        $anna = $this->neuGeladen($anna);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anna->getTagesmailZuletztGeprueftAm());
        self::assertNull($anna->getLetzteTagesmailAm());
    }

    public function testOhneKiKommenTrefferOhneBewertungUndGeltenDanachAlsGeprueft(): void
    {
        $anna = $this->konto('anna@example.org', mitKey: false);
        $ohneBewertung = $this->treffer($anna, 'Ohne Bewertung', '2026-12-24 12:00:00');

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertSame(['Ohne Bewertung'], $this->titelInDerMail($this->letzteMail()));
        self::assertSame(self::JETZT, $this->geprueftAm($ohneBewertung));
    }

    /**
     * Nach einer Pause zählen nur Treffer ab dem erneuten Einschalten; die aus der Pause werden nie geprüft.
     */
    public function testNurTrefferAbDemLetztenEinschalten(): void
    {
        $anna = $this->konto('anna@example.org');
        $anna->tagesmailAusschalten();
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-12-24 18:00:00'));
        $this->em()->flush();
        $inDerPause = $this->bewerten($this->treffer($anna, 'In der Pause', '2026-12-24 17:59:59'), 90);
        $danach = $this->bewerten($this->treffer($anna, 'Danach', '2026-12-24 18:00:00'), 90);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertSame(['Danach'], $this->titelInDerMail($this->letzteMail()));
        self::assertNull($this->geprueftAm($inDerPause));
        self::assertSame(self::JETZT, $this->geprueftAm($danach));
    }

    public function testKeineMailAnUnbestaetigteWartendeUndKontenInDerLoeschfrist(): void
    {
        $wartend = $this->konto('wartend@example.org', zugelassen: false);
        $loeschfrist = $this->konto('loeschfrist@example.org');
        $loeschfrist->loeschungBeantragen(new \DateTimeImmutable('2026-12-24 20:00:00'));
        $unbestaetigt = new Jobsuchender('unbestaetigt@example.org', new \DateTimeImmutable('2026-12-20 10:00:00'));
        $unbestaetigt->tagesmailEinschalten(new \DateTimeImmutable(self::EINGESCHALTET));
        $this->em()->persist($unbestaetigt);
        $this->em()->flush();

        $treffer = [];
        foreach ([$wartend, $loeschfrist, $unbestaetigt] as $konto) {
            $treffer[] = $this->bewerten($this->treffer($konto, 'Treffer von '.$konto->getEmail(), '2026-12-24 12:00:00'), 90);
        }

        self::assertSame(0, $this->versand()->faelligeEinplanen());
        foreach ([$wartend, $loeschfrist, $unbestaetigt] as $konto) {
            $this->versand()->durchlaufen((int) $konto->getId());
            self::assertNull($this->neuGeladen($konto)->getTagesmailEingeplantAm());
            self::assertNull($this->neuGeladen($konto)->getTagesmailZuletztGeprueftAm());
        }

        self::assertEmailCount(0);
        foreach ($treffer as $sichtung) {
            self::assertNull($this->geprueftAm($sichtung));
        }
    }

    public function testOhneEingerichtetenMailversandWirdNichtsEingeplantUndNichtsVermerkt(): void
    {
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(false));
        $anna = $this->konto('anna@example.org');
        $sichtung = $this->bewerten($this->treffer($anna, 'Treffer', '2026-12-24 12:00:00'), 90);

        self::assertSame(0, $this->versand()->faelligeEinplanen());
        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertEmailCount(0);
        self::assertNull($this->geprueftAm($sichtung));
        $anna = $this->neuGeladen($anna);
        self::assertNull($anna->getTagesmailEingeplantAm());
        self::assertNull($anna->getTagesmailZuletztGeprueftAm());
    }

    public function testIstDieTagesmailBeimDurchlaufAusGeschiehtNichts(): void
    {
        $anna = $this->konto('anna@example.org');
        $sichtung = $this->bewerten($this->treffer($anna, 'Treffer', '2026-12-24 12:00:00'), 90);
        $anna->tagesmailAusschalten();
        $this->em()->flush();

        $this->versand()->durchlaufen((int) $anna->getId());
        $this->versand()->durchlaufen(999999);

        self::assertEmailCount(0);
        self::assertNull($this->geprueftAm($sichtung));
    }

    public function testPlantJedesFaelligeKontoEinmalEinMitEinerMessageDieNurDieIdTraegt(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-25 08:00:00'));
        $anna = $this->konto('anna@example.org');
        $bernd = $this->konto('bernd@example.org');
        $bernd->tagesmailEinplanen(new \DateTimeImmutable('2026-12-24 07:00:00'));
        $nachDemTermin = $this->konto('nach-dem-termin@example.org', eingeschaltet: '2026-12-25 07:30:00');
        $heuteSchon = $this->konto('heute-schon@example.org');
        $heuteSchon->tagesmailEinplanen(new \DateTimeImmutable('2026-12-25 07:00:00'));
        $aus = $this->konto('aus@example.org');
        $aus->tagesmailAusschalten();
        $this->em()->flush();

        self::assertSame(2, $this->versand()->faelligeEinplanen());

        self::assertSame([(int) $anna->getId(), (int) $bernd->getId()], array_map(static fn (TagesmailSenden $m): int => $m->jobsuchenderId, $this->eingeplant()));
        $tabelle = (string) json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM messenger_messages'));
        self::assertStringNotContainsString('@example.org', $tabelle);
        foreach ([$anna, $bernd] as $konto) {
            self::assertEquals(new \DateTimeImmutable('2026-12-25 08:00:00'), $this->neuGeladen($konto)->getTagesmailEingeplantAm());
        }
        self::assertNull($this->neuGeladen($nachDemTermin)->getTagesmailEingeplantAm());
        self::assertNull($this->neuGeladen($aus)->getTagesmailEingeplantAm());

        // Eine Stunde später: heute schon bearbeitet
        self::mockTime(new \DateTimeImmutable('2026-12-25 09:00:00'));
        self::assertSame(0, $this->versand()->faelligeEinplanen());
        self::assertCount(2, $this->eingeplant());

        // Am nächsten Tag ist auch das Konto dabei, das nach dem Termin eingeschaltet hat
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        self::assertSame(4, $this->versand()->faelligeEinplanen());
    }

    /**
     * Der 25.12.2026 ist ein Freitag. Anna wählt Montag bis Donnerstag: Freitag bis Sonntag kommt keine Mail, ihre
     * Treffer stehen in der Mail am Montag.
     */
    public function testAnAbgewaehltenTagenKommtKeineMailIhreTrefferStehenInDerNaechsten(): void
    {
        $anna = $this->konto('anna@example.org');
        $anna->tagesmailEinstellen(7, [1, 2, 3, 4], 70);
        $this->em()->flush();
        $donnerstag = $this->bewerten($this->treffer($anna, 'Donnerstag', '2026-12-24 12:00:00'), 90);

        foreach (['2026-12-25 07:00:00', '2026-12-26 07:00:00', '2026-12-27 23:00:00'] as $abgewaehlt) {
            self::mockTime(new \DateTimeImmutable($abgewaehlt));
            self::assertSame(0, $this->versand()->faelligeEinplanen(), $abgewaehlt);
        }
        self::mockTime(new \DateTimeImmutable('2026-12-26 12:00:00'));
        $samstag = $this->bewerten($this->treffer($anna, 'Samstag', '2026-12-26 12:00:00'), 80, '2026-12-26 12:30:00');
        self::assertSame([], $this->eingeplant());
        self::assertNull($this->neuGeladen($anna)->getTagesmailEingeplantAm());

        self::mockTime(new \DateTimeImmutable('2026-12-28 07:00:00'));
        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertSame(['Donnerstag', 'Samstag'], $this->titelInDerMail($this->letzteMail()));
        self::assertSame('2026-12-28 07:00:00', $this->geprueftAm($donnerstag));
        self::assertSame('2026-12-28 07:00:00', $this->geprueftAm($samstag));
    }

    public function testDieGewaehlteStundeBestimmtWannEingeplantWird(): void
    {
        $anna = $this->konto('anna@example.org');
        $anna->tagesmailEinstellen(18, [1, 2, 3, 4, 5, 6, 7], 70);
        $this->em()->flush();

        self::mockTime(new \DateTimeImmutable('2026-12-25 17:00:00'));
        self::assertSame(0, $this->versand()->faelligeEinplanen());
        self::mockTime(new \DateTimeImmutable('2026-12-25 18:00:00'));
        self::assertSame(1, $this->versand()->faelligeEinplanen());
    }

    /**
     * Anna bekommt ihre Mail um 7 Uhr und stellt danach auf 15 Uhr um: heute keine zweite Mail, morgen um 15 Uhr.
     */
    public function testWerDieStundeNachDemHeutigenVersandAendertBekommtHeuteKeineZweiteMail(): void
    {
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $transport = new MailTransportAttrappe($this->dispatcher());
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($transport));
        $anna = $this->konto('anna@example.org');
        $this->bewerten($this->treffer($anna, 'Früh', '2026-12-24 12:00:00'), 90);
        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(1, $transport->angenommen);

        self::mockTime(new \DateTimeImmutable('2026-12-25 09:00:00'));
        $anna = $this->neuGeladen($anna);
        $anna->tagesmailEinstellen(15, [1, 2, 3, 4, 5, 6, 7], 70);
        $this->em()->flush();
        $this->bewerten($this->treffer($anna, 'Später', '2026-12-25 09:00:00'), 90, '2026-12-25 09:10:00');

        foreach (['2026-12-25 15:00:00', '2026-12-25 23:00:00', '2026-12-26 07:00:00', '2026-12-26 14:00:00'] as $zeitpunkt) {
            self::mockTime(new \DateTimeImmutable($zeitpunkt));
            self::assertSame(0, $this->versand()->faelligeEinplanen(), $zeitpunkt);
        }
        self::assertCount(1, $transport->angenommen);

        self::mockTime(new \DateTimeImmutable('2026-12-26 15:00:00'));
        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(2, $transport->angenommen);
    }

    public function testDerDurchlaufNutztDenMindestScoreDesKontos(): void
    {
        $anna = $this->konto('anna@example.org');
        $anna->tagesmailEinstellen(7, [1, 2, 3, 4, 5, 6, 7], 85);
        $this->em()->flush();
        $this->bewerten($this->treffer($anna, 'Achtzig', '2026-12-24 12:00:00'), 80);
        $this->bewerten($this->treffer($anna, 'Neunzig', '2026-12-24 12:00:00'), 90);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertSame(['Neunzig'], $this->titelInDerMail($this->letzteMail()));
    }

    /**
     * Ein Treffer unter dem Mindest-Score gilt nach dem Durchlauf als geprüft; senkt Anna danach den Mindest-Score,
     * kommt er nicht nach. Er wirkt nur auf künftige Treffer.
     */
    public function testEinGesenkterMindestScoreHoltKeineSchonGeprueftenTrefferNach(): void
    {
        // Gezählt über einen eigenen Transport: mockTime() setzt die vom Mailer der Testumgebung gezählten Mails zurück.
        $transport = new MailTransportAttrappe($this->dispatcher());
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($transport));
        $anna = $this->konto('anna@example.org');
        $sechzig = $this->bewerten($this->treffer($anna, 'Sechzig', '2026-12-24 12:00:00'), 60);
        $this->versand()->durchlaufen((int) $anna->getId());
        self::assertCount(0, $transport->angenommen);
        self::assertSame(self::JETZT, $this->geprueftAm($sechzig));

        $anna = $this->neuGeladen($anna);
        $anna->tagesmailEinstellen(7, [1, 2, 3, 4, 5, 6, 7], 50);
        $this->em()->flush();
        $this->bewerten($this->treffer($anna, 'Fünfundfünfzig', '2026-12-25 12:00:00'), 55, '2026-12-25 12:10:00');

        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertCount(1, $transport->angenommen);
        self::assertSame(['Fünfundfünfzig'], $this->titelInDerMail($transport->angenommen[0]));
        self::assertSame(self::JETZT, $this->geprueftAm($sechzig));
    }

    /**
     * Ohne KI kommen Treffer ohne Score unabhängig vom Mindest-Score; einer mit Score (etwa von Hand bewertet, bevor
     * der Key gelöscht wurde) muss ihn erreichen.
     */
    public function testOhneKiWirktDerMindestScoreNichtAufTrefferOhneScore(): void
    {
        $anna = $this->konto('anna@example.org', mitKey: false);
        $anna->tagesmailEinstellen(7, [1, 2, 3, 4, 5, 6, 7], 100);
        $this->em()->flush();
        $this->treffer($anna, 'Ohne Score', '2026-12-24 12:00:00');
        $mitScore = $this->bewerten($this->treffer($anna, 'Mit Score', '2026-12-24 12:00:00'), 99);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertSame(['Ohne Score'], $this->titelInDerMail($this->letzteMail()));
        self::assertSame(self::JETZT, $this->geprueftAm($mitScore));
    }

    public function testVorDerUhrzeitWirdNichtsEingeplant(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-25 06:59:59'));
        $this->konto('anna@example.org');

        self::assertSame(0, $this->versand()->faelligeEinplanen());
        self::assertSame([], $this->eingeplant());
    }

    /**
     * Mit dem echten Worker: Annas Mail lehnt der Mailserver ab, auch nach den drei Wiederholungen; Bernds geht durch.
     * Annas Treffer bleiben ungeprüft und stehen in der nächsten Mail. Ihre Adresse und Inhalte stehen nicht im Log.
     */
    public function testScheitertDerVersandAuchNachDenWiederholungenBleibtAllesUnvermerktUndDieAnderenBekommenIhreMail(): void
    {
        $kernel = self::bootKernel();
        $mailserver = new MailTransportAttrappe($this->dispatcher(), ['anna@example.org']);
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $bernd = $this->konto('bernd@example.org');
        $annas = $this->bewerten($this->treffer($anna, 'Geheimer Titel bei Annas Firma', '2026-12-24 12:00:00'), 90);
        $bernds = $this->bewerten($this->treffer($bernd, 'Bernds Treffer', '2026-12-24 12:00:00'), 90);
        $log = $this->logDatei();
        $logVorher = is_file($log) ? (int) filesize($log) : 0;

        self::assertSame(2, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 5);

        self::assertSame(4, $mailserver->abgelehnt, 'ein Versuch und drei Wiederholungen');
        self::assertCount(1, $mailserver->angenommen);
        self::assertSame('bernd@example.org', $mailserver->angenommen[0]->getTo()[0]->getAddress());
        self::assertSame(self::JETZT, $this->geprueftAm($bernds));
        self::assertNull($this->geprueftAm($annas));
        $annaNeu = $this->neuGeladen($anna);
        self::assertNull($annaNeu->getTagesmailZuletztGeprueftAm());
        self::assertNull($annaNeu->getLetzteTagesmailAm());
        self::assertNotNull($annaNeu->getTagesmailEingeplantAm(), 'der Tag gilt als bearbeitet');
        self::assertSame(self::JETZT, $annaNeu->getTagesmailZuletztGescheitertAm()?->format('Y-m-d H:i:s'), 'erst nach den Wiederholungen gescheitert (#269)');
        self::assertNull($this->neuGeladen($bernd)->getTagesmailZuletztGescheitertAm());
        $zahlen = self::getContainer()->get(Tagesmailversandabfrage::class)->abfragen();
        self::assertSame([2, 1, 1], [$zahlen->mitTagesmail, $zahlen->heuteVerschickt, $zahlen->heuteGescheitert]);

        $failed = self::getContainer()->get('messenger.transport.failed');
        self::assertInstanceOf(ListableReceiverInterface::class, $failed);
        $gescheitert = [...$failed->all()];
        self::assertCount(1, $gescheitert);
        $message = $gescheitert[0]->getMessage();
        self::assertInstanceOf(TagesmailSenden::class, $message);
        self::assertSame((int) $anna->getId(), $message->jobsuchenderId);
        $tabelle = (string) json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM messenger_messages'));
        self::assertStringNotContainsString('anna@example.org', $tabelle);
        self::assertStringNotContainsString('Geheimer Titel', $tabelle);

        clearstatcache();
        // Ab dem Worker: Davor stehen im Puffer von fingers_crossed die SQL-Befehle, mit denen der Test die Konten anlegt
        // (Doctrine protokolliert SQL samt Parametern nur mit APP_DEBUG, also nicht in Produktion).
        $neuImLog = (string) file_get_contents($log, offset: $logVorher);
        $ab = strpos($neuImLog, 'Received message App\\Message\\TagesmailSenden');
        self::assertNotFalse($ab);
        $neuImLog = substr($neuImLog, $ab);
        self::assertStringContainsString(\sprintf('Die Tagesmail für Konto %d wurde nicht verschickt', $anna->getId()), $neuImLog);
        self::assertStringContainsString('[Adresse]', $neuImLog);
        self::assertStringNotContainsString('anna@example.org', $neuImLog);
        self::assertStringNotContainsString('bernd@example.org', $neuImLog);
        self::assertStringNotContainsString('Geheimer Titel', $neuImLog);
        self::assertStringNotContainsString('Bernds Treffer', $neuImLog);

        // Am nächsten Tag nimmt der Mailserver an: Annas Treffer stehen in der Mail
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $mailserver->ablehnen = [];
        self::assertSame(2, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 2);

        self::assertCount(2, $mailserver->angenommen, 'Bernd hat nichts Neues');
        self::assertSame('anna@example.org', $mailserver->angenommen[1]->getTo()[0]->getAddress());
        self::assertSame(['Geheimer Titel bei Annas Firma'], $this->titelInDerMail($mailserver->angenommen[1]));
        self::assertSame('2026-12-26 07:00:00', $this->geprueftAm($annas));
    }

    /**
     * Mit dem echten Worker (#269): Annas Mail scheitert auch nach den Wiederholungen; vorher zählt sie nicht als
     * gescheitert. Geht sie später am selben Tag doch raus (etwa mit messenger:failed:retry), zählt sie als verschickt.
     */
    public function testEineGescheiterteMailDieAmSelbenTagDochRausgehtZaehltAlsVerschickt(): void
    {
        $kernel = self::bootKernel();
        $mailserver = new MailTransportAttrappe($this->dispatcher(), ['anna@example.org']);
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $this->bewerten($this->treffer($anna, 'Annas Treffer', '2026-12-24 12:00:00'), 90);

        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 3);

        self::assertSame(3, $mailserver->abgelehnt);
        self::assertNull($this->neuGeladen($anna)->getTagesmailZuletztGescheitertAm(), 'eine Wiederholung steht noch aus');
        self::assertSame([1, 0, 0], $this->zahlen());

        $this->worker($kernel, 1);

        self::assertSame(4, $mailserver->abgelehnt);
        self::assertSame([1, 0, 1], $this->zahlen());

        self::mockTime(new \DateTimeImmutable('2026-12-25 09:30:00'));
        $mailserver->ablehnen = [];
        $retry = new CommandTester((new Application($kernel))->find('messenger:failed:retry'));
        $retry->execute(['--force' => true]);
        $retry->assertCommandIsSuccessful();

        self::assertCount(1, $mailserver->angenommen);
        self::assertSame([1, 1, 0], $this->zahlen());
    }

    /**
     * Mit dem echten Worker (#269): Der Mailserver nimmt Annas Mail bei jedem Versuch an, danach scheitert das Vermerken
     * (der EntityManager ist geschlossen), auch nach den Wiederholungen. Die Mail ging raus, also zählt Anna als heute
     * verschickt, nicht als gescheitert; die Einstellungen zeigen die letzte Mail.
     */
    public function testScheitertNurDasVermerkenNachAngenommenerMailZaehltDasKontoAlsVerschickt(): void
    {
        $kernel = self::bootKernel();
        $mailserver = new MailTransportAttrappe($this->dispatcher());
        $mailserver->beimSenden = fn () => $this->em()->close();
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $treffer = $this->bewerten($this->treffer($anna, 'Annas Treffer', '2026-12-24 12:00:00'), 90);

        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 4);

        self::assertCount(4, $mailserver->angenommen, 'ein Versuch und drei Wiederholungen, jede Mail angenommen');
        self::assertCount(1, $this->gescheiterteMessages(), 'der Durchlauf ist endgültig gescheitert');
        self::assertSame([TagesmailSenden::class], $this->eigeneKlassenImFailureTransport(), 'ohne eigene Klasse außer der Message, ein Rollback kann sie noch lesen');
        self::getContainer()->get('doctrine')->resetManager();
        $annaNeu = $this->neuGeladen($anna);
        self::assertNull($annaNeu->getTagesmailZuletztGescheitertAm());
        self::assertSame(self::JETZT, $annaNeu->getLetzteTagesmailAm()?->format('Y-m-d H:i:s'));
        self::assertNull($annaNeu->getTagesmailZuletztGeprueftAm(), 'vermerkt ist nur der Versand, nicht der Durchlauf');
        self::assertNull($this->geprueftAm($treffer), 'der Treffer steht in der nächsten Mail');
        self::assertSame([1, 1, 0], $this->zahlen());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function spaetereVersuche(): iterable
    {
        yield 'Mailserver lehnt ab' => ['abgelehnt'];
        yield 'anderer Fehler vor dem Versand' => ['anderer Fehler'];
    }

    /**
     * Mit dem echten Worker (#269): Im ersten Versuch nimmt der Mailserver Annas Mail an, danach scheitert das Vermerken
     * (der EntityManager ist geschlossen). Die Wiederholungen scheitern an etwas anderem. Die Mail ging trotzdem raus,
     * also zählt Anna als verschickt, mit dem Zeitpunkt der Annahme, und nicht als gescheitert.
     */
    #[DataProvider('spaetereVersuche')]
    public function testWurdeDieMailInEinemFrueherenVersuchAngenommenZaehltSieAlsVerschicktAuchWennDerLetzteAndersScheitert(string $spaeter): void
    {
        $kernel = self::bootKernel();
        $mailserver = new MailTransportAttrappe($this->dispatcher());
        $versuche = 0;
        $mailserver->beimSenden = function () use (&$versuche, $mailserver, $spaeter): void {
            if (1 === ++$versuche) {
                $this->em()->close();

                return;
            }
            if ('abgelehnt' === $spaeter) {
                $mailserver->ablehnen = ['anna@example.org'];

                return;
            }

            throw new \RuntimeException('Störung');
        };
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $treffer = $this->bewerten($this->treffer($anna, 'Annas Treffer', '2026-12-24 12:00:00'), 90);

        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 4);

        self::assertSame(4, $versuche, 'ein Versuch und drei Wiederholungen');
        self::assertCount(1, $mailserver->angenommen, 'nur der erste Versuch');
        $gescheitert = $this->gescheiterteMessages();
        self::assertCount(1, $gescheitert, 'der Durchlauf ist endgültig gescheitert');
        self::assertSame([TagesmailSenden::class], $this->eigeneKlassenImFailureTransport(), 'die Annahme reist ohne eigene Klasse mit, ein Rollback kann die Message noch lesen');
        self::getContainer()->get('doctrine')->resetManager();
        $annaNeu = $this->neuGeladen($anna);
        self::assertNull($annaNeu->getTagesmailZuletztGescheitertAm());
        self::assertSame(self::JETZT, $annaNeu->getLetzteTagesmailAm()?->format('Y-m-d H:i:s'), 'Zeitpunkt der Annahme');
        self::assertNull($this->geprueftAm($treffer), 'der Treffer steht in der nächsten Mail');
        self::assertSame([1, 1, 0], $this->zahlen());
    }

    /**
     * Mit dem echten Worker (#269): Scheitert das Vermerken im Listener selbst (hier wirft das Repository), wird das
     * geloggt. Die Message landet trotzdem im Failure-Transport, und der Worker arbeitet die nächste Message ab.
     */
    public function testScheitertDasVermerkenImListenerLandetDieMessageTrotzdemImFailureTransport(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $mailserver = new MailTransportAttrappe($this->dispatcher(), ['anna@example.org']);
        $container->set(Tagesmail::class, $this->tagesmail($mailserver));
        $doctrine = $container->get('doctrine');
        $repository = new class($doctrine) extends JobsuchenderRepository {
            public function tagesmailGescheitertVermerken(int $jobsuchenderId, \DateTimeImmutable $am): void
            {
                throw new \RuntimeException('Datenbank nicht erreichbar');
            }
        };
        $container->set(TagesmailScheitern::class, new TagesmailScheitern($repository, $doctrine, $container->get(ClockInterface::class), $container->get(LoggerInterface::class)));
        $anna = $this->konto('anna@example.org');
        $bernd = $this->konto('bernd@example.org');
        $this->bewerten($this->treffer($anna, 'Annas Treffer', '2026-12-24 12:00:00'), 90);
        $this->bewerten($this->treffer($bernd, 'Bernds Treffer', '2026-12-24 12:00:00'), 90);
        $log = $this->logDatei();
        $logVorher = is_file($log) ? (int) filesize($log) : 0;

        self::assertSame(2, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 5);

        self::assertSame(4, $mailserver->abgelehnt);
        self::assertCount(1, $mailserver->angenommen, 'Bernds Mail geht raus');
        $gescheitert = $this->gescheiterteMessages();
        self::assertCount(1, $gescheitert);
        $message = $gescheitert[0]->getMessage();
        self::assertInstanceOf(TagesmailSenden::class, $message);
        self::assertSame((int) $anna->getId(), $message->jobsuchenderId);
        self::assertNull($this->neuGeladen($anna)->getTagesmailZuletztGescheitertAm());
        clearstatcache();
        self::assertStringContainsString(
            \sprintf('Das Ergebnis der Tagesmail für Konto %d ließ sich nicht vermerken', $anna->getId()),
            (string) file_get_contents($log, offset: $logVorher),
        );
    }

    /**
     * Mit dem echten Worker (#269): Der Durchlauf hat nichts zu melden, es geht also keine Mail raus, und das Vermerken
     * scheitert auch nach den Wiederholungen (der EntityManager ist bei jedem Versuch geschlossen). Es war keine Mail
     * fällig, also zählt Anna weder als verschickt noch als gescheitert.
     */
    public function testScheitertDasVermerkenEinesDurchlaufsOhneMailZaehltDasKontoNichtAlsGescheitert(): void
    {
        $kernel = self::bootKernel();
        $mailserver = new MailTransportAttrappe($this->dispatcher());
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $this->bewerten($this->treffer($anna, 'Zu niedrig', '2026-12-24 12:00:00'), 69);
        $versuche = 0;
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(SymfonyEventDispatcher::class, $dispatcher);
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, function () use (&$versuche): void {
            ++$versuche;
            $this->em()->close();
        });

        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 4);

        self::assertSame(4, $versuche, 'ein Versuch und drei Wiederholungen');
        self::assertCount(0, $mailserver->angenommen, 'es war keine Mail fällig');
        self::assertCount(1, $this->gescheiterteMessages(), 'der Durchlauf ist endgültig gescheitert');
        self::getContainer()->get('doctrine')->resetManager();
        $annaNeu = $this->neuGeladen($anna);
        self::assertNull($annaNeu->getTagesmailZuletztGescheitertAm());
        self::assertNull($annaNeu->getLetzteTagesmailAm());
        self::assertSame([1, 0, 0], $this->zahlen());
    }

    /**
     * Mit dem echten Worker (#269): Der Mailserver lehnt Annas Mail ab, und der EntityManager ist dabei geschlossen,
     * wie nach einem Datenbankfehler im Handler. Nach den Wiederholungen ist das Scheitern trotzdem vermerkt, und der
     * EntityManager ist für die nächsten Messages des Workers wieder offen.
     */
    public function testScheitertDerDurchlaufMitGeschlossenemEntityManagerWirdDasScheiternTrotzdemVermerkt(): void
    {
        $kernel = self::bootKernel();
        $mailserver = new MailTransportAttrappe($this->dispatcher(), ['anna@example.org']);
        $mailserver->beimSenden = fn () => $this->em()->close();
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org');
        $this->bewerten($this->treffer($anna, 'Annas Treffer', '2026-12-24 12:00:00'), 90);

        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->worker($kernel, 4);

        self::assertSame(4, $mailserver->abgelehnt);
        self::assertCount(1, $this->gescheiterteMessages());
        self::assertTrue($this->em()->isOpen(), 'der Listener hat den geschlossenen EntityManager ersetzt');
        self::assertSame(self::JETZT, $this->neuGeladen($anna)->getTagesmailZuletztGescheitertAm()?->format('Y-m-d H:i:s'));
        self::assertSame([1, 0, 1], $this->zahlen());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function tageOhneAnmeldung(): iterable
    {
        // zuletzt aktiv, ist die heutige Mail (25.12.2026) die letzte?
        yield 'Tag 59' => ['2026-10-27 18:00:00', false];
        yield 'Tag 60' => ['2026-10-26 18:00:00', true];
        yield 'Tag 61' => ['2026-10-25 18:00:00', true];
    }

    /**
     * Ungenutzte Konten (#266): Nach 60 Kalendertagen seit „zuletzt aktiv“ (hier später als das Einschalten) kommt am
     * nächsten Mail-Tag eine letzte Mail, auch ohne neue Treffer; danach ist die Tagesmail aus, und die Trefferliste
     * zeigt den Hinweis wieder. Am Konto ändert sich sonst nichts.
     */
    #[DataProvider('tageOhneAnmeldung')]
    public function testNachSechzigTagenOhneAnmeldungKommtEineLetzteMailAuchOhneTrefferDanachIstSieAus(string $zuletztAktiv, bool $letzte): void
    {
        $anna = $this->konto('anna@example.org', eingeschaltet: '2026-09-01 10:00:00');
        $anna->alsAktivVermerken(new \DateTimeImmutable($zuletztAktiv));
        $anna->tagesmailHinweisAusblenden(new \DateTimeImmutable('2026-09-01 10:00:00'));
        $this->em()->flush();
        $vorher = $this->em()->getConnection()->fetchAssociative('SELECT * FROM jobsuchender WHERE id = ?', [$anna->getId()]);
        self::assertIsArray($vorher);

        $this->versand()->durchlaufen((int) $anna->getId());

        $anna = $this->neuGeladen($anna);
        if (!$letzte) {
            self::assertEmailCount(0);
            self::assertTrue($anna->istTagesmailEingeschaltet());
            self::assertFalse($anna->zeigtTagesmailHinweis());

            return;
        }

        self::assertEmailCount(1);
        $mail = $this->letzteMail();
        self::assertSame('Jobfinder: letzte Tagesmail', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('Das ist deine letzte Tagesmail: Du hast den Jobfinder seit mindestens 60 Tagen nicht mehr angemeldet geöffnet.', $text);
        self::assertStringContainsString("schalte sie in den Einstellungen wieder ein:\nhttp://localhost:8080/einstellungen#tagesmail", $text);
        $html = (string) $mail->getHtmlBody();
        self::assertStringContainsString('Das ist deine letzte Tagesmail', $html);
        self::assertStringContainsString('<a href="http://localhost:8080/einstellungen#tagesmail" style="color:#0a58ca; text-decoration:underline;">Tagesmail wieder einschalten</a>', $html);
        self::assertStringNotContainsString('neue Treffer', $text);
        self::assertStringNotContainsString('<img', $html, 'ohne Bilder, das Öffnen der Mail bleibt unbemerkt');

        self::assertFalse($anna->istTagesmailEingeschaltet());
        self::assertTrue($anna->zeigtTagesmailHinweis(), 'der Hinweis zum Einschalten ist wieder da, auch wenn er ausgeblendet war');
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anna->getLetzteTagesmailAm());

        // Am Konto selbst ändert sich nichts außer der Tagesmail
        $nachher = $this->em()->getConnection()->fetchAssociative('SELECT * FROM jobsuchender WHERE id = ?', [$anna->getId()]);
        self::assertIsArray($nachher);
        $tagesmailSpalten = ['tagesmail_eingeschaltet_am', 'tagesmail_hinweis_ausgeblendet_am', 'tagesmail_zuletzt_geprueft_am', 'letzte_tagesmail_am'];
        self::assertSame(array_diff_key($vorher, array_flip($tagesmailSpalten)), array_diff_key($nachher, array_flip($tagesmailSpalten)));

        // Danach kommt keine Tagesmail mehr
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        self::assertSame(0, $this->versand()->faelligeEinplanen());
    }

    public function testDieLetzteMailEnthaeltAuchDieNeuenTrefferUndVermerktSie(): void
    {
        $anna = $this->konto('anna@example.org', eingeschaltet: '2026-10-26 10:00:00');
        $treffer = $this->bewerten($this->treffer($anna, 'Letzter Treffer', '2026-12-24 12:00:00'), 80);

        $this->versand()->durchlaufen((int) $anna->getId());

        $mail = $this->letzteMail();
        self::assertSame('Jobfinder: letzte Tagesmail, 1 neuer Treffer', $mail->getSubject());
        self::assertSame(['Letzter Treffer'], $this->titelInDerMail($mail));
        self::assertStringContainsString('Das ist deine letzte Tagesmail', (string) $mail->getTextBody());
        self::assertSame(self::JETZT, $this->geprueftAm($treffer));
        self::assertFalse($this->neuGeladen($anna)->istTagesmailEingeschaltet());
    }

    /**
     * Wer vor Ablauf der Frist angemeldet aktiv war, bekommt die normale Mail, auch wenn das Einschalten länger
     * zurückliegt.
     */
    public function testEinTagAktivVorDerFristVerschiebtDasEnde(): void
    {
        $anna = $this->konto('anna@example.org', eingeschaltet: '2026-10-01 10:00:00');
        $anna->alsAktivVermerken(new \DateTimeImmutable('2026-12-24 10:00:00'));
        $this->em()->flush();
        $this->bewerten($this->treffer($anna, 'Normaler Treffer', '2026-12-24 12:00:00'), 80);

        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertSame('Jobfinder: 1 neuer Treffer', $this->letzteMail()->getSubject());
        self::assertStringNotContainsString('letzte Tagesmail', (string) $this->letzteMail()->getTextBody());
        self::assertTrue($this->neuGeladen($anna)->istTagesmailEingeschaltet());
    }

    /**
     * Scheitert der Versand der letzten Mail (#266), bleibt die Tagesmail an, und am nächsten Mail-Tag kommt der
     * nächste Versuch.
     */
    public function testScheitertDieLetzteMailBleibtDieTagesmailAnUndDerNaechsteMailTagVersuchtEsErneut(): void
    {
        $mailserver = new MailTransportAttrappe($this->dispatcher(), ['anna@example.org']);
        self::getContainer()->set(Tagesmail::class, $this->tagesmail($mailserver));
        $anna = $this->konto('anna@example.org', eingeschaltet: '2026-10-01 10:00:00');
        $anna->tagesmailEinstellen(7, [5, 6], 70); // Freitag und Samstag; der 25.12.2026 ist ein Freitag
        $this->em()->flush();

        self::assertSame(1, $this->versand()->faelligeEinplanen());
        try {
            $this->versand()->durchlaufen((int) $anna->getId());
            self::fail('Der Versand hätte scheitern sollen.');
        } catch (TagesmailNichtVerschickt) {
        }
        self::assertTrue($this->neuGeladen($anna)->istTagesmailEingeschaltet());

        // Nächster Mail-Tag: Samstag, 26.12.2026
        self::mockTime(new \DateTimeImmutable('2026-12-26 07:00:00'));
        $mailserver->ablehnen = [];
        self::assertSame(1, $this->versand()->faelligeEinplanen());
        $this->versand()->durchlaufen((int) $anna->getId());

        self::assertCount(1, $mailserver->angenommen);
        self::assertSame('Jobfinder: letzte Tagesmail', $mailserver->angenommen[0]->getSubject());
        self::assertFalse($this->neuGeladen($anna)->istTagesmailEingeschaltet());
    }

    public function testDieMeldungDesMailserversVerliertIhreAdressen(): void
    {
        $fehler = new TagesmailNichtVerschickt(7, new \RuntimeException('550 5.1.1 <anna.m-b+x@sub.example.org>: rejected; an "bernd@example.org"'));

        self::assertSame('Die Tagesmail für Konto 7 wurde nicht verschickt (RuntimeException): 550 5.1.1 <[Adresse]>: rejected; an "[Adresse]"', $fehler->getMessage());
        self::assertNull($fehler->getPrevious());
    }

    private function konto(string $email, bool $mitKey = true, bool $zugelassen = true, ?string $eingeschaltet = self::EINGESCHALTET): Jobsuchender
    {
        $konto = $this->jobsuchendenAnlegen($email, zugelassen: $zugelassen);
        if ($mitKey) {
            $this->apiKeyHinterlegen($konto, am: self::KEY_AM);
        }
        if (null !== $eingeschaltet) {
            $konto->tagesmailEinschalten(new \DateTimeImmutable($eingeschaltet));
            $this->em()->flush();
        }

        return $konto;
    }

    /**
     * @param list<int>|null $suchprofile bestandene Suchprofile; null = das Suchprofil „Standard“
     */
    private function treffer(
        Jobsuchender $jobsuchender,
        string $titel,
        string $trefferSeit,
        Bewerbungsstand $stand = Bewerbungsstand::Neu,
        bool $treffer = true,
        bool $manuellAufgenommen = false,
        bool $anzeigeVerschwunden = false,
        ?array $suchprofile = null,
    ): Sichtung {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(6)), $am);
        if ($anzeigeVerschwunden) {
            $anzeige->alsVerschwundenMarkieren($am);
            $stelle->alsNichtMehrAusgeschriebenMarkieren($am);
        }
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis($treffer ? ($suchprofile ?? [$this->standardSuchprofilId($jobsuchender)]) : [], []), $am);
        if ($manuellAufgenommen) {
            $sichtung->manuellAufnehmen($am);
        }
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function bewerten(Sichtung $sichtung, int $score, string $am = '2026-12-24 20:00:00'): Sichtung
    {
        $antwort = Bewertungsantwort::pruefen(['score' => $score, 'begruendung' => 'Passt.', 'pro' => ['Symfony'], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable($am)));
        $this->em()->flush();

        return $sichtung;
    }

    private function termin(Sichtung $sichtung, string $datum, ?string $uhrzeit, TerminArt $art = TerminArt::Gespraech): void
    {
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable($datum);
        $angaben->uhrzeit = null === $uhrzeit ? null : new \DateTimeImmutable('1970-01-01 '.$uhrzeit);
        $this->em()->persist(new Termin($sichtung, $angaben, new \DateTimeImmutable('2026-12-20 10:00:00')));
        $this->em()->flush();
    }

    private function geprueftAm(Sichtung $sichtung): ?string
    {
        $wert = $this->em()->getConnection()->fetchOne('SELECT tagesmail_geprueft_am FROM sichtung WHERE id = ?', [$sichtung->getId()]);
        \assert(null === $wert || \is_string($wert));

        return $wert;
    }

    private function neuGeladen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();
        $neu = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($neu);

        return $neu;
    }

    /**
     * @return list<TagesmailSenden>
     */
    private function eingeplant(): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        $messages = [];
        foreach ($async->all() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof TagesmailSenden) {
                $messages[] = $message;
            }
        }
        usort($messages, static fn (TagesmailSenden $a, TagesmailSenden $b): int => $a->jobsuchenderId <=> $b->jobsuchenderId);

        return $messages;
    }

    private function letzteMail(): Email
    {
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
    }

    /**
     * @return list<string>
     */
    private function titelInDerMail(Email $mail): array
    {
        // In der Textfassung steht unter dem Titel die Firma, in diesen Tests immer „Muster GmbH“.
        preg_match_all('/^(?:\[Score \d+\] )?(.+)\R+Muster GmbH$/mu', (string) $mail->getTextBody(), $treffer);

        return $treffer[1];
    }

    private function worker(KernelInterface $kernel, int $messages): void
    {
        $worker = new CommandTester((new Application($kernel))->find('messenger:consume'));
        $worker->execute(['receivers' => ['async'], '--limit' => $messages, '--time-limit' => 20, '--sleep' => 0.05, '--no-reset' => true]);
    }

    private function logDatei(): string
    {
        return self::getContainer()->getParameter('kernel.logs_dir').'/test.log';
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return self::getContainer()->get(EventDispatcherInterface::class);
    }

    private function versand(): Tagesmailversand
    {
        return self::getContainer()->get(Tagesmailversand::class);
    }

    /**
     * Die Tagesmail mit einem eigenen Mail-Transport, sonst wie im Container.
     */
    private function tagesmail(TransportInterface $transport): Tagesmail
    {
        $container = self::getContainer();

        return new Tagesmail($transport, 'jobfinder@example.org', $container->get(TagesmailAbbestellung::class), $container->get(UrlGeneratorInterface::class), 'http://localhost:8080');
    }

    /**
     * @return list<Envelope>
     */
    private function gescheiterteMessages(): array
    {
        $failed = self::getContainer()->get('messenger.transport.failed');
        self::assertInstanceOf(ListableReceiverInterface::class, $failed);

        return array_values([...$failed->all()]);
    }

    /**
     * Klassen aus `App\` in den gespeicherten Messages des Failure-Transports, wie sie in der Tabelle stehen. Eine Klasse,
     * die ältere Versionen nicht kennen, machte die Message nach einem Rollback unlesbar (Konzept § 4.10); der Messenger
     * löschte sie dann.
     *
     * @return list<string>
     */
    private function eigeneKlassenImFailureTransport(): array
    {
        /** @var list<string> $bodies */
        $bodies = $this->em()->getConnection()->fetchFirstColumn("SELECT body FROM messenger_messages WHERE queue_name = 'failed'");
        self::assertNotSame([], $bodies);
        $klassen = [];
        foreach ($bodies as $body) {
            preg_match_all('/[OC]:\d+:"(App\\\\[^"]+)"/', stripslashes($body), $treffer);
            $klassen = [...$klassen, ...$treffer[1]];
        }
        $klassen = array_values(array_unique($klassen));
        sort($klassen);

        return $klassen;
    }

    /**
     * @return array{int, int, int} Konten mit Tagesmail, heute verschickt, heute gescheitert
     */
    private function zahlen(): array
    {
        $this->em()->clear();
        $zahlen = self::getContainer()->get(Tagesmailversandabfrage::class)->abfragen();

        return [$zahlen->mitTagesmail, $zahlen->heuteVerschickt, $zahlen->heuteGescheitert];
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

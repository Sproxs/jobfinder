<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Tagesmail\Tagesmailtermineintrag;
use App\Service\Termin\TerminAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Termine in der Tagesmail (Konzept § 4.8, #263): von heute bis zum Tag der nächsten Mail, beide eingeschlossen,
 * ohne Termine an Treffern im Stand Verworfen oder Absage und ohne Termine von heute, deren Uhrzeit vorbei ist.
 *
 * Der 25.12.2026 ist ein Freitag. Alle Zeiten gelten in Europe/Berlin, unabhängig von der Zeitzone von PHP.
 */
final class TagesmailTermineTest extends KernelTestCase
{
    use LlmBauen;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string SEIT = '2026-12-24 07:00:00';

    /** DEFAULT_URI der Testumgebung (.env) */
    private const string BASIS = 'http://localhost:8080';

    protected function setUp(): void
    {
        self::mockTime(self::berlin('2026-12-25 07:00:00'));
        self::getContainer()->set(Llm::class, $this->llmBauen(new LlmAnbieterAttrappe(daten: [])));
    }

    public function testBeiTaeglicherMailHeuteUndMorgen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $sichtung = $this->treffer($anna, 'Stelle');
        $this->termin($sichtung, '2026-12-24', '10:00', TerminArt::Gespraech, 'Gestern');
        $this->termin($sichtung, '2026-12-25', null, TerminArt::Frist, 'Heute ganztägig');
        $this->termin($sichtung, '2026-12-25', '06:59', TerminArt::Gespraech, 'Heute vorbei');
        $this->termin($sichtung, '2026-12-25', '07:00', TerminArt::Gespraech, 'Heute genau jetzt');
        $this->termin($sichtung, '2026-12-25', '14:30', TerminArt::Nachfassen, 'Heute nachmittags');
        $this->termin($sichtung, '2026-12-26', '09:00', TerminArt::Sonstiges, 'Morgen');
        $this->termin($sichtung, '2026-12-26', null, TerminArt::Frist, 'Morgen ganztägig');
        $this->termin($sichtung, '2026-12-27', null, TerminArt::Frist, 'Übermorgen');

        $termine = $this->auswahl()->auswaehlen($anna, self::berlin(self::SEIT))->termine;

        self::assertSame(['Heute ganztägig', 'Heute genau jetzt', 'Heute nachmittags', 'Morgen ganztägig', 'Morgen'], $this->orte($termine));
        self::assertSame(['heute', 'heute', 'heute', 'morgen', 'morgen'], array_map(static fn (Tagesmailtermineintrag $t): string => $t->tag, $termine));
        self::assertSame([null, '07:00', '14:30', null, '09:00'], array_map(static fn (Tagesmailtermineintrag $t): ?string => $t->uhrzeit, $termine));
    }

    public function testBeiMontagBisFreitagAmFreitagBisMontag(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinstellen(7, [1, 2, 3, 4, 5], 70);
        $sichtung = $this->treffer($anna, 'Stelle');
        foreach (['2026-12-25' => 'Freitag', '2026-12-26' => 'Samstag', '2026-12-27' => 'Sonntag', '2026-12-28' => 'Montag', '2026-12-29' => 'Dienstag'] as $datum => $ort) {
            $this->termin($sichtung, $datum, '10:00', TerminArt::Gespraech, $ort);
        }

        $termine = $this->auswahl()->auswaehlen($anna, self::berlin(self::SEIT))->termine;

        self::assertSame(['Freitag', 'Samstag', 'Sonntag', 'Montag'], $this->orte($termine));
        self::assertSame(['heute', 'morgen', 'Sonntag, 27.12.', 'Montag, 28.12.'], array_map(static fn (Tagesmailtermineintrag $t): string => $t->tag, $termine));
    }

    public function testMitNurEinemGewaehltenWochentagBisZumSelbenTagDerNaechstenWoche(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinstellen(7, [5], 70);
        $sichtung = $this->treffer($anna, 'Stelle');
        $this->termin($sichtung, '2026-12-31', null, TerminArt::Frist, 'Donnerstag');
        $this->termin($sichtung, '2027-01-01', '18:00', TerminArt::Gespraech, 'Nächster Freitag');
        $this->termin($sichtung, '2027-01-02', null, TerminArt::Frist, 'Samstag danach');

        $termine = $this->auswahl()->auswaehlen($anna, self::berlin(self::SEIT))->termine;

        self::assertSame(['Donnerstag', 'Nächster Freitag'], $this->orte($termine));
        self::assertSame(['Donnerstag, 31.12.', 'Freitag, 01.01.'], array_map(static fn (Tagesmailtermineintrag $t): string => $t->tag, $termine));
    }

    public function testOhneTermineAnTrefferImStandVerworfenOderAbsageUndOhneTermineAndererKonten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        foreach (Bewerbungsstand::cases() as $stand) {
            $this->termin($this->treffer($anna, 'Stelle '.$stand->value, $stand), '2026-12-25', '12:00', TerminArt::Gespraech, $stand->bezeichnung());
        }
        $this->termin($this->treffer($this->jobsuchendenAnlegen('bernd@example.org'), 'Bernds Stelle'), '2026-12-25', '12:00', TerminArt::Gespraech, 'Bernd');

        $termine = $this->auswahl()->auswaehlen($anna, self::berlin(self::SEIT))->termine;

        self::assertSame(['Neu', 'Interessant', 'Beworben', 'Gespräch', 'Angebot'], $this->orte($termine));
    }

    public function testJeTerminArtUhrzeitTitelFirmaOrtOderLinkUndLinkZumTrefferAberKeineNotiz(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $sichtung = $this->treffer($anna, 'PHP-Entwickler (m/w/d)', firma: 'Beispiel AG');
        $this->termin($sichtung, '2026-12-25', '10:00', TerminArt::Gespraech, 'Hauptstraße 1, Berlin', 'Geheime Notiz');
        $this->termin($sichtung, '2026-12-26', '11:00', TerminArt::Gespraech, 'https://meet.example.org/abc', 'Noch eine Notiz');

        $termine = $this->auswahl()->auswaehlen($anna, self::berlin(self::SEIT))->termine;

        self::assertCount(2, $termine);
        [$vorOrt, $online] = $termine;
        self::assertSame('Gespräch', $vorOrt->art);
        self::assertSame('10:00', $vorOrt->uhrzeit);
        self::assertSame('PHP-Entwickler (m/w/d)', $vorOrt->titel);
        self::assertSame('Beispiel AG', $vorOrt->firma);
        self::assertSame('Hauptstraße 1, Berlin', $vorOrt->ort);
        self::assertNull($vorOrt->link);
        self::assertSame(self::BASIS.'/treffer/'.$sichtung->getId(), $vorOrt->trefferLink);
        self::assertNull($online->ort);
        self::assertSame('https://meet.example.org/abc', $online->link);
        self::assertStringNotContainsString('Notiz', serialize($termine), 'die Notiz steht nicht in der Mail');
    }

    public function testTermineKommenUnabhaengigVonNeuenTreffernUndZaehlenNichtAlsTreffer(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->termin($this->treffer($anna, 'Alte Stelle', Bewerbungsstand::Beworben, '2026-11-01 10:00:00'), '2026-12-26', null, TerminArt::Frist, 'Frist');

        $inhalt = $this->auswahl()->auswaehlen($anna, self::berlin(self::SEIT));

        self::assertSame([], $inhalt->einzeln);
        self::assertSame(0, $inhalt->anzahl());
        self::assertCount(1, $inhalt->termine);
        self::assertFalse($inhalt->istLeer(), 'ein Termin allein löst eine Mail aus');
    }

    public function testDieZeitzoneVonPhpSpieltKeineRolle(): void
    {
        $vorher = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            // 23:30 UTC ist in Berlin schon Samstag, 00:30 Uhr
            self::mockTime(new \DateTimeImmutable('2026-12-25 23:30:00', new \DateTimeZone('UTC')));
            $anna = $this->jobsuchendenAnlegen('anna@example.org');
            $sichtung = $this->treffer($anna, 'Stelle');
            $this->termin($sichtung, '2026-12-25', null, TerminArt::Frist, 'Freitag');
            $this->termin($sichtung, '2026-12-26', '00:15', TerminArt::Gespraech, 'Samstag vorbei');
            $this->termin($sichtung, '2026-12-26', '00:45', TerminArt::Gespraech, 'Samstag');
            $this->termin($sichtung, '2026-12-27', null, TerminArt::Frist, 'Sonntag');

            $termine = $this->auswahl()->auswaehlen($anna, self::berlin(self::SEIT))->termine;

            self::assertSame(['Samstag', 'Sonntag'], $this->orte($termine));
            self::assertSame(['heute', 'morgen'], array_map(static fn (Tagesmailtermineintrag $t): string => $t->tag, $termine));
        } finally {
            date_default_timezone_set($vorher);
        }
    }

    private static function berlin(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * Die Tests nutzen den Ort als Kennung des Termins.
     *
     * @param list<Tagesmailtermineintrag> $termine
     *
     * @return list<string|null>
     */
    private function orte(array $termine): array
    {
        return array_map(static fn (Tagesmailtermineintrag $t): ?string => $t->ort, $termine);
    }

    private function treffer(Jobsuchender $jobsuchender, string $titel, Bewerbungsstand $stand = Bewerbungsstand::Neu, string $trefferSeit = '2026-12-24 08:00:00', string $firma = 'Muster GmbH'): Sichtung
    {
        $am = self::berlin($trefferSeit);
        $stelle = new Stelle($firma, $titel, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(6)), $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([$this->standardSuchprofilId($jobsuchender)], []), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function termin(Sichtung $sichtung, string $datum, ?string $uhrzeit, TerminArt $art, string $ort, ?string $notiz = null): Termin
    {
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable($datum);
        $angaben->uhrzeit = null === $uhrzeit ? null : new \DateTimeImmutable('1970-01-01 '.$uhrzeit);
        $angaben->ort = $ort;
        $angaben->notiz = $notiz;
        $termin = new Termin($sichtung, $angaben, self::berlin('2026-12-20 10:00:00'));
        $this->em()->persist($termin);
        $this->em()->flush();

        return $termin;
    }

    private function auswahl(): Tagesmailauswahl
    {
        return self::getContainer()->get(Tagesmailauswahl::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}

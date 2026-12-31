<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Service\Sichtung\Sichtungsaenderung;
use App\Service\Sichtung\Sichtungsergebnis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SichtungTest extends TestCase
{
    private const string T1 = '2026-11-28 10:00:00';
    private const string T2 = '2026-11-29 10:00:00';
    private const string T3 = '2026-11-30 10:00:00';
    private const string T4 = '2026-12-01 10:00:00';

    public function testBewerbungsstandHatDieSiebenStaendeAusDemGlossar(): void
    {
        self::assertSame(
            ['Neu', 'Interessant', 'Beworben', 'Gespräch', 'Angebot', 'Verworfen', 'Absage'],
            array_map(static fn (Bewerbungsstand $s): string => $s->bezeichnung(), Bewerbungsstand::cases()),
        );
    }

    public function testNeueSichtungOhneBestandenesSuchprofilIstKeinTreffer(): void
    {
        $sichtung = self::sichtung();

        $aenderung = $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T1));

        self::assertSame(Sichtungsaenderung::Keine, $aenderung);
        self::assertFalse($sichtung->istTreffer());
        self::assertNull($sichtung->getBewerbungsstand());
        self::assertNull($sichtung->getTrefferSeit());
        self::assertSame([], $sichtung->getVerlauf());
        self::assertSame([], $sichtung->getBestandeneSuchprofile());
        self::assertSame(self::gescheitert()->filtergruende, $sichtung->getFiltergruende());
        self::assertEquals(self::zeit(self::T1), $sichtung->getGesichtetAm());
    }

    public function testNeuerTrefferStehtAufNeuMitTrefferSeitUndErstemVerlaufseintrag(): void
    {
        $sichtung = self::sichtung();

        $aenderung = $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));

        self::assertSame(Sichtungsaenderung::NeuerTreffer, $aenderung);
        self::assertTrue($sichtung->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertEquals(self::zeit(self::T1), $sichtung->getTrefferSeit());
        self::assertEquals(self::zeit(self::T1), $sichtung->getStandGeaendertAm());
        self::assertSame([[null, Bewerbungsstand::Neu, self::T1]], self::verlauf($sichtung));
        self::assertSame([7], $sichtung->getBestandeneSuchprofile());
        self::assertTrue($sichtung->erfuelltSuchprofile());
    }

    public function testBleibtTrefferOhneNeuenVerlaufseintrag(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));

        $aenderung = $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([7, 8], []), self::zeit(self::T2));

        self::assertSame(Sichtungsaenderung::Keine, $aenderung);
        self::assertEquals(self::zeit(self::T1), $sichtung->getTrefferSeit());
        self::assertCount(1, $sichtung->getVerlauf());
        self::assertSame([7, 8], $sichtung->getBestandeneSuchprofile());
        self::assertEquals(self::zeit(self::T2), $sichtung->getGesichtetAm());
    }

    public function testTrefferBeiNeuFaelltZurueckStandUndVerlaufBleiben(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));

        $aenderung = $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T2));

        self::assertSame(Sichtungsaenderung::Zurueckgefallen, $aenderung);
        self::assertFalse($sichtung->istTreffer());
        self::assertNull($sichtung->getTrefferSeit());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertSame([[null, Bewerbungsstand::Neu, self::T1]], self::verlauf($sichtung));
        self::assertSame([], $sichtung->getBestandeneSuchprofile());
        self::assertSame(self::gescheitert()->filtergruende, $sichtung->getFiltergruende());
    }

    public function testZurueckgefallenerTrefferStehtWiederAufNeuWennErWiederTrefferWird(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T2));

        $aenderung = $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T3));

        self::assertSame(Sichtungsaenderung::NeuerTreffer, $aenderung);
        self::assertTrue($sichtung->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertEquals(self::zeit(self::T3), $sichtung->getTrefferSeit());
        // Der Stand war die ganze Zeit „Neu“, also kein Wechsel im Verlauf
        self::assertSame([[null, Bewerbungsstand::Neu, self::T1]], self::verlauf($sichtung));
    }

    public function testTrefferAbInteressantBleibtTrefferUndErfuelltDieSuchprofileNichtMehr(): void
    {
        foreach ([Bewerbungsstand::Interessant, Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Angebot, Bewerbungsstand::Verworfen, Bewerbungsstand::Absage] as $stand) {
            $sichtung = self::sichtung();
            $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
            $sichtung->standWechseln($stand, self::zeit(self::T2));

            $aenderung = $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T3));

            self::assertSame(Sichtungsaenderung::Keine, $aenderung, $stand->value);
            self::assertTrue($sichtung->istTreffer(), $stand->value);
            self::assertFalse($sichtung->erfuelltSuchprofile(), $stand->value);
            self::assertSame($stand, $sichtung->getBewerbungsstand());
            self::assertEquals(self::zeit(self::T1), $sichtung->getTrefferSeit());
            self::assertSame(self::gescheitert()->filtergruende, $sichtung->getFiltergruende());
        }
    }

    public function testTrefferAbInteressantErfuelltDieSuchprofileWiederWennErWiederBesteht(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T2));
        $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T3));

        $aenderung = $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T4));

        self::assertSame(Sichtungsaenderung::Keine, $aenderung);
        self::assertTrue($sichtung->erfuelltSuchprofile());
        self::assertSame(Bewerbungsstand::Beworben, $sichtung->getBewerbungsstand());
    }

    public function testManuellAufgenommenerTrefferStartetBeiNeuUndBleibtTreffer(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T1));

        $sichtung->manuellAufnehmen(self::zeit(self::T2));

        self::assertTrue($sichtung->istTreffer());
        self::assertTrue($sichtung->istManuellAufgenommen());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertEquals(self::zeit(self::T2), $sichtung->getTrefferSeit());
        self::assertSame([[null, Bewerbungsstand::Neu, self::T2]], self::verlauf($sichtung));

        $aenderung = $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T3));

        self::assertSame(Sichtungsaenderung::Keine, $aenderung);
        self::assertTrue($sichtung->istTreffer());
        self::assertFalse($sichtung->erfuelltSuchprofile());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
    }

    public function testManuellAufnehmenEinesTreffersAendertStandUndTrefferSeitNicht(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Interessant, self::zeit(self::T2));

        $sichtung->manuellAufnehmen(self::zeit(self::T3));

        self::assertTrue($sichtung->istManuellAufgenommen());
        self::assertSame(Bewerbungsstand::Interessant, $sichtung->getBewerbungsstand());
        self::assertEquals(self::zeit(self::T1), $sichtung->getTrefferSeit());
        self::assertCount(2, $sichtung->getVerlauf());
    }

    public function testJederStandwechselKommtInDenVerlauf(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));

        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T2));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T3));
        $sichtung->standWechseln(Bewerbungsstand::Neu, self::zeit(self::T4));

        self::assertSame(
            [
                [null, Bewerbungsstand::Neu, self::T1],
                [Bewerbungsstand::Neu, Bewerbungsstand::Beworben, self::T2],
                [Bewerbungsstand::Beworben, Bewerbungsstand::Neu, self::T4],
            ],
            self::verlauf($sichtung),
        );
        self::assertEquals(self::zeit(self::T4), $sichtung->getStandGeaendertAm());
    }

    public function testZurueckAufNeuGesetzterTrefferKannWiederZurueckfallen(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Interessant, self::zeit(self::T2));
        $sichtung->standWechseln(Bewerbungsstand::Neu, self::zeit(self::T3));

        self::assertSame(Sichtungsaenderung::Zurueckgefallen, $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T4)));
    }

    public function testStandWechselnGehtNurBeiTreffern(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::gescheitert(), self::zeit(self::T1));

        $this->expectException(\LogicException::class);
        $sichtung->standWechseln(Bewerbungsstand::Interessant, self::zeit(self::T2));
    }

    public function testVerwerfenMitVerwerfgrund(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        self::assertNull($sichtung->getVerwerfgrund());

        $sichtung->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T2), '  Zu weit weg  ');

        self::assertSame(Bewerbungsstand::Verworfen, $sichtung->getBewerbungsstand());
        self::assertSame('Zu weit weg', $sichtung->getVerwerfgrund());
        self::assertSame([[null, Bewerbungsstand::Neu, self::T1], [Bewerbungsstand::Neu, Bewerbungsstand::Verworfen, self::T2]], self::verlauf($sichtung));
    }

    public function testVerwerfgrundIstOptional(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));

        $sichtung->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T2), " \n ");

        self::assertSame(Bewerbungsstand::Verworfen, $sichtung->getBewerbungsstand());
        self::assertNull($sichtung->getVerwerfgrund());
    }

    public function testVerwerfgrundGibtEsNurBeiVerworfen(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));

        try {
            $sichtung->standWechseln(Bewerbungsstand::Interessant, self::zeit(self::T2), 'Zu weit weg');
            self::fail('Ein Verwerfgrund bei „Interessant“ wurde angenommen.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertNull($sichtung->getVerwerfgrund());
        self::assertCount(1, $sichtung->getVerlauf());
    }

    public function testWechselWegVonVerworfenEntferntDenVerwerfgrund(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T2), 'Zu weit weg');

        $sichtung->standWechseln(Bewerbungsstand::Interessant, self::zeit(self::T3));

        self::assertNull($sichtung->getVerwerfgrund());
        self::assertCount(3, $sichtung->getVerlauf());
    }

    public function testErneutesVerwerfenErsetztDenVerwerfgrundOhneVerlaufseintrag(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T2), 'Zu weit weg');

        $sichtung->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T3), 'Gehalt zu niedrig');

        self::assertSame('Gehalt zu niedrig', $sichtung->getVerwerfgrund());
        self::assertCount(2, $sichtung->getVerlauf());
        self::assertEquals(self::zeit(self::T2), $sichtung->getStandGeaendertAm());
    }

    public function testUebernimmtDieEntfernungBeiJedemSichten(): void
    {
        $sichtung = self::sichtung();

        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([7], [], 59), self::zeit(self::T1));
        self::assertSame(59, $sichtung->getEntfernungKm());

        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([7], [], null), self::zeit(self::T2));
        self::assertNull($sichtung->getEntfernungKm());
    }

    public function testVermerktOrtOhneKoordinaten(): void
    {
        $am = self::zeit(self::T1);
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', $am);
        $stelle->ortHinzufuegen('München', null, null, null);
        $sichtung = new Sichtung(new Jobsuchender('a@example.org', $am), $stelle, $am);

        self::assertTrue($sichtung->istOrtOhneKoordinaten());

        $stelle->ortHinzufuegen('Augsburg', '86150', 48.3705449, 10.8979522);
        self::assertFalse($sichtung->istOrtOhneKoordinaten());
    }

    public function testNotizenSindEinFreitextOhneVerlauf(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        self::assertNull($sichtung->getNotizen());

        $sichtung->notizenSetzen("Ansprechpartnerin anrufen.\n\nGehalt im Gespräch klären.");

        self::assertSame("Ansprechpartnerin anrufen.\n\nGehalt im Gespräch klären.", $sichtung->getNotizen());
        self::assertCount(1, $sichtung->getVerlauf());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
    }

    public function testNotizenErsetzenDieBisherigen(): void
    {
        $sichtung = self::sichtung();
        $sichtung->notizenSetzen('Erste Notiz');

        $sichtung->notizenSetzen('Zweite Notiz');

        self::assertSame('Zweite Notiz', $sichtung->getNotizen());
    }

    public function testNotizenOhneRaenderUndLeerSindKeine(): void
    {
        $sichtung = self::sichtung();

        $sichtung->notizenSetzen("  \n Notiz mit Rand \n ");
        self::assertSame('Notiz mit Rand', $sichtung->getNotizen());

        $sichtung->notizenSetzen(" \n\t ");
        self::assertNull($sichtung->getNotizen());

        $sichtung->notizenSetzen('Wieder eine');
        $sichtung->notizenSetzen(null);
        self::assertNull($sichtung->getNotizen());
    }

    public function testEigenesBeworbenAmOhneVerlaufseintragUndOhneStandwechsel(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T3));
        self::assertNull($sichtung->getBeworbenAmEigen());
        self::assertSame(self::T3, $sichtung->beworbenAmAutomatisch()?->format('Y-m-d H:i:s'));

        $sichtung->beworbenAmAendern(self::zeit('2026-11-20 00:00:00'));

        self::assertSame('2026-11-20', $sichtung->getBeworbenAmEigen()?->format('Y-m-d'));
        self::assertSame(self::T3, $sichtung->beworbenAmAutomatisch()?->format('Y-m-d H:i:s'), 'das automatische bleibt');
        self::assertSame(self::T3, $sichtung->getStandGeaendertAm()?->format('Y-m-d H:i:s'), 'Funkstille rechnet weiter mit dem Standwechsel');
        self::assertSame([
            [null, Bewerbungsstand::Neu, self::T1],
            [Bewerbungsstand::Neu, Bewerbungsstand::Beworben, self::T3],
        ], self::verlauf($sichtung));
    }

    public function testLeerenStelltDasAutomatischeWiederHer(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T3));
        $sichtung->beworbenAmAendern(self::zeit('2026-11-20 00:00:00'));

        $sichtung->beworbenAmAendern(null);

        self::assertNull($sichtung->getBeworbenAmEigen());
    }

    public function testBeworbenAmGibtEsNurBeiEinerBewerbung(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Interessant, self::zeit(self::T2));
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T3));
        self::assertNull($sichtung->beworbenAmAutomatisch());

        $this->expectException(\LogicException::class);
        $sichtung->beworbenAmAendern(self::zeit('2026-11-20 00:00:00'));
    }

    #[DataProvider('vorBewerbung')]
    public function testZurueckAufNeuOderInteressantIstKeineBewerbungMehr(Bewerbungsstand $zurueck): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T2));
        self::assertTrue($sichtung->istBewerbung());

        $sichtung->standWechseln($zurueck, self::zeit(self::T3));

        self::assertFalse($sichtung->istBewerbung());
        $this->expectException(\LogicException::class);
        $sichtung->beworbenAmAendern(self::zeit('2026-11-20 00:00:00'));
    }

    public function testAbsageOderVerworfenNachLaufenderBewerbungBleibtBewerbung(): void
    {
        $abgesagt = self::sichtung();
        $abgesagt->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $abgesagt->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T2));
        $abgesagt->standWechseln(Bewerbungsstand::Absage, self::zeit(self::T3));
        self::assertTrue($abgesagt->istBewerbung());

        $verworfen = self::sichtung();
        $verworfen->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $verworfen->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T2));
        $verworfen->standWechseln(Bewerbungsstand::Interessant, self::zeit(self::T3));
        $verworfen->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T4));
        self::assertTrue($verworfen->istBewerbung(), 'wie in der Tabelle: vorher irgendwann laufend');

        $nie = self::sichtung();
        $nie->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $nie->standWechseln(Bewerbungsstand::Verworfen, self::zeit(self::T2));
        self::assertFalse($nie->istBewerbung());
    }

    /**
     * @return iterable<string, array{Bewerbungsstand}>
     */
    public static function vorBewerbung(): iterable
    {
        yield 'Neu' => [Bewerbungsstand::Neu];
        yield 'Interessant' => [Bewerbungsstand::Interessant];
    }

    #[DataProvider('vorBewerbung')]
    public function testErneutZurBewerbungAusNeuOderInteressantEntfaelltDasEigene(Bewerbungsstand $zurueck): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T2));
        $sichtung->beworbenAmAendern(self::zeit('2026-11-20 00:00:00'));

        $sichtung->standWechseln($zurueck, self::zeit(self::T3));
        self::assertSame('2026-11-20', $sichtung->getBeworbenAmEigen()?->format('Y-m-d'), 'bleibt, solange es keine neue Bewerbung ist');

        $sichtung->standWechseln(Bewerbungsstand::Gespraech, self::zeit(self::T4));
        self::assertNull($sichtung->getBeworbenAmEigen());
    }

    public function testWechselZwischenLaufendenStaendenUndAbsageBehaltenDasEigene(): void
    {
        $sichtung = self::sichtung();
        $sichtung->ergebnisUebernehmen(self::bestanden(), self::zeit(self::T1));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T2));
        $sichtung->beworbenAmAendern(self::zeit('2026-11-20 00:00:00'));

        $sichtung->standWechseln(Bewerbungsstand::Gespraech, self::zeit(self::T3));
        $sichtung->standWechseln(Bewerbungsstand::Beworben, self::zeit(self::T3));
        $sichtung->standWechseln(Bewerbungsstand::Absage, self::zeit(self::T4));
        $sichtung->standWechseln(Bewerbungsstand::Angebot, self::zeit(self::T4));

        self::assertSame('2026-11-20', $sichtung->getBeworbenAmEigen()?->format('Y-m-d'));
    }

    private static function sichtung(): Sichtung
    {
        $am = self::zeit(self::T1);

        return new Sichtung(new Jobsuchender('a@example.org', $am), new Stelle('Beispiel GmbH', 'PHP-Entwickler', $am), $am);
    }

    private static function bestanden(): Sichtungsergebnis
    {
        return new Sichtungsergebnis([7], [['suchprofil_id' => 8, 'suchprofil' => 'Java', 'gruende' => ['Kein Keyword in Titel oder Beschreibung']]]);
    }

    private static function gescheitert(): Sichtungsergebnis
    {
        return new Sichtungsergebnis([], [
            ['suchprofil_id' => 7, 'suchprofil' => 'PHP', 'gruende' => ['Ausschluss-Keyword „Senior“ im Titel']],
            ['suchprofil_id' => 8, 'suchprofil' => 'Java', 'gruende' => ['Kein Keyword in Titel oder Beschreibung']],
        ]);
    }

    private static function zeit(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit);
    }

    /**
     * @return list<array{?Bewerbungsstand, Bewerbungsstand, string}>
     */
    private static function verlauf(Sichtung $sichtung): array
    {
        return array_map(
            static fn (StandVerlauf $eintrag): array => [$eintrag->getVon(), $eintrag->getNach(), $eintrag->getAm()->format('Y-m-d H:i:s')],
            $sichtung->getVerlauf(),
        );
    }
}

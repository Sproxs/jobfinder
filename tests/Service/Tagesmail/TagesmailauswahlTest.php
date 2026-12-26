<?php

declare(strict_types=1);

namespace App\Tests\Service\Tagesmail;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmailauswahl;
use App\Service\Tagesmail\Tagesmailtreffer;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Auswahl der Tagesmail (Konzept § 4.8, #259): neue Treffer im Stand Neu seit einem Zeitpunkt, die noch
 * ausgeschrieben sind und den Mindest-Score erreichen; Treffer ohne Bewertung nur, wenn sie nicht auf eine Bewertung
 * warten. Höchstens 15 einzeln, Score absteigend, dann ohne Score, neueste zuerst.
 */
final class TagesmailauswahlTest extends KernelTestCase
{
    use LlmBauen;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-25 07:00:00';
    private const string SEIT = '2026-12-24 07:00:00';
    private const string KEY_AM = '2026-12-24 12:00:00';

    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->anbieter = new LlmAnbieterAttrappe(daten: []);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
    }

    public function testNimmtNeueTrefferImStandNeuSeitDemZeitpunktMitMindestScore(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: '2026-12-01 00:00:00');
        $dabei = $this->bewerten($this->treffer($anna, 'Dabei', '2026-12-24 08:00:00'), 70);
        $genauSeit = $this->bewerten($this->treffer($anna, 'Genau seit', self::SEIT), 90);

        $this->bewerten($this->treffer($anna, 'Score 69', '2026-12-24 08:00:00'), 69);
        $this->bewerten($this->treffer($anna, 'Vor dem Zeitpunkt', '2026-12-24 06:59:59'), 95);
        $this->bewerten($this->treffer($anna, 'Interessant', '2026-12-24 08:00:00', Bewerbungsstand::Interessant), 95);
        $this->bewerten($this->treffer($anna, 'Verworfen', '2026-12-24 08:00:00', Bewerbungsstand::Verworfen), 95);
        $this->bewerten($this->treffer($anna, 'Keine Treffer', '2026-12-24 08:00:00', treffer: false), 95);
        $this->bewerten($this->treffer($anna, 'Manuell aufgenommen', '2026-12-24 08:00:00', manuellAufgenommen: true), 95);
        $this->bewerten($this->treffer($anna, 'Anzeige verschwunden', '2026-12-24 08:00:00', anzeigeVerschwunden: true), 95);
        $this->bewerten($this->treffer($anna, 'Nur eigene manuelle Anzeige', '2026-12-24 08:00:00', quelle: Anzeige::QUELLE_MANUELL), 95);
        $this->bewerten($this->treffer($this->jobsuchendenAnlegen('bernd@example.org'), 'Bernds Treffer', '2026-12-24 08:00:00'), 95);

        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT));

        self::assertSame(['Genau seit', 'Dabei'], $this->titel($inhalt->einzeln));
        self::assertSame(0, $inhalt->weitere);
        self::assertSame(2, $inhalt->anzahl());
        self::assertSame([90, 70], array_map(static fn (Tagesmailtreffer $t): ?int => $t->score, $inhalt->einzeln));
        self::assertSame([$genauSeit->getId(), $dabei->getId()], array_map(static fn (Tagesmailtreffer $t): int => $t->sichtungId, $inhalt->einzeln));
    }

    public function testEineEigeneManuelleAnzeigeNebenEinerAnzeigeEinerAnderenQuelleStoertNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $sichtung = $this->treffer($anna, 'BA und manuell', '2026-12-24 08:00:00');
        $manuell = new Anzeige($sichtung->getStelle(), Anzeige::QUELLE_MANUELL, 'm-1', new \DateTimeImmutable('2026-12-24 08:00:00'), $anna);
        $manuell->eigeneAngabenSetzen('Muster GmbH', 'BA und manuell', null);
        $this->em()->persist($manuell);
        $this->em()->flush();

        self::assertSame(['BA und manuell'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testStellenAusEigenenAlertMailsKommenHinein(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $this->bewerten($this->treffer($anna, 'Nur eigene Anzeige aus einer Mail', '2026-12-24 08:00:00', quelle: Anzeige::QUELLE_LINKEDIN), 95);
        $this->bewerten($this->treffer($anna, 'Eigene Anzeige aus einer Mail verschwunden', '2026-12-24 08:00:00', anzeigeVerschwunden: true, quelle: Anzeige::QUELLE_LINKEDIN), 95);

        $nurFremd = $this->bewerten($this->treffer($anna, 'Nur fremde Anzeige aus einer Mail', '2026-12-24 08:00:00', anzeigeVerschwunden: true), 95);
        $this->anzeigeAusMail($nurFremd->getStelle(), $bernd, 'Nur fremde Anzeige aus einer Mail');

        $beides = $this->bewerten($this->treffer($anna, 'BA und eigene Anzeige aus einer Mail', '2026-12-24 08:00:00'), 80);
        $this->anzeigeAusMail($beides->getStelle(), $anna, 'BA und eigene Anzeige aus einer Mail');

        self::assertSame(
            ['Nur eigene Anzeige aus einer Mail', 'BA und eigene Anzeige aus einer Mail'],
            $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln),
        );
    }

    /**
     * Das Arbeitsmodell aus einer Mail gilt in der Tagesmail für ihren Empfänger, nicht für andere (#293).
     */
    public function testDasArbeitsmodellAusEinerMailGiltNurFuerIhrenEmpfaenger(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $sichtung = $this->bewerten($this->treffer($anna, 'Entwickler', '2026-12-24 08:00:00'), 90);
        $stelle = $sichtung->getStelle();
        $stelle->setArbeitsmodell(Arbeitsmodell::HomeofficeMoeglich);
        $this->anzeigeAusMail($stelle, $anna, 'Entwickler', Arbeitsmodell::Remote);
        $fuerBernd = new Sichtung($bernd, $stelle, new \DateTimeImmutable('2026-12-24 08:00:00'));
        $fuerBernd->ergebnisUebernehmen(new Sichtungsergebnis([$this->standardSuchprofilId($bernd)], []), new \DateTimeImmutable('2026-12-24 08:00:00'));
        $this->em()->persist($fuerBernd);
        $this->em()->flush();
        $this->bewerten($fuerBernd, 90);

        $fuerAnna = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln;
        $fuerBerndAuswahl = $this->auswahl()->auswaehlen($bernd, new \DateTimeImmutable(self::SEIT))->einzeln;

        self::assertSame([Arbeitsmodell::Remote], array_map(static fn (Tagesmailtreffer $t): Arbeitsmodell => $t->arbeitsmodell, $fuerAnna));
        self::assertSame([Arbeitsmodell::HomeofficeMoeglich], array_map(static fn (Tagesmailtreffer $t): Arbeitsmodell => $t->arbeitsmodell, $fuerBerndAuswahl));
    }

    public function testTrefferNurAusgenommenerSuchprofileKommenNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ausgenommen = (int) $this->suchprofilDirektAnlegen($anna, 'Ausgenommen', inTagesmail: false)->getId();
        $auchAusgenommen = (int) $this->suchprofilDirektAnlegen($anna, 'Auch ausgenommen', inTagesmail: false)->getId();
        $this->treffer($anna, 'Nur ausgenommen', '2026-12-24 08:00:00', suchprofile: [$ausgenommen, $auchAusgenommen]);

        self::assertSame([], $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln);
    }

    public function testGemischtGenuegtEinSuchprofilMitHaekchen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ausgenommen = (int) $this->suchprofilDirektAnlegen($anna, 'Ausgenommen', inTagesmail: false)->getId();
        $mitHaekchen = (int) $this->suchprofilDirektAnlegen($anna, 'Mit Häkchen')->getId();
        $this->treffer($anna, 'Gemischt', '2026-12-24 08:00:00', suchprofile: [$ausgenommen, $mitHaekchen]);
        $this->treffer($anna, 'Nur ausgenommen', '2026-12-24 08:00:00', suchprofile: [$ausgenommen]);

        self::assertSame(['Gemischt'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testAlleSuchprofileMitHaekchen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $erstes = (int) $this->suchprofilDirektAnlegen($anna, 'Erstes')->getId();
        $zweites = (int) $this->suchprofilDirektAnlegen($anna, 'Zweites')->getId();
        $this->treffer($anna, 'Beide', '2026-12-24 09:00:00', suchprofile: [$erstes, $zweites]);
        $this->treffer($anna, 'Nur das zweite', '2026-12-24 08:00:00', suchprofile: [$zweites]);

        self::assertSame(['Beide', 'Nur das zweite'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testZaehltNurEinAktivesSuchprofilMitHaekchen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $inaktiv = (int) $this->suchprofilDirektAnlegen($anna, 'Inaktiv', aktiv: false)->getId();
        $bernds = (int) $this->suchprofilDirektAnlegen($this->jobsuchendenAnlegen('bernd@example.org'), 'Bernds')->getId();
        $this->treffer($anna, 'Nur inaktives', '2026-12-24 08:00:00', suchprofile: [$inaktiv]);
        $this->treffer($anna, 'Fremdes Suchprofil', '2026-12-24 08:00:00', suchprofile: [$bernds]);
        $this->treffer($anna, 'Gelöschtes Suchprofil', '2026-12-24 08:00:00', suchprofile: [999999]);

        self::assertSame([], $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln);
    }

    public function testMindestScoreIstEinstellbar(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: '2026-12-01 00:00:00');
        $this->bewerten($this->treffer($anna, 'Score 50', '2026-12-24 08:00:00'), 50);
        $this->bewerten($this->treffer($anna, 'Score 49', '2026-12-24 08:00:00'), 49);

        self::assertSame(['Score 50'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT), 50)->einzeln));
    }

    public function testMassgeblichIstDieAktuelleBewertung(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: '2026-12-01 00:00:00');
        $sichtung = $this->bewerten($this->treffer($anna, 'Neu bewertet', '2026-12-24 08:00:00'), 90, '2026-12-24 09:00:00');
        $this->bewerten($sichtung, 40, '2026-12-24 10:00:00');

        self::assertSame([], $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln);
    }

    public function testOhneKiKommenTrefferOhneBewertung(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->treffer($anna, 'Ohne Bewertung', '2026-12-24 08:00:00');

        self::assertSame(['Ohne Bewertung'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testMitKeyWartenNeueTrefferAufIhreBewertungAeltereKommenOhne(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);
        $this->treffer($anna, 'Vor dem Key', '2026-12-24 11:00:00');
        $this->treffer($anna, 'Genau beim Key', self::KEY_AM);
        $this->treffer($anna, 'Nach dem Key', '2026-12-24 12:00:01');

        self::assertSame(['Genau beim Key', 'Vor dem Key'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testBeiUngueltigemKeyWartenNeueTrefferWeiter(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->treffer($anna, 'Vor dem Key', '2026-12-24 11:00:00');
        $this->treffer($anna, 'Nach dem Key', '2026-12-24 14:00:00');

        self::assertSame(['Vor dem Key'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testBeiNichtEntschluesselbaremKeyWartenNeueTrefferWeiter(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyNichtEntschluesselbar($anna, am: self::KEY_AM);
        $this->treffer($anna, 'Nach dem Key', '2026-12-24 14:00:00');

        self::assertSame([], $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln);
    }

    public function testBeiAufgebrauchtemGuthabenWartenNeueTrefferWeiter(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 invalid_request_error – Your credit balance is too low');
        $llm = self::getContainer()->get(Llm::class);
        try {
            $llm->anfragen(new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], LlmZweck::Bewerten, $anna));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        self::assertTrue($llm->guthabenAufgebraucht($anna), 'Anthropic hat aufgebrauchtes Guthaben gemeldet');
        $this->treffer($anna, 'Vor dem Key', '2026-12-24 11:00:00');
        $this->treffer($anna, 'Nach dem Key', '2026-12-24 14:00:00');

        self::assertSame(['Vor dem Key'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testMitTageslimitNullGiltDasKontoAlsOhneKi(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);
        $anna->setTageslimit(0);
        $this->em()->flush();
        $this->treffer($anna, 'Nach dem Key', '2026-12-24 14:00:00');

        self::assertSame(['Nach dem Key'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testMitKiFreigabeZaehltDieZustimmung(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, am: '2026-12-01 00:00:00');
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->kiFreigabeAnlegen($anna, $admin, zugestimmtAm: self::KEY_AM);
        $this->treffer($anna, 'Vor der Zustimmung', '2026-12-24 11:00:00');
        $this->treffer($anna, 'Nach der Zustimmung', '2026-12-24 14:00:00');

        self::assertSame(['Vor der Zustimmung'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testBeiRuhenderKiFreigabeWartenNeueTrefferWeiter(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->kiFreigabeAnlegen($anna, $admin, zugestimmtAm: self::KEY_AM);
        $this->treffer($anna, 'Nach der Zustimmung', '2026-12-24 14:00:00');

        self::assertSame([], $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln, 'der Admin hat keinen Key: Die Freigabe ruht');
    }

    public function testKiFreigabeMitTageslimitNullGiltAlsOhneKi(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, am: '2026-12-01 00:00:00');
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->kiFreigabeAnlegen($anna, $admin, tageslimit: 0, zugestimmtAm: self::KEY_AM);
        $this->treffer($anna, 'Nach der Zustimmung', '2026-12-24 14:00:00');

        self::assertSame(['Nach der Zustimmung'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testKiFreigabeOhneZustimmungGiltAlsOhneKi(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, am: '2026-12-01 00:00:00');
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->kiFreigabeAnlegen($anna, $admin, zugestimmtAm: null);
        $this->treffer($anna, 'Ohne Bewertung', '2026-12-24 14:00:00');

        self::assertSame(['Ohne Bewertung'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testBeendeteKiFreigabeGiltAlsOhneKi(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, am: '2026-12-01 00:00:00');
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $freigabe = $this->kiFreigabeAnlegen($anna, $admin, zugestimmtAm: self::KEY_AM);
        $freigabe->beenden(new \DateTimeImmutable('2026-12-24 13:00:00'));
        $this->em()->flush();
        $this->treffer($anna, 'Nach dem Ende', '2026-12-24 14:00:00');

        self::assertSame(['Nach dem Ende'], $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln));
    }

    public function testReihenfolgeScoreAbsteigendDannOhneScoreNeuesteZuerst(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);
        $this->treffer($anna, 'Ohne Score, älter', '2026-12-24 08:00:00');
        $this->treffer($anna, 'Ohne Score, neuer', '2026-12-24 09:00:00');
        $this->bewerten($this->treffer($anna, 'Score 80, älter', '2026-12-24 13:00:00'), 80);
        $this->bewerten($this->treffer($anna, 'Score 80, neuer', '2026-12-24 14:00:00'), 80);
        $this->bewerten($this->treffer($anna, 'Score 95', '2026-12-24 13:00:00'), 95);

        self::assertSame(
            ['Score 95', 'Score 80, neuer', 'Score 80, älter', 'Ohne Score, neuer', 'Ohne Score, älter'],
            $this->titel($this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT))->einzeln),
        );
    }

    public function testOhneNeueTrefferIstDieAuswahlLeer(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT));

        self::assertSame([], $inhalt->einzeln);
        self::assertSame(0, $inhalt->weitere);
        self::assertSame(0, $inhalt->anzahl());
        self::assertTrue($inhalt->istLeer());
    }

    public function testFuenfzehnTrefferStehenAlleEinzeln(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        for ($i = 1; $i <= 15; ++$i) {
            $this->treffer($anna, 'Treffer '.$i, \sprintf('2026-12-24 %02d:00:00', 7 + $i));
        }

        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT));

        self::assertCount(15, $inhalt->einzeln);
        self::assertSame(0, $inhalt->weitere);
        self::assertSame(15, $inhalt->anzahl());
        self::assertFalse($inhalt->istLeer());
    }

    public function testAbSechzehnTrefferStehenDie15BestenEinzelnUndDerRestAlsZahl(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        for ($i = 1; $i <= 16; ++$i) {
            $this->treffer($anna, 'Treffer '.$i, \sprintf('2026-12-24 %02d:00:00', 7 + $i));
        }

        $inhalt = $this->auswahl()->auswaehlen($anna, new \DateTimeImmutable(self::SEIT));

        self::assertCount(15, $inhalt->einzeln);
        self::assertSame('Treffer 16', $inhalt->einzeln[0]->titel, 'neueste zuerst');
        self::assertNotContains('Treffer 1', $this->titel($inhalt->einzeln), 'der älteste fällt in den Rest');
        self::assertSame(1, $inhalt->weitere);
        self::assertSame(16, $inhalt->anzahl());
    }

    /**
     * @param list<Tagesmailtreffer> $treffer
     *
     * @return list<string>
     */
    private function titel(array $treffer): array
    {
        return array_map(static fn (Tagesmailtreffer $t): string => $t->titel, $treffer);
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
        string $quelle = 'ba',
        ?array $suchprofile = null,
    ): Sichtung {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $anzeige = new Anzeige($stelle, $quelle, 'ref-'.bin2hex(random_bytes(6)), $am, Anzeige::istPrivateQuelle($quelle) ? $jobsuchender : null);
        if (Anzeige::istPrivateQuelle($quelle)) {
            $anzeige->eigeneAngabenSetzen('Muster GmbH', $titel, null);
            $stelle->alsNichtMehrAusgeschriebenMarkieren($am);
        }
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

    /**
     * Eine aktive Anzeige aus einer LinkedIn-Mail an $jobsuchenden (privat, § 4.4 „Private Anzeigen“) an der Stelle.
     */
    private function anzeigeAusMail(Stelle $stelle, Jobsuchender $jobsuchender, string $titel, ?Arbeitsmodell $arbeitsmodell = null): void
    {
        $am = new \DateTimeImmutable('2026-12-24 08:00:00');
        $anzeige = new Anzeige($stelle, Anzeige::QUELLE_LINKEDIN, $jobsuchender->getId().':'.random_int(1, 999999), $am, $jobsuchender);
        $anzeige->eigeneAngabenSetzen('Muster GmbH', $titel, null);
        if (null !== $arbeitsmodell) {
            $anzeige->arbeitsmodellSetzen($arbeitsmodell);
        }
        $this->em()->persist($anzeige);
        $this->em()->flush();
    }

    private function bewerten(Sichtung $sichtung, int $score, string $am = '2026-12-24 20:00:00'): Sichtung
    {
        $antwort = Bewertungsantwort::pruefen(['score' => $score, 'begruendung' => 'Passt.', 'pro' => ['Symfony'], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable($am)));
        $this->em()->flush();

        return $sichtung;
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

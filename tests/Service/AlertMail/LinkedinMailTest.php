<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\LinkedinMail;
use App\Service\AlertMail\Mailinhalt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Liest Stellen aus LinkedIn-Mails (#251) gegen echte, anonymisierte Mails aus tests/Fixtures/linkedin/.
 */
final class LinkedinMailTest extends TestCase
{
    public function testEmpfehlungPassendZumProfilMitPlzAlsOrt(): void
    {
        $stellen = self::stellen('empfehlung-passend-zum-profil');

        self::assertCount(6, $stellen);
        self::assertEquals(
            new AngabenAusMail('(Junior) PHP Fullstack Entwickler (m/w/d) Mietwagen International', 'CHECK24', '80339', 'https://www.linkedin.com/jobs/view/4000000002/', '4000000002'),
            $stellen[0],
        );
        self::assertEquals(
            new AngabenAusMail('Webentwickler React / Angular (all gender)', 'ALTEN', 'München', 'https://www.linkedin.com/jobs/view/4000000007/', '4000000007'),
            $stellen[5],
            '„Mit Lebenslauf und Profil bewerben“ ist kein Ort.',
        );
    }

    public function testEmpfehlungEinerFirma(): void
    {
        $stellen = self::stellen('empfehlung-eine-firma');

        self::assertSame(
            [
                ['(Staff) Software Engineer – Rental Software (m/f/d)', 'Mustermobil', 'München', '4000000008'],
                ['Senior Full Stack Engineer — Fleet Management (m/f/d)', 'Mustermobil', 'München', '4000000009'],
                ['(Senior) Backend Engineer (m/f/d)', 'Mustermobil', 'München', '4000000010'],
            ],
            array_map(static fn (AngabenAusMail $a): array => [$a->titel, $a->firma, $a->ort, $a->externeId], $stellen),
        );
    }

    public function testEmpfehlungMitGruppenUeberspringtSuchlinks(): void
    {
        $stellen = self::stellen('empfehlung-mit-gruppen');

        self::assertSame(
            [
                ['Web Developer | Full Time (m/w/d)', 'CONROO', 'Deutschland'],
                ['Junior Full Stack Engineer', 'Code Compass 🧭', 'München'],
                ['Frontend Developer', 'Code Compass 🧭', 'München'],
                ['Frontend Developer (w/m/d) – Angular, TypeScript & JavaScript', 'HUK-COBURG', 'Coburg'],
                ['Junior Web Entwickler (m/w/d)', 'FinMent', '10629'],
                ['Software Developer (w/m/d)', 'Südvolt GmbH', 'München'],
            ],
            array_map(static fn (AngabenAusMail $a): array => [$a->titel, $a->firma, $a->ort], $stellen),
        );
    }

    public function testAehnlicheJobsOhneDieFrueherAngeseheneStelle(): void
    {
        $stellen = self::stellen('aehnliche-jobs');

        self::assertCount(8, $stellen);
        self::assertSame('4000000018', $stellen[0]->externeId);
        self::assertSame(['PHP Fullstack Entwickler (m/w/d)', 'ISO-Gruppe', 'Deutschland'], [$stellen[0]->titel, $stellen[0]->firma, $stellen[0]->ort]);
        self::assertSame('4000000025', $stellen[7]->externeId);
        self::assertNotContains('4000000017', array_map(static fn (AngabenAusMail $a): string => $a->externeId, $stellen));
    }

    public function testGespeicherterJobMitLinkOhneSchraegstrich(): void
    {
        self::assertEquals(
            [new AngabenAusMail('(Junior) Frontend Engineer — Broker (m/f/x)', 'Scalable Capital', 'München, Bayern, Deutschland', 'https://www.linkedin.com/jobs/view/4000000001/', '4000000001')],
            self::stellen('gespeicherter-job'),
        );
    }

    public function testMailOhneStelle(): void
    {
        self::assertSame([], self::stellen('ohne-stelle'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixtures(): iterable
    {
        foreach (['aehnliche-jobs', 'empfehlung-eine-firma', 'empfehlung-mit-gruppen', 'empfehlung-passend-zum-profil', 'gespeicherter-job'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('fixtures')]
    public function testLinksOhnePersoenlicheKennungen(string $name): void
    {
        foreach (self::stellen($name) as $stelle) {
            self::assertMatchesRegularExpression('#^https://www\.linkedin\.com/jobs/view/\d+/$#', (string) $stelle->link);
        }
    }

    public function testLinksAufAndereHostsWerdenVerworfen(): void
    {
        $text = <<<'TEXT'
            Echte Stelle
            Firma A
            Berlin
            Jobangebot ansehen: https://www.linkedin.com/comm/jobs/view/123/?trackingId=abc&midToken=geheim

            ---------------------------------------------------------

            Gefälschte Stelle
            Firma B
            Hamburg
            Jobangebot ansehen: https://www.linkedin.com.example.org/comm/jobs/view/456/?midToken=geheim

            ---------------------------------------------------------

            Fremde Stelle
            Firma C
            Köln
            Jobangebot ansehen: https://example.org/jobs/view/789/

            ---------------------------------------------------------

            Ohne https
            Firma D
            Bonn
            Jobangebot ansehen: http://www.linkedin.com/jobs/view/790/

            ---------------------------------------------------------

            Andere Subdomain
            Firma E
            Essen
            Jobangebot ansehen: https://de.linkedin.com/comm/jobs/view/791?refId=x
            TEXT;

        self::assertEquals(
            [
                new AngabenAusMail('Echte Stelle', 'Firma A', 'Berlin', 'https://www.linkedin.com/jobs/view/123/', '123'),
                new AngabenAusMail('Andere Subdomain', 'Firma E', 'Essen', 'https://www.linkedin.com/jobs/view/791/', '791'),
            ],
            LinkedinMail::stellen($text),
        );
    }

    public function testUnvollstaendigeBloeckeZaehlenNicht(): void
    {
        $text = <<<'TEXT'
            Nur Titel
            Jobangebot ansehen: https://www.linkedin.com/comm/jobs/view/1/

            Kein Stellenlink
            Firma
            Ort
            Jobangebot ansehen: https://www.linkedin.com/comm/jobs/search-results/?keywords=x
            TEXT;

        self::assertSame([], LinkedinMail::stellen($text));
    }

    public function testEinOrtUeber255ZeichenVerwirftDenBlock(): void
    {
        $text = "Zu langer Ort\nFirma A\n".str_repeat('ü', LinkedinMail::MAX_ORT_ZEICHEN + 1)."\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/1/\n\n"
            ."Gerade noch\nFirma B\n".str_repeat('ü', LinkedinMail::MAX_ORT_ZEICHEN)."\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/2/\n";

        $stellen = LinkedinMail::stellen($text);

        self::assertSame(['2'], array_map(static fn (AngabenAusMail $a): string => $a->externeId, $stellen));
    }

    public function testDieselbeStelleZweimalInDerMailZaehltEinmal(): void
    {
        $block = "Titel\nFirma\nOrt\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/5/?a=1\n\n";

        self::assertCount(1, LinkedinMail::stellen($block.$block));
    }

    public function testErkenntLinkedinAnDerAbsenderdomain(): void
    {
        self::assertTrue(LinkedinMail::istVon('jobs-noreply@linkedin.com'));
        self::assertTrue(LinkedinMail::istVon('jobalerts-noreply@linkedin.com'));
        self::assertTrue(LinkedinMail::istVon('JOBS-NOREPLY@LinkedIn.com'));
        self::assertFalse(LinkedinMail::istVon('info@email.stepstone.de'));
        self::assertFalse(LinkedinMail::istVon('jobs@linkedin.com.example.org'));
        self::assertFalse(LinkedinMail::istVon(''));
    }

    /**
     * @return list<AngabenAusMail>
     */
    private static function stellen(string $name): array
    {
        $roh = file_get_contents(__DIR__.'/../../Fixtures/linkedin/'.$name.'.eml');
        self::assertIsString($roh);
        $text = Mailinhalt::ausRoh($roh)->text;
        self::assertNotNull($text);

        return LinkedinMail::stellen($text);
    }
}

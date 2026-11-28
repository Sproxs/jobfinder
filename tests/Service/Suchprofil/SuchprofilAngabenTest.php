<?php

declare(strict_types=1);

namespace App\Tests\Service\Suchprofil;

use App\Entity\RemoteModus;
use App\Service\Suchprofil\SuchprofilAngaben;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SuchprofilAngabenTest extends KernelTestCase
{
    public function testVollstaendigeAngabenSindGueltig(): void
    {
        self::assertSame([], $this->fehler(self::gueltig()));
    }

    public function testNameIstPflicht(): void
    {
        $angaben = self::gueltig();
        $angaben->name = '   ';

        self::assertSame(['name' => 'Gib dem Suchprofil einen Namen.'], $this->fehler($angaben));
    }

    public function testMindestensEinKeyword(): void
    {
        $angaben = self::gueltig();
        $angaben->keywords = [];

        self::assertSame(['keywords' => 'Gib mindestens ein Keyword an.'], $this->fehler($angaben));
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function ungueltigeUmkreise(): iterable
    {
        yield 'fehlt' => [null];
        yield 'null km' => [0];
        yield 'negativ' => [-5];
    }

    #[DataProvider('ungueltigeUmkreise')]
    public function testUmkreisMussGroesserNullSein(?int $umkreis): void
    {
        $angaben = self::gueltig();
        $angaben->umkreisKm = $umkreis;

        self::assertSame(['umkreisKm' => 'Gib einen Umkreis größer als 0 km an oder wähle „nur remote“.'], $this->fehler($angaben));
    }

    #[DataProvider('ungueltigeUmkreise')]
    public function testUmkreisIstAuchBeiRemoteOderHybridPflicht(?int $umkreis): void
    {
        $angaben = self::gueltig();
        $angaben->remoteModus = RemoteModus::RemoteOderHybrid;
        $angaben->umkreisKm = $umkreis;

        self::assertSame(['umkreisKm' => 'Gib einen Umkreis größer als 0 km an oder wähle „nur remote“.'], $this->fehler($angaben));
    }

    public function testMindestgehaltDarfNichtNegativSein(): void
    {
        $angaben = self::gueltig();
        $angaben->mindestgehalt = -1;

        self::assertSame(['mindestgehalt' => 'Das Mindestgehalt darf nicht negativ sein.'], $this->fehler($angaben));
    }

    public function testMindestgehaltNullUndLeerSindErlaubt(): void
    {
        $null = self::gueltig();
        $null->mindestgehalt = 0;
        self::assertSame([], $this->fehler($null));

        $leer = self::gueltig();
        $leer->mindestgehalt = null;
        self::assertSame([], $this->fehler($leer));
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function beliebigeUmkreise(): iterable
    {
        yield 'leer' => [null];
        yield 'null km' => [0];
        yield 'eingegeben' => [30];
    }

    #[DataProvider('beliebigeUmkreise')]
    public function testBeiNurRemoteSpieltDerUmkreisKeineRolle(?int $umkreis): void
    {
        $angaben = self::gueltig();
        $angaben->remoteModus = RemoteModus::NurRemote;
        $angaben->umkreisKm = $umkreis;

        self::assertSame([], $this->fehler($angaben));
        self::assertNull($angaben->umkreisZumSpeichern(), 'Bei „nur remote“ gibt es keinen Umkreis.');
    }

    public function testUmkreisZumSpeichernOhneNurRemote(): void
    {
        self::assertSame(30, self::gueltig()->umkreisZumSpeichern());
    }

    private static function gueltig(): SuchprofilAngaben
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Symfony im Oberland';
        $angaben->keywords = ['Symfony', 'PHP Entwickler'];
        $angaben->umkreisKm = 30;
        $angaben->remoteModus = RemoteModus::Egal;
        $angaben->mindestgehalt = 50000;

        return $angaben;
    }

    /**
     * @return array<string, string> Pfad => erste Meldung
     */
    private function fehler(SuchprofilAngaben $angaben): array
    {
        $fehler = [];
        foreach (self::getContainer()->get(ValidatorInterface::class)->validate($angaben) as $verstoss) {
            $fehler[$verstoss->getPropertyPath()] ??= (string) $verstoss->getMessage();
        }

        return $fehler;
    }
}

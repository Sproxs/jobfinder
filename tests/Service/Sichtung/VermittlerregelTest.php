<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Stelle;
use App\Entity\Stellenansicht;
use App\Service\Sichtung\Vermittlerregel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class VermittlerregelTest extends TestCase
{
    public function testDieDateiEnthaeltDieStartlisteAusDemKonzept(): void
    {
        self::assertSame(
            [
                'im Auftrag unseres Kunden',
                'für unseren Kunden',
                'Personaldienstleister',
                'Personaldienstleistung',
                'Arbeitnehmerüberlassung',
                'ANÜ',
                'Zeitarbeit',
                'Personalvermittlung',
                'Direktvermittlung',
            ],
            self::textmusterAusDerDatei(),
        );
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function texte(): iterable
    {
        yield 'ANÜ als eigenes Wort' => ['Einsatz im Rahmen der ANÜ bei einem Kunden', 'ANÜ'];
        yield 'ANÜ trifft nicht mitten im Wort' => ['Du erstellst die Planübersicht für das Team.', null];
        yield 'ohne Groß/klein' => ['Einsatz in anü', 'ANÜ'];
        yield 'Wort darf weitergehen' => ['Wir sind eine Zeitarbeitsfirma aus Augsburg.', 'Zeitarbeit'];
        yield 'nach Bindestrich' => ['Unser Zeitarbeit-Team sucht dich', 'Zeitarbeit'];
        yield 'nach Satzzeichen' => ['(Zeitarbeit) Lagerhelfer', 'Zeitarbeit'];
        yield 'mitten im Wort trifft nicht' => ['Keine Teilzeitarbeit möglich.', null];
        yield 'Phrase' => ['Im Auftrag unseres Kunden suchen wir dich.', 'im Auftrag unseres Kunden'];
        yield 'Phrase über Zeilenumbruch' => ["Im Auftrag\nunseres  Kunden suchen wir", 'im Auftrag unseres Kunden'];
        yield 'Phrase nur teilweise' => ['Im Auftrag unserer Geschäftsführung suchen wir', null];
        yield 'Mehrzahl' => ['XY Personaldienstleistungen GmbH', 'Personaldienstleistung'];
        yield 'kein Muster' => ['Wir sind ein mittelständisches Softwarehaus.', null];
    }

    #[DataProvider('texte')]
    public function testTextmusterTrifftAmWortanfang(string $text, ?string $erwartet): void
    {
        self::assertSame($erwartet, self::regel()->treffendesTextmuster($text));
    }

    public function testLeereMusterTreffenNie(): void
    {
        self::assertNull((new Vermittlerregel(['', '   ']))->treffendesTextmuster('Irgendein Text'));
    }

    public function testGekennzeichneteVermittlerstelleScheitert(): void
    {
        self::assertSame('Vermittlerstelle (laut Quelle)', self::regel()->grund(self::stelle(true)));
    }

    public function testKeineVermittlerstelleOhneTextmusterBesteht(): void
    {
        self::assertNull(self::regel()->grund(self::stelle(false)));
    }

    public function testUnbekanntOhneTextmusterBesteht(): void
    {
        self::assertNull(self::regel()->grund(self::stelle(null)));
    }

    public function testUnbekanntMitTextmusterInDerBeschreibungScheitert(): void
    {
        self::assertSame(
            'Vermittlerstelle (Textmuster „im Auftrag unseres Kunden“)',
            self::regel()->grund(self::stelle(null, beschreibung: 'Im Auftrag unseres Kunden suchen wir einen PHP-Entwickler.')),
        );
    }

    public function testKeineVermittlerstelleLautQuelleMitTextmusterScheitert(): void
    {
        self::assertSame(
            'Vermittlerstelle (Textmuster „Zeitarbeit“)',
            self::regel()->grund(self::stelle(false, beschreibung: 'Wir sind eine Zeitarbeitsfirma.')),
        );
    }

    public function testTextmusterInDerFirmaScheitert(): void
    {
        self::assertSame(
            'Vermittlerstelle (Textmuster „Personaldienstleistung“)',
            self::regel()->grund(self::stelle(null, firma: 'XY Personaldienstleistungen GmbH')),
        );
    }

    public function testTextmusterImTitelZaehltNicht(): void
    {
        $stelle = new Stelle('Beispiel GmbH', 'Disponent Zeitarbeit', new \DateTimeImmutable('2026-11-28 10:00:00'));

        self::assertNull(self::regel()->grund($stelle->fuerAlle()));
    }

    public function testGekennzeichneteVermittlerstelleNenntDieQuelleAuchWennEinTextmusterTrifft(): void
    {
        self::assertSame(
            'Vermittlerstelle (laut Quelle)',
            self::regel()->grund(self::stelle(true, beschreibung: 'Wir sind eine Zeitarbeitsfirma.')),
        );
    }

    private static function regel(): Vermittlerregel
    {
        return new Vermittlerregel(self::textmusterAusDerDatei());
    }

    /**
     * @return list<string>
     */
    private static function textmusterAusDerDatei(): array
    {
        /** @var array{parameters: array{vermittler_textmuster: list<string>}} $datei */
        $datei = Yaml::parseFile(\dirname(__DIR__, 3).'/config/vermittler_textmuster.yaml');

        return $datei['parameters']['vermittler_textmuster'];
    }

    private static function stelle(?bool $istVermittlerstelle, string $firma = 'Beispiel GmbH', ?string $beschreibung = null): Stellenansicht
    {
        $stelle = new Stelle($firma, 'PHP-Entwickler', new \DateTimeImmutable('2026-11-28 10:00:00'));
        $stelle->setIstVermittlerstelle($istVermittlerstelle);
        $stelle->setBeschreibung($beschreibung);

        return $stelle->fuerAlle();
    }
}

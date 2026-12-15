<?php

declare(strict_types=1);

namespace App\Tests\Service\Ansprechpartner;

use App\Service\Ansprechpartner\Ansprechpartnereintrag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Links eines Ansprechpartners (#213): Mail als `mailto:`, Telefon als `tel:` nur mit Ziffern und führendem Plus.
 */
final class AnsprechpartnereintragTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function telefonnummern(): iterable
    {
        yield 'international mit Klammern und Strichen' => ['+49 (821) 123-45 67', 'tel:+498211234567'];
        yield 'national mit Schrägstrich' => ['0821 / 12 34 56', 'tel:0821123456'];
        yield 'mit Punkten' => ['0821.123.456', 'tel:0821123456'];
        yield 'mit 00 statt Plus bleibt' => ['0049 821 1', 'tel:00498211'];
    }

    #[DataProvider('telefonnummern')]
    public function testTelefonAlsTelLinkNurMitZiffernUndPlus(string $telefon, string $link): void
    {
        self::assertSame($link, self::eintrag(telefon: $telefon)->telefonLink());
    }

    public function testOhneTelefonOderMailKeinLink(): void
    {
        $eintrag = self::eintrag();

        self::assertNull($eintrag->telefonLink());
        self::assertNull($eintrag->emailLink());
    }

    public function testMailAlsMailtoLink(): void
    {
        self::assertSame('mailto:erika.muster@example.org', self::eintrag(email: 'erika.muster@example.org')->emailLink());
    }

    public function testNichtEntschluesselbarOhneAngaben(): void
    {
        $eintrag = new Ansprechpartnereintrag(7, null, null, null, null);

        self::assertFalse($eintrag->istEntschluesselbar());
        self::assertNull($eintrag->telefonLink());
        self::assertNull($eintrag->emailLink());
    }

    private static function eintrag(?string $email = null, ?string $telefon = null): Ansprechpartnereintrag
    {
        return new Ansprechpartnereintrag(1, 'Erika Muster', null, $email, $telefon);
    }
}

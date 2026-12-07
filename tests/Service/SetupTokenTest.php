<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\SetupToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SetupTokenTest extends TestCase
{
    public function testRichtigesTokenPasst(): void
    {
        $token = new SetupToken('geheimes-setup-token');

        self::assertTrue($token->istGesetzt());
        self::assertTrue($token->passt('geheimes-setup-token'));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function falscheEingaben(): iterable
    {
        yield 'leer' => [''];
        yield 'fehlt' => [null];
        yield 'anderes Token' => ['falsches-setup-token'];
        yield 'nur der Anfang' => ['geheimes'];
        yield 'zu lang' => ['geheimes-setup-token-und-mehr'];
        yield 'andere Groß-/Kleinschreibung' => ['Geheimes-Setup-Token'];
    }

    #[DataProvider('falscheEingaben')]
    public function testFalschesTokenPasstNicht(?string $eingabe): void
    {
        self::assertFalse((new SetupToken('geheimes-setup-token'))->passt($eingabe));
    }

    public function testLeerzeichenAmRandZaehlenNicht(): void
    {
        $token = new SetupToken("  geheimes-setup-token\n");

        self::assertTrue($token->passt(' geheimes-setup-token '));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function nichtGesetzt(): iterable
    {
        yield 'Variable fehlt' => [null];
        yield 'Variable leer' => [''];
        yield 'nur Leerzeichen' => ['   '];
    }

    #[DataProvider('nichtGesetzt')]
    public function testOhneKonfigurationIstKeinTokenGesetztUndNichtsPasst(?string $konfiguriert): void
    {
        $token = new SetupToken($konfiguriert);

        self::assertFalse($token->istGesetzt());
        self::assertFalse($token->passt(''));
        self::assertFalse($token->passt('irgendwas'));
    }
}

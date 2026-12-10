<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verschlüsseln des API-Keys mit sodium_crypto_secretbox und LLM_KEY_SCHLUESSEL (ADR 0006, K1, Q6).
 */
final class ApiKeyVerschluesselungTest extends TestCase
{
    private const string KEY = 'sk-ant-api03-testkey-0123456789abcdefghijklmnopqrstuvwxyz';

    private static function serverSchluessel(string $zeichen = 'a'): string
    {
        return base64_encode(str_repeat($zeichen, \SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    public function testRundweg(): void
    {
        $verschluesselung = new ApiKeyVerschluesselung(self::serverSchluessel());

        $verschluesselt = $verschluesselung->verschluesseln(self::KEY);

        self::assertStringNotContainsString(self::KEY, $verschluesselt);
        self::assertStringNotContainsString('sk-ant', $verschluesselt);
        self::assertSame(self::KEY, $verschluesselung->entschluesseln($verschluesselt));
    }

    public function testJedesSpeichernHatEineNeueNonce(): void
    {
        $verschluesselung = new ApiKeyVerschluesselung(self::serverSchluessel());

        $erstes = $verschluesselung->verschluesseln(self::KEY);
        $zweites = $verschluesselung->verschluesseln(self::KEY);

        self::assertNotSame($erstes, $zweites);
        $nonce = static fn (string $wert): string => substr((string) base64_decode($wert, true), 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        self::assertNotSame($nonce($erstes), $nonce($zweites));
        self::assertSame(self::KEY, $verschluesselung->entschluesseln($zweites));
    }

    public function testFalscherServerSchluesselErgibtEinenEigenenFehler(): void
    {
        $verschluesselt = (new ApiKeyVerschluesselung(self::serverSchluessel('a')))->verschluesseln(self::KEY);

        $this->expectException(ApiKeyNichtEntschluesselbar::class);
        (new ApiKeyVerschluesselung(self::serverSchluessel('b')))->entschluesseln($verschluesselt);
    }

    /**
     * @return iterable<string, array{\Closure(string): string}>
     */
    public static function verfaelschungen(): iterable
    {
        yield 'ein Byte geändert' => [static function (string $wert): string {
            $roh = (string) base64_decode($wert, true);
            $roh[30] = \chr(\ord($roh[30]) ^ 1);

            return base64_encode($roh);
        }];
        yield 'gekürzt' => [static fn (string $wert): string => base64_encode(substr((string) base64_decode($wert, true), 0, 20))];
        yield 'kein base64' => [static fn (string $wert): string => '###'.$wert];
        yield 'leer' => [static fn (string $wert): string => ''];
        yield 'Klartext' => [static fn (string $wert): string => self::KEY];
    }

    /**
     * @param \Closure(string): string $verfaelschen
     */
    #[DataProvider('verfaelschungen')]
    public function testVerfaelschterWertErgibtEinenEigenenFehlerStattKlartext(\Closure $verfaelschen): void
    {
        $verschluesselung = new ApiKeyVerschluesselung(self::serverSchluessel());
        $verfaelscht = $verfaelschen($verschluesselung->verschluesseln(self::KEY));

        try {
            $verschluesselung->entschluesseln($verfaelscht);
            self::fail('ApiKeyNichtEntschluesselbar erwartet');
        } catch (ApiKeyNichtEntschluesselbar $fehler) {
            self::assertStringNotContainsString(self::KEY, $fehler->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fehlendeServerSchluessel(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Leerzeichen' => ['   '];
        yield 'kein base64' => ['das ist kein base64!'];
        yield 'zu kurz' => [base64_encode(str_repeat('a', 16))];
        yield 'zu lang' => [base64_encode(str_repeat('a', 33))];
    }

    #[DataProvider('fehlendeServerSchluessel')]
    public function testOhneGueltigenServerSchluesselLaesstSichNichtsVerschluesseln(string $serverSchluessel): void
    {
        $verschluesselung = new ApiKeyVerschluesselung($serverSchluessel);

        self::assertFalse($verschluesselung->istEingerichtet());
        $this->expectException(ServerSchluesselFehlt::class);
        $verschluesselung->verschluesseln(self::KEY);
    }

    public function testOhneServerSchluesselLaesstSichNichtsEntschluesseln(): void
    {
        $verschluesselt = (new ApiKeyVerschluesselung(self::serverSchluessel()))->verschluesseln(self::KEY);

        $this->expectException(ApiKeyNichtEntschluesselbar::class);
        (new ApiKeyVerschluesselung(''))->entschluesseln($verschluesselt);
    }

    public function testMitGueltigemServerSchluesselIstEingerichtet(): void
    {
        self::assertTrue((new ApiKeyVerschluesselung(self::serverSchluessel()))->istEingerichtet());
        self::assertTrue((new ApiKeyVerschluesselung(' '.self::serverSchluessel()."\n"))->istEingerichtet(), 'Leerraum aus .env.local stört nicht');
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Kandidatenprofil;

use App\Service\Kandidatenprofil\KandidatenprofilNichtEntschluesselbar;
use App\Service\Kandidatenprofil\KandidatenprofilVerschluesselung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ServerSchluesselFehlt;
use PHPUnit\Framework\TestCase;

/**
 * Verschlüsseln von Lebenslauf und Prioritäten (#152): Verfahren und Schlüssel wie beim API-Key (ADR 0006, K1).
 */
final class KandidatenprofilVerschluesselungTest extends TestCase
{
    private const string LEBENSLAUF = "Erika Musterfrau\nFachinformatikerin, PHP und Symfony seit 2019";

    private static function serverSchluessel(string $zeichen = 'a'): string
    {
        return base64_encode(str_repeat($zeichen, \SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    private static function verschluesselung(string $serverSchluessel): KandidatenprofilVerschluesselung
    {
        return new KandidatenprofilVerschluesselung(new ApiKeyVerschluesselung($serverSchluessel));
    }

    public function testRundweg(): void
    {
        $verschluesselung = self::verschluesselung(self::serverSchluessel());

        $gespeichert = $verschluesselung->verschluesseln(self::LEBENSLAUF);

        self::assertStringStartsWith('verschluesselt:v1:', $gespeichert);
        self::assertTrue(KandidatenprofilVerschluesselung::istVerschluesselt($gespeichert));
        self::assertStringNotContainsString('Musterfrau', $gespeichert);
        self::assertStringNotContainsString('Symfony', $gespeichert);
        self::assertSame(self::LEBENSLAUF, $verschluesselung->entschluesseln($gespeichert));
    }

    public function testVerfahrenUndSchluesselSindDieDesApiKeys(): void
    {
        $apiKey = new ApiKeyVerschluesselung(self::serverSchluessel());
        $gespeichert = (new KandidatenprofilVerschluesselung($apiKey))->verschluesseln(self::LEBENSLAUF);

        // Ohne das Präfix ist es genau der Wert, den die Verschlüsselung des API-Keys liest: secretbox mit
        // LLM_KEY_SCHLUESSEL, base64(Nonce ‖ Geheimtext)
        $ohnePraefix = substr($gespeichert, \strlen(KandidatenprofilVerschluesselung::PRAEFIX));
        self::assertSame(self::LEBENSLAUF, $apiKey->entschluesseln($ohnePraefix));

        $roh = base64_decode($ohnePraefix, true);
        self::assertIsString($roh);
        self::assertSame(self::LEBENSLAUF, sodium_crypto_secretbox_open(
            substr($roh, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($roh, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            str_repeat('a', \SODIUM_CRYPTO_SECRETBOX_KEYBYTES),
        ));
    }

    public function testJedesVerschluesselnHatEineNeueNonce(): void
    {
        $verschluesselung = self::verschluesselung(self::serverSchluessel());

        self::assertNotSame($verschluesselung->verschluesseln(self::LEBENSLAUF), $verschluesselung->verschluesseln(self::LEBENSLAUF));
    }

    public function testAuchEinLeererWertWirdVerschluesselt(): void
    {
        $verschluesselung = self::verschluesselung(self::serverSchluessel());

        $gespeichert = $verschluesselung->verschluesseln('');

        self::assertStringStartsWith('verschluesselt:v1:', $gespeichert);
        self::assertSame('', $verschluesselung->entschluesseln($gespeichert));
    }

    public function testAltbestandOhnePraefixWirdUnveraendertGelesen(): void
    {
        self::assertFalse(KandidatenprofilVerschluesselung::istVerschluesselt(self::LEBENSLAUF));
        self::assertSame(self::LEBENSLAUF, self::verschluesselung(self::serverSchluessel())->entschluesseln(self::LEBENSLAUF));
        self::assertSame(self::LEBENSLAUF, self::verschluesselung('')->entschluesseln(self::LEBENSLAUF), 'auch ohne Server-Schlüssel');
        self::assertSame('', self::verschluesselung('')->entschluesseln(''));
    }

    public function testFalscherSchluesselErgibtEinenFehlerUndNieKlartext(): void
    {
        $gespeichert = self::verschluesselung(self::serverSchluessel('a'))->verschluesseln(self::LEBENSLAUF);

        try {
            self::verschluesselung(self::serverSchluessel('b'))->entschluesseln($gespeichert);
            self::fail('Mit dem falschen Schlüssel darf nichts herauskommen.');
        } catch (KandidatenprofilNichtEntschluesselbar $e) {
            self::assertStringNotContainsString('Musterfrau', $e->getMessage());
        }
    }

    public function testOhneSchluesselLaesstSichVerschluesseltesNichtLesen(): void
    {
        $gespeichert = self::verschluesselung(self::serverSchluessel())->verschluesseln(self::LEBENSLAUF);

        $this->expectException(KandidatenprofilNichtEntschluesselbar::class);

        self::verschluesselung('')->entschluesseln($gespeichert);
    }

    public function testVerfaelschterWertErgibtEinenFehler(): void
    {
        $this->expectException(KandidatenprofilNichtEntschluesselbar::class);

        self::verschluesselung(self::serverSchluessel())->entschluesseln('verschluesselt:v1:kein-geheimtext');
    }

    public function testOhneSchluesselWirdNichtVerschluesselt(): void
    {
        $verschluesselung = self::verschluesselung('');

        self::assertFalse($verschluesselung->istEingerichtet());
        $this->expectException(ServerSchluesselFehlt::class);

        $verschluesselung->verschluesseln(self::LEBENSLAUF);
    }
}

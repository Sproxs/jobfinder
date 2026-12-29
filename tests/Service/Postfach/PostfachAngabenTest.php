<?php

declare(strict_types=1);

namespace App\Tests\Service\Postfach;

use App\Service\Postfach\PostfachAngaben;
use App\Service\Postfach\PostfachNichtGespeichert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Angaben zum eigenen Postfach (#301): Adresse, Servername (keine IP) und nur die verschlüsselten Ports 465 und 587.
 */
final class PostfachAngabenTest extends TestCase
{
    public function testGmailMitPort465SprichtTlsVonAnfangAn(): void
    {
        $angaben = PostfachAngaben::aus(' anna@gmail.com ', ' SMTP.Gmail.com. ', '465');

        self::assertSame('anna@gmail.com', $angaben->adresse);
        self::assertSame('smtp.gmail.com', $angaben->server);
        self::assertSame(465, $angaben->port);
        self::assertTrue($angaben->tlsVonAnfangAn());
    }

    public function testPort587VerlangtStarttls(): void
    {
        $angaben = PostfachAngaben::aus('anna@example.org', 'mail.example.org', '587');

        self::assertSame(587, $angaben->port);
        self::assertFalse($angaben->tlsVonAnfangAn());
    }

    public function testUmlautDomainsWerdenZuPunycode(): void
    {
        self::assertSame('smtp.xn--mller-kva.de', PostfachAngaben::aus('anna@example.org', 'smtp.müller.de', '465')->server);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unverschluesseltePorts(): iterable
    {
        yield 'SMTP ohne Verschlüsselung' => ['25'];
        yield 'anderer Port' => ['2525'];
        yield 'leer' => [''];
        yield 'keine Zahl' => ['465a'];
    }

    #[DataProvider('unverschluesseltePorts')]
    public function testNurDiePortsFuerVerschluesseltenVersand(string $port): void
    {
        $this->expectException(PostfachNichtGespeichert::class);
        $this->expectExceptionMessage('Der Port ist 465');

        PostfachAngaben::aus('anna@example.org', 'smtp.example.org', $port);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ungueltigeServer(): iterable
    {
        yield 'IPv4-Adresse' => ['192.0.2.10'];
        yield 'IPv6-Adresse' => ['2001:db8::1'];
        yield 'IPv6 in Klammern' => ['[::1]'];
        yield 'ohne Punkt' => ['localhost'];
        yield 'mit Port' => ['smtp.example.org:465'];
        yield 'mit Schema' => ['smtps://smtp.example.org'];
        yield 'leer' => [''];
        yield 'Leerzeichen' => ['smtp example.org'];
    }

    #[DataProvider('ungueltigeServer')]
    public function testDerServerIstEinNameUndKeineIpAdresse(string $server): void
    {
        $this->expectException(PostfachNichtGespeichert::class);
        $this->expectExceptionMessage('keine IP-Adresse');

        PostfachAngaben::aus('anna@example.org', $server, '465');
    }

    public function testDieAdresseMussEineMailadresseSein(): void
    {
        $this->expectException(PostfachNichtGespeichert::class);
        $this->expectExceptionMessage('gültige E-Mail-Adresse');

        PostfachAngaben::aus('anna-at-example.org', 'smtp.example.org', '465');
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Konto;

use App\Service\Konto\MailerDsnMailversand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ob der Mailversand eingerichtet ist, liest sich an `MAILER_DSN` ab (#139, Entscheidung des PO vom 12.12.2026):
 * Der Platzhalter `null://null` aus `.env` verschickt nichts.
 */
final class MailerDsnMailversandTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function dsns(): iterable
    {
        yield 'Platzhalter aus .env' => ['null://null', false];
        yield 'null-Transport, groß geschrieben' => ['NULL://null', false];
        yield 'null-Transport mit Leerzeichen' => ['  null://default ', false];
        yield 'leer' => ['', false];
        yield 'nur Leerzeichen' => ['   ', false];
        yield 'Gmail' => ['smtp://adresse%40gmail.com:app-passwort@smtp.gmail.com:587', true];
        yield 'Mail-Catcher' => ['smtp://mailpit:1025', true];
        yield 'Ausfallsicherung' => ['failover(smtp://a:25 smtp://b:25)', true];
    }

    #[DataProvider('dsns')]
    public function testEingerichtetIstJederTransportAusserDemNullTransport(string $dsn, bool $eingerichtet): void
    {
        self::assertSame($eingerichtet, (new MailerDsnMailversand($dsn))->istEingerichtet());
    }
}

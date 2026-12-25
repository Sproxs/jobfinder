<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Service\AlertMail\Empfaenger;
use PHPUnit\Framework\TestCase;

/**
 * Zuordnen über die Empfängeradresse (#248, #250): Nur `X-Original-To` zählt, denn nach einer Weiterleitung aus Gmail
 * nennen `To` und `Delivered-To` die Alert-Adresse nicht.
 */
final class EmpfaengerTest extends TestCase
{
    public function testLiestDieAdresseAusXOriginalTo(): void
    {
        $kopf = "Delivered-To: postfach@alert.example.org\r\nX-Original-To: abcdefghijkmnpqr@alert.example.org\r\nTo: anna@gmail.example\r\nSubject: Test";

        self::assertSame(['abcdefghijkmnpqr@alert.example.org'], Empfaenger::ausKopf($kopf));
    }

    public function testToUndDeliveredToZaehlenNicht(): void
    {
        $kopf = "Delivered-To: abcdefghijkmnpqr@alert.example.org\r\nTo: abcdefghijkmnpqr@alert.example.org\r\nX-Forwarded-To: abcdefghijkmnpqr@alert.example.org";

        self::assertSame([], Empfaenger::ausKopf($kopf));
    }

    public function testKleinschreibungKlammernNamenUndMehrereZeilen(): void
    {
        $kopf = "x-original-to: \"Alert\" <ABCDefghijkmnpqr@Alert.Example.org>\nX-Original-To: zweite@alert.example.org, abcdefghijkmnpqr@alert.example.org\nSubject: x";

        self::assertSame(['abcdefghijkmnpqr@alert.example.org', 'zweite@alert.example.org'], Empfaenger::ausKopf($kopf));
    }

    public function testGefalteteZeile(): void
    {
        $kopf = "X-Original-To:\r\n abcdefghijkmnpqr@alert.example.org\r\nSubject: x";

        self::assertSame(['abcdefghijkmnpqr@alert.example.org'], Empfaenger::ausKopf($kopf));
    }

    public function testUngueltigeWerteFallenWeg(): void
    {
        self::assertSame([], Empfaenger::ausKopf("X-Original-To: kein-at-zeichen\r\nX-Original-To:\r\nX-Original-To-Mehr: a@b.c"));
    }
}

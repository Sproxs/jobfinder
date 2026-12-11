<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\SessionLebensdauer;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;

/**
 * Entscheidung des PO vom 11.12.2026 (#141): 14 Tage gelten erst nach erfolgreicher Anmeldung. Sitzungen ohne
 * Anmeldung, auch nach einem gescheiterten Anmeldeversuch, leben höchstens 24 Minuten.
 */
final class SessionLebensdauerTest extends TestCase
{
    private const int VIERZEHN_TAGE = 14 * 24 * 3600;
    private const int VIERUNDZWANZIG_MINUTEN = 24 * 60;

    /** @var array<mixed>|null */
    private ?array $sessionVorher = null;

    #[Before]
    protected function sessionMerken(): void
    {
        $this->sessionVorher = $_SESSION ?? null;
    }

    #[After]
    protected function sessionZuruecksetzen(): void
    {
        if (null === $this->sessionVorher) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->sessionVorher;
        }
    }

    public function testNachDerAnmeldungVierzehnTage(): void
    {
        $_SESSION = ['_sf2_attributes' => ['_security_main' => 'O:…Token…'], '_sf2_meta' => ['u' => 1]];

        self::assertSame(self::VIERZEHN_TAGE, $this->lebensdauer()());
    }

    public function testOhneAnmeldungVierundzwanzigMinuten(): void
    {
        // Weiterleitung zur Anmeldung: nur das Ziel liegt in der Session
        $_SESSION = ['_sf2_attributes' => ['_security.main.target_path' => 'https://example.org/'], '_sf2_meta' => ['u' => 1]];

        self::assertSame(self::VIERUNDZWANZIG_MINUTEN, $this->lebensdauer()());
    }

    public function testNachEinemGescheitertenAnmeldeversuchVierundzwanzigMinuten(): void
    {
        $_SESSION = ['_sf2_attributes' => [
            '_security.last_username' => 'fremd@example.org',
            '_security.last_error' => 'O:…BadCredentialsException…',
        ]];

        self::assertSame(self::VIERUNDZWANZIG_MINUTEN, $this->lebensdauer()());
    }

    /**
     * Ein Benutzername, der wie der Schlüssel des Tokens aussieht, ist keine Anmeldung.
     */
    public function testEinBenutzernameMitDemSchluesselDesTokensIstKeineAnmeldung(): void
    {
        $_SESSION = ['_sf2_attributes' => ['_security.last_username' => '_security_main']];

        self::assertSame(self::VIERUNDZWANZIG_MINUTEN, $this->lebensdauer()());
    }

    public function testOhneSessionVierundzwanzigMinuten(): void
    {
        unset($_SESSION);

        self::assertSame(self::VIERUNDZWANZIG_MINUTEN, $this->lebensdauer()());
    }

    private function lebensdauer(): SessionLebensdauer
    {
        return new SessionLebensdauer(self::VIERZEHN_TAGE, self::VIERUNDZWANZIG_MINUTEN);
    }
}

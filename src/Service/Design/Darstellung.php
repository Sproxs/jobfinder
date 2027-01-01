<?php

declare(strict_types=1);

namespace App\Service\Design;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Darstellung im neuen Design (#346, `docs/design/regeln.md` § 2): hell oder dunkel wie das Gerät, oder fest. Die
 * Wahl gilt je Gerät und steht in einem Cookie ohne Angaben zum Konto; ohne Cookie folgt die Seite dem Gerät.
 */
enum Darstellung: string
{
    case Geraet = 'geraet';
    case Hell = 'hell';
    case Dunkel = 'dunkel';

    public const string COOKIE = 'jobfinder_darstellung';

    public static function aus(Request $request): self
    {
        $wert = $request->cookies->get(self::COOKIE);

        return \is_string($wert) ? self::tryFrom($wert) ?? self::Geraet : self::Geraet;
    }

    public function text(): string
    {
        return match ($this) {
            self::Geraet => 'Wie das Gerät',
            self::Hell => 'Hell',
            self::Dunkel => 'Dunkel',
        };
    }

    public function speichern(Request $request, Response $response): void
    {
        if (self::Geraet === $this) {
            $response->headers->clearCookie(self::COOKIE, '/', null, $request->isSecure(), true, Cookie::SAMESITE_LAX);

            return;
        }

        $response->headers->setCookie(Cookie::create(
            self::COOKIE,
            $this->value,
            new \DateTimeImmutable('+1 year'),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Design;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Schalter „Neues Design ansehen“ (#346, Entscheidung E6 des PO): Bis zum Umschalten (#361) sehen nur Admins das neue
 * Design, und nur auf dem Gerät, auf dem sie es in den Einstellungen eingeschaltet haben.
 *
 * Der Schalter ist ein Cookie, damit er auch auf der Anmeldung und den öffentlichen Seiten wirkt. Es trägt keine
 * Angaben zum Konto, nur einen festen Wert mit HMAC über `APP_SECRET`; ein Cookie von Hand ist deshalb ungültig. Ist
 * jemand angemeldet, gilt das neue Design außerdem nur für Admins: Meldet sich auf dem Gerät ein normales Konto an,
 * sieht es das alte Design, auch mit gültigem Cookie.
 */
final readonly class NeuesDesign
{
    public const string COOKIE = 'jobfinder_neues_design';

    private const string WERT = 'an';

    public function __construct(
        private RequestStack $requestStack,
        private Security $security,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * Ob die laufende Anfrage im neuen Design erscheint.
     */
    public function istAktiv(): bool
    {
        $request = $this->requestStack->getMainRequest();
        if (null === $request || !$this->istEingeschaltet($request)) {
            return false;
        }

        return null === $this->security->getUser() || $this->security->isGranted('ROLE_ADMIN');
    }

    /**
     * Ob auf diesem Gerät ein gültiges Cookie liegt, gleich wer angemeldet ist.
     */
    public function istEingeschaltet(Request $request): bool
    {
        $cookie = $request->cookies->get(self::COOKIE);

        return \is_string($cookie) && hash_equals($this->cookieWert(), $cookie);
    }

    public function einschalten(Request $request, Response $response): void
    {
        $response->headers->setCookie(Cookie::create(
            self::COOKIE,
            $this->cookieWert(),
            new \DateTimeImmutable('+1 year'),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));
    }

    public function ausschalten(Request $request, Response $response): void
    {
        $response->headers->clearCookie(self::COOKIE, '/', null, $request->isSecure(), true, Cookie::SAMESITE_LAX);
    }

    private function cookieWert(): string
    {
        return self::WERT.'.'.hash_hmac('sha256', 'neues-design:'.self::WERT, $this->secret);
    }
}

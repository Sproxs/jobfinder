<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Verantwortlicher für die Datenschutzerklärung (/datenschutz, Konzept § 4.1 und § 4.10).
 *
 * Name, Anschrift und E-Mail stehen nur in der Server-Konfiguration (`DATENSCHUTZ_NAME`,
 * `DATENSCHUTZ_ANSCHRIFT`, `DATENSCHUTZ_EMAIL` in `.env.local`), weil das Repo öffentlich ist.
 * Ein fehlender oder leerer Wert ist `null`; die Seite zeigt dann „noch nicht hinterlegt“.
 */
final readonly class Datenschutzkontakt
{
    public ?string $name;
    public ?string $anschrift;
    public ?string $email;

    public function __construct(
        #[Autowire(env: 'default::DATENSCHUTZ_NAME')]
        ?string $name,
        #[Autowire(env: 'default::DATENSCHUTZ_ANSCHRIFT')]
        ?string $anschrift,
        #[Autowire(env: 'default::DATENSCHUTZ_EMAIL')]
        ?string $email,
    ) {
        $this->name = self::bereinigen($name);
        $this->anschrift = self::bereinigen($anschrift);
        $this->email = self::bereinigen($email);
    }

    private static function bereinigen(?string $wert): ?string
    {
        $wert = trim($wert ?? '');

        return '' === $wert ? null : $wert;
    }
}

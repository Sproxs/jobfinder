<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Zugang zum Postfach für alle Alert-Adressen (Konzept § 4.3, #248, #250) aus `.env.local`: IMAP-Server, Anmeldung und
 * die Domain der Alert-Adressen. Fehlt einer der Werte, ist die Funktion aus: Die Einstellungen zeigen keine
 * Alert-Adresse, und das Postfach wird nicht gelesen.
 */
final readonly class AlertPostfachZugang
{
    public string $host;
    public string $benutzer;
    public string $domain;

    public function __construct(
        #[Autowire(env: 'ALERT_POSTFACH_HOST')]
        string $host,
        #[Autowire(env: 'int:ALERT_POSTFACH_PORT')]
        public int $port,
        #[Autowire(env: 'ALERT_POSTFACH_BENUTZER')]
        string $benutzer,
        #[Autowire(env: 'ALERT_POSTFACH_PASSWORT')]
        #[\SensitiveParameter]
        public string $passwort,
        #[Autowire(env: 'ALERT_DOMAIN')]
        string $domain,
    ) {
        $this->host = trim($host);
        $this->benutzer = trim($benutzer);
        $this->domain = mb_strtolower(trim($domain));
    }

    public function istEingerichtet(): bool
    {
        return '' !== $this->host && '' !== $this->benutzer && '' !== $this->passwort && '' !== $this->domain && $this->port > 0;
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'domain' => $this->domain];
    }
}

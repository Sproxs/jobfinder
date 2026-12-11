<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lebensdauer einer Session in der Tabelle `sessions` (#141, Konzept § 4.10, Entscheidung des PO vom 11.12.2026):
 * 14 Tage ohne Anfrage gelten erst nach erfolgreicher Anmeldung. Sitzungen ohne Anmeldung, auch nach einem
 * gescheiterten Anmeldeversuch (Weiterleitungsziel, letzter Benutzername), laufen nach 24 Minuten ab.
 *
 * Der PdoSessionHandler ruft das als `ttl` bei jedem Schreiben auf (write und updateTimestamp), ohne Argumente.
 * PHP schreibt dabei genau den Inhalt von `$_SESSION`; angemeldet ist die Session, wenn darin das Token der
 * Firewall `main` steht (so legt es der ContextListener von Symfony ab).
 */
final readonly class SessionLebensdauer
{
    /** Speicherschlüssel der Attribute im Session-Speicher von Symfony (AttributeBag) */
    private const string ATTRIBUTE = '_sf2_attributes';

    /** Schlüssel des Tokens der Firewall `main` (config/packages/security.yaml) */
    private const string TOKEN = '_security_main';

    public function __construct(
        #[Autowire('%jobfinder.session_lebensdauer_angemeldet%')]
        private int $angemeldet,
        #[Autowire('%jobfinder.session_lebensdauer_ohne_anmeldung%')]
        private int $ohneAnmeldung,
    ) {
    }

    /**
     * @return int Sekunden bis zum Ablauf, gerechnet ab jetzt
     */
    public function __invoke(): int
    {
        return self::istAngemeldet() ? $this->angemeldet : $this->ohneAnmeldung;
    }

    private static function istAngemeldet(): bool
    {
        $attribute = $_SESSION[self::ATTRIBUTE] ?? null;

        return \is_array($attribute) && isset($attribute[self::TOKEN]);
    }
}

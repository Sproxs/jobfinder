<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ersetzt die Zugangsdaten von Adzuna (ADZUNA_APP_ID, ADZUNA_APP_KEY) in einem Text durch `***` (#235).
 *
 * Maskiert werden die Werte der Parameter `app_id` und `app_key` in jeder URL und die beiden Werte aus der Umgebung,
 * wo immer sie stehen. Genutzt vom AdzunaZugangMaskierenProcessor (Log) und von der AdzunaMessung (Fehlermeldungen
 * auf der Konsole, denn Symfonys TransportException nennt die volle URL).
 */
final readonly class AdzunaZugangMaskierer
{
    private const string ERSATZ = '***';
    private const string PARAMETER = '/(?<=[?&]app_id=|[?&]app_key=)[^&\s"\'#]+/';

    /** @var list<string> längste zuerst */
    private array $geheimnisse;

    public function __construct(
        #[Autowire(env: 'ADZUNA_APP_ID')]
        string $appId,
        #[Autowire(env: 'ADZUNA_APP_KEY')]
        string $appKey,
    ) {
        $geheimnisse = array_values(array_unique(array_filter([trim($appKey), trim($appId)], static fn (string $w): bool => '' !== $w)));
        usort($geheimnisse, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        $this->geheimnisse = $geheimnisse;
    }

    public function maskieren(string $text): string
    {
        if (str_contains($text, 'app_id=') || str_contains($text, 'app_key=')) {
            $text = preg_replace(self::PARAMETER, self::ERSATZ, $text) ?? self::ERSATZ;
        }

        return [] === $this->geheimnisse ? $text : str_replace($this->geheimnisse, self::ERSATZ, $text);
    }
}

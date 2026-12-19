<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Entfernt die Zugangsdaten von Adzuna (ADZUNA_APP_ID, ADZUNA_APP_KEY) aus jedem Log-Eintrag, in allen Kanälen
 * (#235).
 *
 * Adzuna verlangt beide als Query-Parameter, und der HTTP-Client schreibt jede Anfrage mit voller URL ins Log
 * (Kanal `http_client`). Maskiert werden die Werte der Parameter `app_id` und `app_key` in jeder URL und die beiden
 * Werte aus der Umgebung, wo immer sie stehen; in der Nachricht und in Zeichenketten von Kontext und Extra, nicht in
 * Objekten wie Exceptions (wie beim PingUrlMaskierenProcessor).
 */
#[AsMonologProcessor]
final readonly class AdzunaZugangMaskierenProcessor implements ProcessorInterface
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

    public function __invoke(LogRecord $record): LogRecord
    {
        $message = $this->maskierenText($record->message);
        $context = $this->maskierenArray($record->context);
        $extra = $this->maskierenArray($record->extra);

        if ($message === $record->message && $context === $record->context && $extra === $record->extra) {
            return $record;
        }

        return $record->with(message: $message, context: $context, extra: $extra);
    }

    private function maskierenText(string $text): string
    {
        if (str_contains($text, 'app_id=') || str_contains($text, 'app_key=')) {
            $text = preg_replace(self::PARAMETER, self::ERSATZ, $text) ?? self::ERSATZ;
        }

        return [] === $this->geheimnisse ? $text : str_replace($this->geheimnisse, self::ERSATZ, $text);
    }

    /**
     * @param array<mixed> $werte
     *
     * @return array<mixed>
     */
    private function maskierenArray(array $werte): array
    {
        return array_map(
            fn (mixed $wert): mixed => match (true) {
                \is_string($wert) => $this->maskierenText($wert),
                \is_array($wert) => $this->maskierenArray($wert),
                default => $wert,
            },
            $werte,
        );
    }
}

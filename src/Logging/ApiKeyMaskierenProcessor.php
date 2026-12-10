<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Ersetzt API-Keys in jedem Log-Eintrag, in allen Kanälen, durch `***` (#87, #117, #118): jedes Muster `sk-ant-…`.
 * Die Keys gehören den Jobsuchenden und stehen nicht in der Umgebung (ADR 0006), deshalb gibt es keinen bekannten Key,
 * nur das Muster.
 *
 * Sicherheitsnetz: Ein Key steht nur im Header der Anfragen an die Anthropic-API, und AnthropicLlmAnbieter
 * gibt keine Exceptions des SDK weiter. Maskiert wird in der Nachricht und in Zeichenketten von Kontext und
 * Extra, nicht in Objekten wie Exceptions (wie beim PingUrlMaskierenProcessor).
 */
#[AsMonologProcessor]
final readonly class ApiKeyMaskierenProcessor implements ProcessorInterface
{
    private const string ERSATZ = '***';

    /** Anthropic-Keys beginnen mit `sk-ant-`, danach Buchstaben, Ziffern, `-` und `_` */
    private const string MUSTER = '/sk-ant-[A-Za-z0-9_-]+/';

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
        if (!str_contains($text, 'sk-ant-')) {
            return $text;
        }

        return preg_replace(self::MUSTER, self::ERSATZ, $text) ?? self::ERSATZ;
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

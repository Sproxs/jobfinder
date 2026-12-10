<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ersetzt API-Keys in jedem Log-Eintrag, in allen Kanälen, durch `***` (#87, #117): jedes Muster `sk-ant-…`
 * (die eigenen Keys der Jobsuchenden stehen nicht in der Umgebung, ADR 0006) und dazu den ANTHROPIC_API_KEY
 * aus der Umgebung, auch wenn er anders aussieht.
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

    /** Kürzere Werte sind kein echter Key und würden harmlose Stellen im Log zerschießen */
    private const int MINDESTLAENGE = 16;

    private string $key;

    public function __construct(
        #[Autowire(env: 'ANTHROPIC_API_KEY')]
        #[\SensitiveParameter]
        string $key,
    ) {
        $key = trim($key);
        $this->key = \strlen($key) >= self::MINDESTLAENGE ? $key : '';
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
        if ('' !== $this->key) {
            $text = str_replace($this->key, self::ERSATZ, $text);
        }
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

<?php

declare(strict_types=1);

namespace App\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Entfernt die geheime Check-ID der Ping-URL von healthchecks.io (HEARTBEAT_PING_URL) aus jedem
 * Log-Eintrag, in allen Kanälen (#84).
 *
 * Anlass ist der HTTP-Client: Er schreibt jede Anfrage mit voller URL ins Log (Kanal `http_client`,
 * INFO), und der Worker gibt INFO aus (`-vv`). Aus „GET https://hc-ping.com/<check-id>“ wird
 * „GET https://hc-ping.com/***“; Anfragen an andere Dienste bleiben, wie sie sind.
 *
 * Maskiert werden alle Zeichenfolgen aus Buchstaben, Ziffern, - und _ ab 16 Zeichen im Pfad der
 * URL (Check-ID oder Ping-Key, nicht ein kurzer Slug). Weil solche Zeichen in URLs nie kodiert
 * werden, greift das auch, wenn die URL verstümmelt ist und im Log kodiert steht. Maskiert wird in
 * der Nachricht und in Zeichenketten von Kontext und Extra, nicht in Objekten wie Exceptions.
 */
#[AsMonologProcessor]
final readonly class PingUrlMaskierenProcessor implements ProcessorInterface
{
    private const string ERSATZ = '***';
    private const int MINDESTLAENGE = 16;

    /** @var list<string> längste zuerst, damit keine Reste einer längeren übrig bleiben */
    private array $geheimnisse;

    public function __construct(
        #[Autowire(env: 'HEARTBEAT_PING_URL')]
        string $pingUrl,
    ) {
        // Schema und Host sind nicht geheim und bleiben im Log stehen
        $pfad = preg_replace('~^\s*[a-z][a-z0-9+.-]*://[^/]*~i', '', $pingUrl) ?? '';
        preg_match_all('~[A-Za-z0-9_-]{'.self::MINDESTLAENGE.',}~', $pfad, $treffer);

        $geheimnisse = array_values(array_unique($treffer[0]));
        usort($geheimnisse, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        $this->geheimnisse = $geheimnisse;
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        if ([] === $this->geheimnisse) {
            return $record;
        }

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
        return str_replace($this->geheimnisse, self::ERSATZ, $text);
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

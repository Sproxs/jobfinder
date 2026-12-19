<?php

declare(strict_types=1);

namespace App\Logging;

use App\Service\Adzuna\AdzunaZugangMaskierer;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Entfernt die Zugangsdaten von Adzuna (ADZUNA_APP_ID, ADZUNA_APP_KEY) aus jedem Log-Eintrag, in allen Kanälen
 * (#235).
 *
 * Adzuna verlangt beide als Query-Parameter, und der HTTP-Client schreibt jede Anfrage mit voller URL ins Log
 * (Kanal `http_client`). Maskiert wird mit dem AdzunaZugangMaskierer, in der Nachricht und in Zeichenketten von
 * Kontext und Extra, nicht in Objekten wie Exceptions (wie beim PingUrlMaskierenProcessor).
 */
#[AsMonologProcessor]
final readonly class AdzunaZugangMaskierenProcessor implements ProcessorInterface
{
    private AdzunaZugangMaskierer $maskierer;

    public function __construct(
        #[Autowire(env: 'ADZUNA_APP_ID')]
        string $appId,
        #[Autowire(env: 'ADZUNA_APP_KEY')]
        string $appKey,
    ) {
        $this->maskierer = new AdzunaZugangMaskierer($appId, $appKey);
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $message = $this->maskierer->maskieren($record->message);
        $context = $this->maskierenArray($record->context);
        $extra = $this->maskierenArray($record->extra);

        if ($message === $record->message && $context === $record->context && $extra === $record->extra) {
            return $record;
        }

        return $record->with(message: $message, context: $context, extra: $extra);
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
                \is_string($wert) => $this->maskierer->maskieren($wert),
                \is_array($wert) => $this->maskierenArray($wert),
                default => $wert,
            },
            $werte,
        );
    }
}

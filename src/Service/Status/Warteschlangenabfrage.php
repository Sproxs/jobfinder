<?php

declare(strict_types=1);

namespace App\Service\Status;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Liest für die Auslastung (Konzept § 4.7, #136), was in den Doctrine-Transporten des Messengers wartet.
 *
 * Die Transporte selbst zählen nur fällige Messages (`MessageCountAwareInterface`) und nennen kein Alter; deshalb
 * liest die Abfrage die Tabelle `messenger_messages` direkt. Der Transport speichert `available_at` in UTC: Liegt
 * der Zeitpunkt in der Zukunft, wartet die Message absichtlich (Tageslimit bis 00:00, Pause vor einer Wiederholung)
 * und zählt nicht als Stau. Eine Message, die ein Worker geholt hat (`delivered_at` gesetzt), wartet nicht mehr: Sie
 * zählt getrennt als „in Arbeit“, mit der Dauer seit dem Holen. Der Failure-Transport steht auf der Statusseite für
 * sich und fehlt hier.
 */
final readonly class Warteschlangenabfrage
{
    private const string TABELLE = 'messenger_messages';

    /** `queue_name` des Failure-Transports (config/packages/messenger.yaml) */
    private const string FAILURE_QUEUE = 'failed';

    /** `queue_name` → Name des Transports; diese stehen auch ohne Messages in der Liste */
    private const array TRANSPORTE = ['default' => 'async'];

    public function __construct(
        private Connection $verbindung,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * @return list<Warteschlange> `async` zuerst, weitere Transporte nach Name
     */
    public function abfragen(): array
    {
        $utc = new \DateTimeZone('UTC');
        $jetzt = $this->uhr->now()->setTimezone($utc);

        $zeilen = $this->verbindung->fetchAllAssociative(
            \sprintf(
                'SELECT queue_name,
                        COUNT(*) FILTER (WHERE delivered_at IS NULL AND available_at <= :jetzt) AS wartend,
                        COUNT(*) FILTER (WHERE delivered_at IS NULL AND available_at > :jetzt) AS spaeter,
                        MIN(available_at) FILTER (WHERE delivered_at IS NULL AND available_at <= :jetzt) AS aelteste,
                        MIN(available_at) FILTER (WHERE delivered_at IS NULL AND available_at > :jetzt) AS naechste,
                        COUNT(*) FILTER (WHERE delivered_at IS NOT NULL) AS in_arbeit,
                        MIN(delivered_at) FILTER (WHERE delivered_at IS NOT NULL) AS in_arbeit_seit
                 FROM %s
                 WHERE queue_name <> :failure
                 GROUP BY queue_name
                 ORDER BY queue_name',
                self::TABELLE,
            ),
            ['jetzt' => $jetzt->format('Y-m-d H:i:s'), 'failure' => self::FAILURE_QUEUE],
        );

        $warteschlangen = [];
        foreach (self::TRANSPORTE as $transport) {
            $warteschlangen[$transport] = new Warteschlange($transport, 0, 0, null, null, 0, null);
        }
        foreach ($zeilen as $zeile) {
            $queue = \is_string($zeile['queue_name']) ? $zeile['queue_name'] : '';
            $transport = self::TRANSPORTE[$queue] ?? $queue;
            $aelteste = self::zeitpunkt($zeile['aelteste'], $utc);
            $inArbeitSeit = self::zeitpunkt($zeile['in_arbeit_seit'], $utc);
            $warteschlangen[$transport] = new Warteschlange(
                $transport,
                is_numeric($zeile['wartend']) ? (int) $zeile['wartend'] : 0,
                is_numeric($zeile['spaeter']) ? (int) $zeile['spaeter'] : 0,
                null === $aelteste ? null : max(0, $jetzt->getTimestamp() - $aelteste->getTimestamp()),
                self::zeitpunkt($zeile['naechste'], $utc)?->setTimezone($this->uhr->now()->getTimezone()),
                is_numeric($zeile['in_arbeit']) ? (int) $zeile['in_arbeit'] : 0,
                null === $inArbeitSeit ? null : max(0, $jetzt->getTimestamp() - $inArbeitSeit->getTimestamp()),
            );
        }

        return array_values($warteschlangen);
    }

    private static function zeitpunkt(mixed $wert, \DateTimeZone $utc): ?\DateTimeImmutable
    {
        if (!\is_string($wert)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($wert, $utc);
        } catch (\Exception) {
            return null;
        }
    }
}

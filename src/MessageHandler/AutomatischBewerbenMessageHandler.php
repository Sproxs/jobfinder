<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\AutomatischBewerben;
use App\Service\AutomatischeBewerbung\Bewerbungsauswahl;
use App\Service\Bewerbungsadresse\Abrufkontingent;
use App\Service\Bewerbungsadresse\Originalanzeigenlauf;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Der Lauf des automatischen Bewerbens alle 15 Minuten (Konzept § 4.12, #304):
 *
 * 1. Auswahl: passende Treffer der Konten mit eingeschaltetem Versand bekommen ihre Vorbereitung angestoßen, vorher wird
 *    für jeden die Originalanzeige abgerufen, wenn der Anzeigentext keine Bewerbungsadresse nennt (Bewerbungsauswahl).
 * 2. Originalanzeigen der übrigen passenden Treffer freigegebener Konten, auch bei ausgeschaltetem Versand (vom PO am
 *    29.12.2026 entschieden, #300).
 *
 * Schritt 1 und 2 rufen zusammen höchstens HOECHSTENS_ABRUFE Seiten der Firmen je Lauf ab (ein Abrufkontingent).
 * Verschickt wird seit #333 nicht mehr hier, sondern jede Minute (BewerbungenVerschicken), damit die Mails einzeln mit
 * Abstand rausgehen.
 *
 * Jeder Schritt läuft für sich: Scheitert einer unerwartet, laufen die übrigen trotzdem; die Ausnahme geht danach an den
 * Messenger (Wiederholung, Failure-Transport).
 */
#[AsMessageHandler]
final readonly class AutomatischBewerbenMessageHandler
{
    /** Höchstens so viele Originalanzeigen rufen Auswahl und Schritt 2 zusammen je Lauf ab, der Rest beim nächsten */
    public const int HOECHSTENS_ABRUFE = 100;

    public function __construct(
        private Bewerbungsauswahl $auswahl,
        private Originalanzeigenlauf $originalanzeigen,
        private LoggerInterface $logger,
        private int $hoechstensAbrufe = self::HOECHSTENS_ABRUFE,
    ) {
    }

    public function __invoke(AutomatischBewerben $nachricht): void
    {
        $fehler = null;
        $kontingent = new Abrufkontingent($this->hoechstensAbrufe);
        foreach ([
            'Auswahl' => fn (): mixed => $this->auswahl->laufen($kontingent),
            'Originalanzeigen' => fn (): mixed => $this->originalanzeigen->laufen($kontingent),
        ] as $schritt => $ausfuehren) {
            try {
                $ausfuehren();
            } catch (\Throwable $e) {
                $this->logger->error('Automatisch bewerben: Schritt {schritt} scheiterte ({fehler} in {ort})', [
                    'schritt' => $schritt,
                    'fehler' => $e::class,
                    'ort' => basename($e->getFile()).':'.$e->getLine(),
                ]);
                $fehler ??= $e;
            }
        }
        if (null !== $fehler) {
            throw $fehler;
        }
    }
}

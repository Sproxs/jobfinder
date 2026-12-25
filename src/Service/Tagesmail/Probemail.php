<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Jobsuchender;
use Psr\Clock\ClockInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Die Probemail aus den Einstellungen (Konzept § 4.8, #267): die Tagesmail mit den Treffern der letzten 24 Stunden,
 * mit dem Mindest-Score des Kontos, an die Adresse des Kontos, sofort über den Mail-Transport. Wie die Vorschau
 * (`app:tagesmail:vorschau`) stehen darin auch die Termine, die Funkstille und der Hinweis auf eine ausgefallene
 * KI-Bewertung, die die nächste Tagesmail brächte; anders als die Vorschau kommt sie auch, wenn es nichts zu melden
 * gibt, und sagt das.
 *
 * Ändert nichts in der Datenbank: Kein Treffer gilt danach als geprüft, keine Funkstille und kein Ausfall als gemeldet,
 * „zuletzt geprüft“ und „letzte Tagesmail am“ bleiben. Ob das Konto sie bekommen darf und wie oft, prüft der Aufrufer.
 */
final readonly class Probemail
{
    /** Zeitraum der Treffer: die letzten so vielen Stunden */
    public const int STUNDEN = 24;

    public function __construct(
        private Tagesmailauswahl $auswahl,
        private Tagesmail $tagesmail,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * @throws TransportExceptionInterface wenn der Mailserver die Mail nicht annimmt
     */
    public function senden(Jobsuchender $jobsuchender): Tagesmailinhalt
    {
        $seit = $this->uhr->now()->modify(\sprintf('-%d hours', self::STUNDEN));
        $inhalt = $this->auswahl->auswaehlen($jobsuchender, $seit, $jobsuchender->getTagesmailMindestScore())->alsProbe();
        $this->tagesmail->senden($jobsuchender, $inhalt);

        return $inhalt;
    }
}

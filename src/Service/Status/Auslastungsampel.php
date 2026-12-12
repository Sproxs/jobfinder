<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Service\Backup\Dateigroesse;

/**
 * Stuft die Auslastung nach festen Schwellen ein (Konzept § 4.7, ADR 0007, E7, #136): Stau in der Warteschlange,
 * Laufzeit des regulären BA-Laufs im Vergleich zum Takt, Heartbeat und freier Speicherplatz. Die schlechteste
 * Einstufung bestimmt die Ampel.
 */
final class Auslastungsampel
{
    /** Die älteste wartende Message wartet länger als so viele Minuten: gelb */
    public const int MESSAGE_GELB_NACH_MINUTEN = 15;

    /** … länger als so viele Minuten: rot */
    public const int MESSAGE_ROT_NACH_MINUTEN = 60;

    /** Der reguläre BA-Lauf dauert länger als dieser Anteil des Takts: gelb (Nenner; 2 = der halbe Takt) */
    public const int LAUF_GELB_AB_TAKT_GETEILT_DURCH = 2;

    /** … länger als dieser Anteil des Takts: rot (Nenner; 1 = der ganze Takt) */
    public const int LAUF_ROT_AB_TAKT_GETEILT_DURCH = 1;

    /** Weniger frei auf dem Volume der Backups: gelb (5 GB) */
    public const int SPEICHER_GELB_UNTER_BYTES = 5 * 1024 * 1024 * 1024;

    /** Weniger frei auf dem Volume der Backups: rot (2 GB) */
    public const int SPEICHER_ROT_UNTER_BYTES = 2 * 1024 * 1024 * 1024;

    /**
     * @param int|null $aeltesteWartendeSekunden  wie lange die älteste fällige Message schon wartet; null = keine wartet
     * @param int|null $regulaereLaufzeitSekunden Laufzeit des letzten regulären BA-Laufs bzw. bisherige Laufzeit des
     *                                            laufenden, je nachdem, was länger ist; null = noch kein Lauf
     * @param int|null $taktSekunden              Abstand zweier regulärer BA-Läufe; null = nicht lesbar, dann wird die
     *                                            Laufzeit nicht eingestuft
     * @param int|null $freierSpeicherBytes       frei auf dem Volume der Backups; null = nicht messbar
     */
    public static function einstufen(
        ?int $aeltesteWartendeSekunden,
        ?int $regulaereLaufzeitSekunden,
        ?int $taktSekunden,
        bool $heartbeatUeberfaellig,
        ?int $freierSpeicherBytes,
    ): Ampelstand {
        $gruende = array_values(array_filter([
            self::warteschlange($aeltesteWartendeSekunden),
            self::laufzeit($regulaereLaufzeitSekunden, $taktSekunden),
            $heartbeatUeberfaellig ? new Ampelgrund(Ampel::Rot, 'Heartbeat überfällig: Scheduler oder Worker laufen nicht.') : null,
            self::speicher($freierSpeicherBytes),
        ]));

        $ampel = Ampel::Gruen;
        foreach ($gruende as $grund) {
            $ampel = $ampel->mit($grund->ampel);
        }

        return new Ampelstand($ampel, $gruende);
    }

    private static function warteschlange(?int $sekunden): ?Ampelgrund
    {
        if (null === $sekunden || $sekunden <= self::MESSAGE_GELB_NACH_MINUTEN * 60) {
            return null;
        }

        return new Ampelgrund(
            $sekunden > self::MESSAGE_ROT_NACH_MINUTEN * 60 ? Ampel::Rot : Ampel::Gelb,
            \sprintf(
                'Die älteste wartende Message wartet seit %s (gelb über %d, rot über %d Minuten).',
                Dauer::lesbar($sekunden),
                self::MESSAGE_GELB_NACH_MINUTEN,
                self::MESSAGE_ROT_NACH_MINUTEN,
            ),
        );
    }

    private static function laufzeit(?int $sekunden, ?int $taktSekunden): ?Ampelgrund
    {
        if (null === $sekunden || null === $taktSekunden || $taktSekunden <= 0) {
            return null;
        }
        if ($sekunden * self::LAUF_ROT_AB_TAKT_GETEILT_DURCH > $taktSekunden) {
            return new Ampelgrund(Ampel::Rot, \sprintf('Der reguläre BA-Lauf dauert %s, länger als der Takt (%s).', Dauer::lesbar($sekunden), Dauer::lesbar($taktSekunden)));
        }
        if ($sekunden * self::LAUF_GELB_AB_TAKT_GETEILT_DURCH > $taktSekunden) {
            return new Ampelgrund(Ampel::Gelb, \sprintf('Der reguläre BA-Lauf dauert %s, länger als der halbe Takt (%s).', Dauer::lesbar($sekunden), Dauer::lesbar($taktSekunden)));
        }

        return null;
    }

    private static function speicher(?int $bytes): ?Ampelgrund
    {
        if (null === $bytes) {
            return new Ampelgrund(Ampel::Gelb, 'Der freie Speicherplatz des Volumes mit den Backups lässt sich nicht messen.');
        }
        if ($bytes >= self::SPEICHER_GELB_UNTER_BYTES) {
            return null;
        }

        return new Ampelgrund(
            $bytes < self::SPEICHER_ROT_UNTER_BYTES ? Ampel::Rot : Ampel::Gelb,
            \sprintf(
                'Nur noch %s frei auf dem Volume mit den Backups (gelb unter %s, rot unter %s).',
                Dateigroesse::lesbar($bytes),
                Dateigroesse::lesbar(self::SPEICHER_GELB_UNTER_BYTES),
                Dateigroesse::lesbar(self::SPEICHER_ROT_UNTER_BYTES),
            ),
        );
    }
}

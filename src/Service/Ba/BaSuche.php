<?php

declare(strict_types=1);

namespace App\Service\Ba;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Führt eine BA-Abfrage aus und blättert durch alle Seiten (Konzept § 4.3, docs/quellen.md).
 *
 * Geblättert wird, bis eine Seite leer ist, alle Treffer (`maxErgebnisse`) da sind, das Seitenlimit
 * erreicht ist oder die BA keine weiteren Seiten mehr liefert (`page × size` höchstens 10.000).
 * HTTP-Fehler, Timeouts und kaputte Antworten beenden das Blättern mit einem unvollständigen Ergebnis,
 * sie werfen nicht.
 */
final readonly class BaSuche
{
    /** Größte Seite, die die BA annimmt (ab 501 kommt 400) */
    public const int MAX_SEITENGROESSE = 500;

    /** Die BA liefert keine Seite mit `page × size` über diesem Wert. */
    public const int MAX_ANZEIGEN_PRO_ABFRAGE = 10000;

    public function __construct(
        private BaJobsuche $jobsuche,
        #[Autowire(env: 'int:BA_SEITENLIMIT')]
        private int $seitenlimit,
        #[Autowire(env: 'int:BA_SEITENGROESSE')]
        private int $seitengroesse,
    ) {
        if ($seitenlimit < 1) {
            throw new \InvalidArgumentException(\sprintf('BA_SEITENLIMIT muss mindestens 1 sein, nicht %d.', $seitenlimit));
        }
        if ($seitengroesse < 1 || $seitengroesse > self::MAX_SEITENGROESSE) {
            throw new \InvalidArgumentException(\sprintf('BA_SEITENGROESSE muss zwischen 1 und %d liegen, nicht %d.', self::MAX_SEITENGROESSE, $seitengroesse));
        }
    }

    /**
     * @param int|null $veroeffentlichtseit nur Anzeigen der letzten n Tage; null = alle aktiven (Voll-Abgleich)
     * @param int|null $seitenlimit         höchstens so viele Seiten; null = BA_SEITENLIMIT
     */
    public function suchen(BaAbfrage $abfrage, ?int $veroeffentlichtseit = null, ?int $seitenlimit = null): BaSuchergebnis
    {
        $seitenlimit ??= $this->seitenlimit;
        if ($seitenlimit < 1) {
            throw new \InvalidArgumentException(\sprintf('Das Seitenlimit muss mindestens 1 sein, nicht %d.', $seitenlimit));
        }
        $parameter = $abfrage->parameter($veroeffentlichtseit);

        $anzeigen = [];
        $maxErgebnisse = null;
        $gelesen = 0;
        for ($seite = 1;; ++$seite) {
            $grund = $this->blaetternEndet($seite, $seitenlimit);
            if (null !== $grund) {
                $grund .= \sprintf(' (%d von %s Anzeigen)', \count($anzeigen), $maxErgebnisse ?? '?');

                return new BaSuchergebnis($abfrage, $anzeigen, $maxErgebnisse, $gelesen, false, grund: $grund);
            }

            try {
                $antwort = $this->jobsuche->suche($parameter + ['page' => $seite, 'size' => $this->seitengroesse]);
            } catch (TransportExceptionInterface $e) {
                return new BaSuchergebnis($abfrage, $anzeigen, $maxErgebnisse, $gelesen, false, \sprintf('Seite %d: %s', $seite, $e->getMessage()));
            }

            $daten = $this->lesen($antwort);
            if (\is_string($daten)) {
                return new BaSuchergebnis($abfrage, $anzeigen, $maxErgebnisse, $gelesen, false, \sprintf('Seite %d: %s', $seite, $daten));
            }
            ++$gelesen;
            [$maxErgebnisse, $liste] = $daten;

            if ([] === $liste) {
                return new BaSuchergebnis($abfrage, $anzeigen, $maxErgebnisse, $gelesen, true);
            }
            $anzeigen = [...$anzeigen, ...$liste];
            if (null !== $maxErgebnisse && \count($anzeigen) >= $maxErgebnisse) {
                return new BaSuchergebnis($abfrage, $anzeigen, $maxErgebnisse, $gelesen, true);
            }
        }
    }

    private function blaetternEndet(int $seite, int $seitenlimit): ?string
    {
        if ($seite > $seitenlimit) {
            return \sprintf('Seitenlimit von %d Seiten erreicht', $seitenlimit);
        }
        if ($seite * $this->seitengroesse > self::MAX_ANZEIGEN_PRO_ABFRAGE) {
            return 'Die BA liefert höchstens 10.000 Anzeigen pro Abfrage';
        }

        return null;
    }

    /**
     * @return array{?int, list<array<mixed>>}|string Trefferzahl und Anzeigen der Seite oder ein Fehlertext
     */
    private function lesen(BaAntwort $antwort): array|string
    {
        if (200 !== $antwort->status) {
            return \sprintf('HTTP %d', $antwort->status).$this->fehlerdetail($antwort);
        }

        try {
            $daten = json_decode($antwort->inhalt, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'Antwort ist kein gültiges JSON';
        }
        if (!\is_array($daten)) {
            return 'Antwort ist kein gültiges JSON';
        }

        $maxErgebnisse = isset($daten['maxErgebnisse']) && \is_int($daten['maxErgebnisse']) ? $daten['maxErgebnisse'] : null;
        // Ohne Treffer fehlt `ergebnisliste` ganz (docs/quellen.md).
        $liste = $daten['ergebnisliste'] ?? [];
        if (!\is_array($liste) || !array_is_list($liste)) {
            return '`ergebnisliste` ist keine Liste';
        }

        $anzeigen = [];
        foreach ($liste as $anzeige) {
            if (!\is_array($anzeige)) {
                return '`ergebnisliste` enthält einen Eintrag, der keine Anzeige ist';
            }
            $anzeigen[] = $anzeige;
        }

        return [$maxErgebnisse, $anzeigen];
    }

    /**
     * Fehlercode und Parameter aus einer Fehlerantwort der BA, z. B. „ (EINGABEN_UNVOLLSTAENDIG_ODER_FEHLERHAFT: size)“.
     */
    private function fehlerdetail(BaAntwort $antwort): string
    {
        if (!$antwort->istJson()) {
            return '';
        }
        $daten = json_decode($antwort->inhalt, true);
        $meldungen = \is_array($daten) ? ($daten['messages'] ?? null) : null;
        $meldung = \is_array($meldungen) ? ($meldungen[0] ?? null) : null;
        if (!\is_array($meldung)) {
            return '';
        }
        $code = $meldung['code'] ?? null;
        $pfad = $meldung['path'] ?? null;
        if (!\is_string($code)) {
            return '';
        }

        return ' ('.$code.(\is_string($pfad) ? ': '.$pfad : '').')';
    }
}

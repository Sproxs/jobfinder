<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

use App\Entity\Ortscache;
use App\Repository\OrtscacheRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Fragt jeden Ort nur einmal an und merkt sich das Ergebnis dauerhaft im Ortscache.
 * Auch „kein Treffer“ wird gemerkt; technische Fehler nicht, damit der nächste Aufruf es erneut versucht.
 * Die weltweite Suche (Arbeitnow, Konzept § 4.3) hat eigene Einträge mit dem Präfix WELTWEIT, damit derselbe Ortsname
 * nicht mit dem Ergebnis der Suche in Deutschland vermischt wird.
 */
#[AsDecorator(decorates: Geocoder::class)]
final class GecachterGeocoder implements Geocoder
{
    /** Präfix der Cache-Schlüssel der weltweiten Suche */
    public const string WELTWEIT = 'weltweit:';

    public function __construct(
        #[AutowireDecorated]
        private readonly Geocoder $innen,
        private readonly OrtscacheRepository $ortscache,
        private readonly ClockInterface $uhr,
    ) {
    }

    public function geocode(string $anfrage, bool $weltweit = false): Geocodierung
    {
        $bereinigt = self::bereinigen($anfrage);
        $schluessel = self::schluessel($anfrage, $weltweit);

        $eintrag = $this->ortscache->find($schluessel);
        if (null !== $eintrag) {
            return self::ausEintrag($eintrag);
        }

        $ergebnis = $this->innen->geocode($bereinigt, $weltweit);
        if (!$ergebnis->istFehler) {
            $this->ortscache->speichern(new Ortscache($schluessel, $ergebnis->lat, $ergebnis->lon, $this->uhr->now()));
        }

        return $ergebnis;
    }

    /**
     * Schlüssel der Anfrage im Ortscache: getrimmt, Leerraum zusammengefasst, kleingeschrieben, weltweit mit Präfix.
     */
    public static function schluessel(string $anfrage, bool $weltweit = false): string
    {
        return ($weltweit ? self::WELTWEIT : '').mb_strtolower(self::bereinigen($anfrage));
    }

    private static function bereinigen(string $anfrage): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $anfrage));
    }

    private static function ausEintrag(Ortscache $eintrag): Geocodierung
    {
        $lat = $eintrag->getLat();
        $lon = $eintrag->getLon();

        return null !== $lat && null !== $lon
            ? Geocodierung::gefunden($lat, $lon)
            : Geocodierung::keinTreffer();
    }
}

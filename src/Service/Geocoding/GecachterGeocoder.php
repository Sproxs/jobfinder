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
 */
#[AsDecorator(decorates: Geocoder::class)]
final class GecachterGeocoder implements Geocoder
{
    public function __construct(
        #[AutowireDecorated]
        private readonly Geocoder $innen,
        private readonly OrtscacheRepository $ortscache,
        private readonly ClockInterface $uhr,
    ) {
    }

    public function geocode(string $anfrage): Geocodierung
    {
        $bereinigt = self::bereinigen($anfrage);
        $schluessel = mb_strtolower($bereinigt);

        $eintrag = $this->ortscache->find($schluessel);
        if (null !== $eintrag) {
            return self::ausEintrag($eintrag);
        }

        $ergebnis = $this->innen->geocode($bereinigt);
        if (!$ergebnis->istFehler) {
            $this->ortscache->speichern(new Ortscache($schluessel, $ergebnis->lat, $ergebnis->lon, $this->uhr->now()));
        }

        return $ergebnis;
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

<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EinstellungRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Globale Einstellung der Installation als Schlüssel/Wert-Paar, z. B. `registrierung_offen`.
 */
#[ORM\Entity(repositoryClass: EinstellungRepository::class)]
class Einstellung
{
    public const string REGISTRIERUNG_OFFEN = 'registrierung_offen';

    /** Admin-Schalter „Neue Konten müssen zugelassen werden“ (#198); fehlt die Einstellung, ist er an. */
    public const string ZULASSUNG_NOETIG = 'zulassung_noetig';

    /** Kalendertag (Y-m-d, Europe/Berlin) der letzten Erinnerung an bald verfallende wartende Konten (#198). */
    public const string ZULASSUNG_ERINNERT_TAG = 'zulassung_erinnert_tag';

    #[ORM\Id]
    #[ORM\Column(length: 100)]
    private string $schluessel;

    #[ORM\Column(type: Types::TEXT)]
    private string $wert;

    public function __construct(string $schluessel, string $wert)
    {
        $this->schluessel = $schluessel;
        $this->wert = $wert;
    }

    public function getSchluessel(): string
    {
        return $this->schluessel;
    }

    public function getWert(): string
    {
        return $this->wert;
    }

    public function setWert(string $wert): void
    {
        $this->wert = $wert;
    }
}

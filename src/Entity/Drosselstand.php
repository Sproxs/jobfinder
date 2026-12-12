<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Gemeinsamer Stand einer Drossel über alle Prozesse, z. B. `nominatim`: ab wann die nächste
 * Anfrage erlaubt ist.
 *
 * Nur für das Schema gemappt; gelesen und geschrieben wird atomar per SQL in
 * App\Service\Geocoding\DatenbankDrosselSpeicher.
 */
#[ORM\Entity]
class Drosselstand
{
    #[ORM\Id]
    #[ORM\Column(length: 50)]
    private string $name;

    /** Unix-Sekunden mit Mikrosekunden; TIMESTAMP(0) aus Doctrine wäre zu grob. */
    #[ORM\Column(type: Types::FLOAT)]
    private float $naechsteFreigabe;

    public function __construct(string $name, float $naechsteFreigabe)
    {
        $this->name = $name;
        $this->naechsteFreigabe = $naechsteFreigabe;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getNaechsteFreigabe(): float
    {
        return $this->naechsteFreigabe;
    }
}

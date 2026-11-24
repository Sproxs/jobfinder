<?php

declare(strict_types=1);

namespace App\Service\Suchprofil;

use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Was der Jobsuchende für ein Suchprofil eingibt, vor dem Speichern und Geocodieren.
 * Hier stehen auch die Regeln, wann die Eingabe gültig ist.
 */
final class SuchprofilAngaben
{
    #[Assert\NotBlank(message: 'Gib dem Suchprofil einen Namen.', normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    public ?string $name = null;

    public bool $aktiv = true;

    /** @var list<string> */
    #[Assert\Count(min: 1, minMessage: 'Gib mindestens ein Keyword an.')]
    #[Assert\All([new Assert\Length(max: 255)])]
    public array $keywords = [];

    /** @var list<string> */
    #[Assert\All([new Assert\Length(max: 255)])]
    public array $ausschlussKeywords = [];

    /** Ort oder PLZ, wie eingegeben; wird beim Speichern geocodiert. */
    #[Assert\Length(max: 255)]
    public ?string $ort = null;

    public ?int $umkreisKm = null;

    public RemoteModus $remoteModus = RemoteModus::Egal;

    /** Jahresbrutto in Euro, auf Vollzeit gerechnet. */
    #[Assert\PositiveOrZero(message: 'Das Mindestgehalt darf nicht negativ sein.')]
    public ?int $mindestgehalt = null;

    public bool $vermittlerAusschliessen = false;

    /** @var list<string> */
    #[Assert\All([new Assert\Length(max: 255)])]
    public array $ausgeschlosseneFirmen = [];

    /** @var list<string> */
    #[Assert\All([new Assert\Length(max: 255)])]
    public array $ausgeschlosseneBranchen = [];

    public static function aus(Suchprofil $suchprofil): self
    {
        $angaben = new self();
        $angaben->name = $suchprofil->getName();
        $angaben->aktiv = $suchprofil->istAktiv();
        $angaben->keywords = $suchprofil->getKeywords();
        $angaben->ausschlussKeywords = $suchprofil->getAusschlussKeywords();
        $angaben->ort = $suchprofil->getOrtLabel();
        $angaben->umkreisKm = $suchprofil->getUmkreisKm();
        $angaben->remoteModus = $suchprofil->getRemoteModus();
        $angaben->mindestgehalt = $suchprofil->getMindestgehalt();
        $angaben->vermittlerAusschliessen = $suchprofil->istVermittlerAusschliessen();
        $angaben->ausgeschlosseneFirmen = $suchprofil->getAusgeschlosseneFirmen();
        $angaben->ausgeschlosseneBranchen = $suchprofil->getAusgeschlosseneBranchen();

        return $angaben;
    }

    /**
     * Ort ohne Rand und mit einfachem Leerraum; null, wenn keiner angegeben ist.
     */
    public function ortLabel(): ?string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', (string) $this->ort));

        return '' === $label ? null : $label;
    }

    #[Assert\Callback]
    public function ortUndUmkreisPruefen(ExecutionContextInterface $kontext): void
    {
        if (null === $this->ortLabel()) {
            if ($this->remoteModus->brauchtOrt()) {
                $kontext->buildViolation('Gib einen Ort an oder wähle „nur remote“.')
                    ->atPath('ort')
                    ->addViolation();
            }

            return;
        }

        if (null === $this->umkreisKm || $this->umkreisKm <= 0) {
            $kontext->buildViolation('Gib zum Ort einen Umkreis größer als 0 km an.')
                ->atPath('umkreisKm')
                ->addViolation();
        }
    }
}

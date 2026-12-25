<?php

declare(strict_types=1);

namespace App\Service\Suchprofil;

use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Was der Jobsuchende für ein Suchprofil eingibt, vor dem Speichern.
 * Hier stehen auch die Regeln, wann die Eingabe gültig ist.
 */
final class SuchprofilAngaben
{
    #[Assert\NotBlank(message: 'Gib dem Suchprofil einen Namen.', normalizer: 'trim')]
    #[Assert\Length(max: 255)]
    public ?string $name = null;

    public bool $aktiv = true;

    /** Treffer dieses Suchprofils kommen in die Tagesmail (#268) */
    public bool $inTagesmail = true;

    /** @var list<string> */
    #[Assert\Count(min: 1, minMessage: 'Gib mindestens ein Keyword an.')]
    #[Assert\All([new Assert\Length(max: 255)])]
    public array $keywords = [];

    /** @var list<string> */
    #[Assert\All([new Assert\Length(max: 255)])]
    public array $ausschlussKeywords = [];

    /** Umkreis um den Wohnort; bei „nur remote“ ohne Bedeutung. */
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
        $angaben->inTagesmail = $suchprofil->istInTagesmail();
        $angaben->keywords = $suchprofil->getKeywords();
        $angaben->ausschlussKeywords = $suchprofil->getAusschlussKeywords();
        $angaben->umkreisKm = $suchprofil->getUmkreisKm();
        $angaben->remoteModus = $suchprofil->getRemoteModus();
        $angaben->mindestgehalt = $suchprofil->getMindestgehalt();
        $angaben->vermittlerAusschliessen = $suchprofil->istVermittlerAusschliessen();
        $angaben->ausgeschlosseneFirmen = $suchprofil->getAusgeschlosseneFirmen();
        $angaben->ausgeschlosseneBranchen = $suchprofil->getAusgeschlosseneBranchen();

        return $angaben;
    }

    /**
     * Der Umkreis, wie er gespeichert wird: bei „nur remote“ keiner.
     */
    public function umkreisZumSpeichern(): ?int
    {
        return $this->remoteModus->hatUmkreis() ? $this->umkreisKm : null;
    }

    #[Assert\Callback]
    public function umkreisPruefen(ExecutionContextInterface $kontext): void
    {
        if ($this->remoteModus->hatUmkreis() && (null === $this->umkreisKm || $this->umkreisKm <= 0)) {
            $kontext->buildViolation('Gib einen Umkreis größer als 0 km an oder wähle „nur remote“.')
                ->atPath('umkreisKm')
                ->addViolation();
        }
    }
}

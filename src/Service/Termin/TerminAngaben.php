<?php

declare(strict_types=1);

namespace App\Service\Termin;

use App\Entity\Termin;
use App\Entity\TerminArt;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Was der Jobsuchende für einen Termin eingibt, vor dem Speichern (#212, Konzept § 4.11). Hier stehen auch die
 * Regeln, wann die Eingabe gültig ist.
 */
final class TerminAngaben
{
    /** Längste Dauer: ein Tag */
    public const int MAX_DAUER_MINUTEN = 1440;

    #[Assert\NotNull(message: 'Wähle eine Art aus.')]
    public ?TerminArt $art = null;

    #[Assert\NotNull(message: 'Gib ein Datum an.')]
    public ?\DateTimeImmutable $datum = null;

    /** Ohne Uhrzeit ganztägig */
    public ?\DateTimeImmutable $uhrzeit = null;

    /** In Minuten, nur mit Uhrzeit */
    #[Assert\Range(notInRangeMessage: 'Die Dauer muss zwischen {{ min }} und {{ max }} Minuten liegen.', min: 1, max: self::MAX_DAUER_MINUTEN)]
    public ?int $dauerMinuten = null;

    #[Assert\Length(max: 500, maxMessage: 'Ort oder Link darf höchstens {{ limit }} Zeichen lang sein.')]
    public ?string $ort = null;

    #[Assert\Length(max: 5000, maxMessage: 'Die Notiz darf höchstens {{ limit }} Zeichen lang sein.')]
    public ?string $notiz = null;

    public static function aus(Termin $termin): self
    {
        $angaben = new self();
        $angaben->art = $termin->getArt();
        $angaben->datum = $termin->getDatum();
        $angaben->uhrzeit = $termin->getUhrzeit();
        $angaben->dauerMinuten = $termin->getDauerMinuten();
        $angaben->ort = $termin->getOrt();
        $angaben->notiz = $termin->getNotiz();

        return $angaben;
    }

    /**
     * Angaben für einen neuen Termin, vorbelegt mit der Art.
     */
    public static function neu(TerminArt $art = TerminArt::Gespraech): self
    {
        $angaben = new self();
        $angaben->art = $art;

        return $angaben;
    }

    #[Assert\Callback]
    public function dauerNurMitUhrzeit(ExecutionContextInterface $context): void
    {
        if (null !== $this->dauerMinuten && null === $this->uhrzeit) {
            $context->buildViolation('Eine Dauer gibt es nur mit Uhrzeit; ohne Uhrzeit ist der Termin ganztägig.')
                ->atPath('dauerMinuten')
                ->addViolation();
        }
    }
}

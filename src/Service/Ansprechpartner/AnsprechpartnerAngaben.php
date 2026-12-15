<?php

declare(strict_types=1);

namespace App\Service\Ansprechpartner;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Was der Jobsuchende für einen Ansprechpartner eingibt, im Klartext (#213, Konzept § 4.11). Hier stehen auch die
 * Regeln, wann die Eingabe gültig ist: Name Pflicht, Rolle, E-Mail und Telefon optional.
 */
final class AnsprechpartnerAngaben
{
    #[Assert\NotBlank(message: 'Gib einen Namen an.', normalizer: 'trim')]
    #[Assert\Length(max: 200, maxMessage: 'Der Name darf höchstens {{ limit }} Zeichen lang sein.')]
    public ?string $name = null;

    #[Assert\Length(max: 200, maxMessage: 'Die Rolle darf höchstens {{ limit }} Zeichen lang sein.')]
    public ?string $rolle = null;

    #[Assert\Email(message: 'Gib eine gültige E-Mail-Adresse an.', mode: Assert\Email::VALIDATION_MODE_HTML5)]
    #[Assert\Length(max: 254, maxMessage: 'Die E-Mail-Adresse darf höchstens {{ limit }} Zeichen lang sein.')]
    public ?string $email = null;

    /** Ziffern, dazu Leerzeichen, Plus, Klammern, Schrägstrich, Punkt und Bindestrich */
    #[Assert\Regex(pattern: '~^\+?[0-9 ()/.\-]*[0-9][0-9 ()/.\-]*$~', message: 'Gib eine Telefonnummer aus Ziffern an, gern mit +, Leerzeichen, Klammern, / oder -.')]
    #[Assert\Length(max: 50, maxMessage: 'Die Telefonnummer darf höchstens {{ limit }} Zeichen lang sein.')]
    public ?string $telefon = null;
}

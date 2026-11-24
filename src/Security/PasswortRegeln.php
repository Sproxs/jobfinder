<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Anforderungen an ein Passwort, gemeinsam für Registrierung und Passwort-Reset.
 * Nur die Länge zählt (Entscheidung des Nutzers in #2).
 */
final class PasswortRegeln
{
    public const int MINDESTLAENGE = 12;

    /** Obergrenze gegen sehr lange Eingaben beim Hashen. */
    public const int HOECHSTLAENGE = 4096;

    /**
     * @return list<Constraint>
     */
    public static function constraints(): array
    {
        return [
            new Assert\NotBlank(message: 'Bitte ein Passwort angeben.'),
            new Assert\Length(
                min: self::MINDESTLAENGE,
                max: self::HOECHSTLAENGE,
                minMessage: 'Das Passwort braucht mindestens {{ limit }} Zeichen.',
                maxMessage: 'Das Passwort darf höchstens {{ limit }} Zeichen haben.',
            ),
        ];
    }
}

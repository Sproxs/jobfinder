<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Der Stand, den der Jobsuchende einem Treffer gibt (Glossar „Bewerbungsstand“). Frei wechselbar,
 * jeder Wechsel kommt in den StandVerlauf. Ein neuer Treffer startet bei „Neu“.
 *
 * Der Stand `interessant` heißt in der Oberfläche seit #344 „Gemerkt“ (Knopf „Merken“); der gespeicherte Wert bleibt.
 */
enum Bewerbungsstand: string
{
    case Neu = 'neu';
    /** In der Oberfläche „Gemerkt“ (#344) */
    case Interessant = 'interessant';
    case Beworben = 'beworben';
    case Gespraech = 'gespraech';
    case Angebot = 'angebot';
    case Verworfen = 'verworfen';
    case Absage = 'absage';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Neu => 'Neu',
            self::Interessant => 'Gemerkt',
            self::Beworben => 'Beworben',
            self::Gespraech => 'Gespräch',
            self::Angebot => 'Angebot',
            self::Verworfen => 'Verworfen',
            self::Absage => 'Absage',
        };
    }
}

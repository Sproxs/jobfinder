<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitensuche;

/**
 * Eine fertige Suche auf der Webseite der Firma (#327) für Tests: Die KI hat auf der Seite $seite die Adresse gewählt.
 */
final class Webseitenfund
{
    public static function gewaehlt(string $adresse, string $seite = 'https://www.muster-gmbh.example/karriere', string $am = '2026-12-30 10:00:00'): Webseitensuche
    {
        $fund = new Adressfund($adresse, Adresseinordnung::ZumBewerben, 'Bewerbungen bitte an '.$adresse.' senden.', false, Fundort::Webseite);

        return Webseitensuche::abrufOffen(1, new \DateTimeImmutable($am), [$seite], true)
            ->abgerufen(new \DateTimeImmutable($am), [new Webseite($seite, Abrufergebnis::Gelesen, true)], new Adressergebnis([$fund], false), [$adresse => $seite])
            ->mitAuswahl(Adressauswahl::gewaehlt($adresse, 'Die Karriereseite bittet um Bewerbungen dorthin.'));
    }
}

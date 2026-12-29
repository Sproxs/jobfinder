<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewerbungsadresse;

use App\Service\Bewerbungsadresse\Bewerbungsformular;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Führt der Link der Anzeige zu einem Formular, merkt sich der Jobfinder ihn als Bewerbungslink (#300, Konzept § 4.12).
 * Ein Formular zum Bewerben hat ein Feld zum Hochladen, oder Felder für Mail und Namen und einen Hinweis aufs Bewerben;
 * Suche, Newsletter, Kontakt und Anmeldung zählen nicht.
 */
final class BewerbungsformularTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function faelle(): iterable
    {
        yield 'Hochladen des Lebenslaufs' => ['<form action="/apply" method="post"><input name="cv" type="file"><button>Senden</button></form>', true];
        yield 'Mail, Vor- und Nachname, Knopf „Bewerbung absenden“' => ['<form><input type="text" name="vorname"><input type="text" name="nachname"><input type="email" name="email"><textarea name="anschreiben"></textarea><button>Bewerbung absenden</button></form>', true];
        yield 'Mail und Name auf Englisch, Ziel /apply' => ['<form action="/jobs/4711/apply"><input name="first_name"><input name="last_name"><input name="email_address"></form>', true];
        yield 'Name per id, Bewerber im Namen der Felder' => ['<form><input id="applicant-name"><input type="email" id="applicant-email"></form>', true];
        yield 'Bewerbung in der Überschrift des Formulars' => ['<form><fieldset><legend>Jetzt bewerben</legend><input name="name"><input type="email" name="email"><input type="submit" value="Senden"></fieldset></form>', true];
        // Mangel 3 der Prüfung von PR #311: Name und Mail allein machen noch kein Formular zum Bewerben.
        yield 'Kontaktformular mit Name, Mail und Nachricht' => ['<form action="/kontakt" method="post"><input name="name"><input type="email" name="email"><textarea name="nachricht"></textarea><button>Nachricht senden</button></form>', false];
        yield 'Newsletter mit Namensfeld' => ['<form><input name="vorname"><input type="email" name="email"><button>Newsletter abonnieren</button></form>', false];
        yield 'Job-Newsletter für Bewerber' => ['<form class="newsletter"><label>Neue Stellen für Bewerber per Mail</label><input name="name"><input type="email" name="email"><button>Abonnieren</button></form>', false];
        yield 'Rückruf ohne Hinweis aufs Bewerben' => ['<form><input name="firstname"><input name="lastname"><input name="email"><button>Absenden</button></form>', false];
        yield 'nur Suche' => ['<form role="search"><input type="search" name="q"><button>Suchen</button></form>', false];
        yield 'Newsletter nur mit Mail' => ['<form><input type="email" name="email"><button>Abonnieren</button></form>', false];
        yield 'Anmeldung mit Passwort' => ['<form><input name="name"><input type="email" name="email"><input type="password" name="passwort"></form>', false];
        yield 'Hochladen auch neben Passwort' => ['<form><input type="file" name="lebenslauf"><input type="password" name="passwort"></form>', true];
        yield 'Feld außerhalb eines Formulars' => ['<div><input type="file" name="cv"></div>', false];
        yield 'keine Formulare' => ['<html><body><h1>Stelle</h1><p>Bewerbung an jobs@firma.example</p></body></html>', false];
        yield 'Name und Mail in verschiedenen Formularen' => ['<form><input name="name"></form><form><input type="email" name="email"></form>', false];
    }

    #[DataProvider('faelle')]
    public function testErkannt(string $html, bool $erwartet): void
    {
        self::assertSame($erwartet, Bewerbungsformular::inHtml($html));
    }
}

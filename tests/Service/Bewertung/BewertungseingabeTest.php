<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewertung;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Service\Bewertung\Bewertungseingabe;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Suchprofil\SuchprofilAngaben;
use PHPUnit\Framework\TestCase;

final class BewertungseingabeTest extends TestCase
{
    private const string LEBENSLAUF = "Softwareentwicklerin mit 6 Jahren PHP und Symfony.\nZuletzt Teamleitung bei der Beispiel AG.";
    private const string PRIORITAETEN = 'Hybrid, Produktunternehmen, keine Agentur.';

    public function testEnthaeltKandidatenprofilUndAlleAngabenDerStelle(): void
    {
        $jobsuchender = new Jobsuchender('a@example.org', new \DateTimeImmutable());
        $stelle = $this->stelle();
        $stelle->setArbeitsmodell(Arbeitsmodell::HomeofficeMoeglich);
        $stelle->setGehalt(55000, 65000);

        $eingabe = (new Bewertungseingabe())->fuer($this->profil($jobsuchender), $stelle);

        self::assertStringContainsString(self::LEBENSLAUF, $eingabe);
        self::assertStringContainsString(self::PRIORITAETEN, $eingabe);
        self::assertStringContainsString('<titel>Senior PHP-Entwickler (m/w/d)</titel>', $eingabe);
        self::assertStringContainsString('<firma>Muster Software GmbH</firma>', $eingabe);
        self::assertStringContainsString('<orte>Leipzig (04109); Halle (Saale)</orte>', $eingabe);
        self::assertStringContainsString("## Aufgaben\n- Symfony-Anwendungen weiterentwickeln", $eingabe);
        self::assertStringContainsString('<arbeitsmodell>Homeoffice möglich</arbeitsmodell>', $eingabe);
        self::assertStringContainsString('<gehalt>55.000 bis 65.000 € brutto im Jahr</gehalt>', $eingabe);
        self::assertStringContainsString('<quellen>Bundesagentur für Arbeit</quellen>', $eingabe);
        self::assertStringContainsString('<lebenslauf>', $eingabe);
        self::assertStringContainsString('<prioritaeten>', $eingabe);
        self::assertStringContainsString('<beschreibung>', $eingabe);
    }

    public function testEnthaeltNichtsAusDenSuchprofilen(): void
    {
        $jobsuchender = new Jobsuchender('a@example.org', new \DateTimeImmutable());
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Geheimes Netz Zebra';
        $angaben->keywords = ['Quokka-Keyword'];
        $angaben->ausschlussKeywords = ['Wombat-Ausschluss'];
        $angaben->ausgeschlosseneFirmen = ['Kakadu Personal GmbH'];
        $angaben->ausgeschlosseneBranchen = ['Pinguinbranche'];
        $angaben->mindestgehalt = 98765;
        $angaben->umkreisKm = 47;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable());
        $suchprofil->aendern($angaben, new \DateTimeImmutable());

        $stelle = $this->stelle();
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable());
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis(
            [4711],
            [['suchprofil_id' => 815, 'suchprofil' => 'Zweites Netz Tapir', 'gruende' => ['Ausschluss-Keyword „Senior“ im Titel']]],
            23,
        ), new \DateTimeImmutable());

        $eingabe = (new Bewertungseingabe())->fuer($this->profil($jobsuchender), $sichtung->getStelle());

        foreach (['Zebra', 'Quokka', 'Wombat', 'Kakadu', 'Pinguin', '98765', '98.765', '47', 'Tapir', '4711', '815', 'Ausschluss-Keyword', '23 km'] as $ausDemSuchprofil) {
            self::assertStringNotContainsString($ausDemSuchprofil, $eingabe);
        }
        self::assertStringNotContainsString('Suchprofil', $eingabe);
        self::assertStringNotContainsString('Keyword', $eingabe);
    }

    public function testUnbekannteAngabenStehenAlsUnbekanntDa(): void
    {
        $jobsuchender = new Jobsuchender('a@example.org', new \DateTimeImmutable());
        $stelle = new Stelle('Muster Software GmbH', 'PHP-Entwickler', new \DateTimeImmutable());
        $profil = new Kandidatenprofil($jobsuchender, self::LEBENSLAUF, '  ', new \DateTimeImmutable());

        $eingabe = (new Bewertungseingabe())->fuer($profil, $stelle);

        self::assertStringContainsString("<prioritaeten>\n(keine angegeben)\n</prioritaeten>", $eingabe);
        self::assertStringContainsString('<orte>unbekannt</orte>', $eingabe);
        self::assertStringContainsString('<arbeitsmodell>unbekannt</arbeitsmodell>', $eingabe);
        self::assertStringContainsString('<gehalt>keine Angabe der Quelle</gehalt>', $eingabe);
        self::assertStringContainsString('<quellen>unbekannt</quellen>', $eingabe);
        self::assertStringContainsString("<beschreibung>\n(keine Beschreibung)\n</beschreibung>", $eingabe);
    }

    public function testFestgehaltUndHochgerechnetesGehalt(): void
    {
        $jobsuchender = new Jobsuchender('a@example.org', new \DateTimeImmutable());
        $festgehalt = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable());
        $festgehalt->setGehalt(60000, 60000);
        $stundenlohn = new Stelle('Muster GmbH', 'Entwickler', new \DateTimeImmutable());
        $stundenlohn->setGehalt(41600, 41600, true);

        $eingabe = new Bewertungseingabe();

        self::assertStringContainsString('<gehalt>60.000 € brutto im Jahr</gehalt>', $eingabe->fuer($this->profil($jobsuchender), $festgehalt));
        self::assertStringContainsString('<gehalt>41.600 € brutto im Jahr (aus einem Stundenlohn hochgerechnet)</gehalt>', $eingabe->fuer($this->profil($jobsuchender), $stundenlohn));
    }

    public function testMehrereQuellenUndUnbekannteQuelle(): void
    {
        $jobsuchender = new Jobsuchender('a@example.org', new \DateTimeImmutable());
        $stelle = $this->stelle();
        new Anzeige($stelle, 'ba', 'ZWEITE-ANZEIGE', new \DateTimeImmutable());
        new Anzeige($stelle, 'manuell', 'M-1', new \DateTimeImmutable(), $jobsuchender);
        new Anzeige($stelle, 'arbeitnow', 'A-1', new \DateTimeImmutable());

        $eingabe = (new Bewertungseingabe())->fuer($this->profil($jobsuchender), $stelle);

        self::assertStringContainsString('<quellen>Bundesagentur für Arbeit; manuell erfasst; arbeitnow</quellen>', $eingabe);
    }

    public function testManuelleAnzeigenAndererKommenNichtInDieEingabe(): void
    {
        $anna = new Jobsuchender('anna@example.org', new \DateTimeImmutable());
        $ben = new Jobsuchender('ben@example.org', new \DateTimeImmutable());
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler', new \DateTimeImmutable());
        new Anzeige($stelle, 'ba', 'BA-1', new \DateTimeImmutable());
        $manuell = new Anzeige($stelle, 'manuell', 'M-1', new \DateTimeImmutable(), $anna);
        $manuell->eigeneAngabenSetzen('Muster', 'PHP-Entwickler', 'Nur für Anna: Symfony.');
        $stelle->ortErgaenzen('Penzberg', '82377', 47.75, 11.37, $manuell);

        $fuerAnna = (new Bewertungseingabe())->fuer($this->profil($anna), $stelle);
        $fuerBen = (new Bewertungseingabe())->fuer($this->profil($ben), $stelle);

        self::assertStringContainsString('<quellen>Bundesagentur für Arbeit; manuell erfasst</quellen>', $fuerAnna);
        self::assertStringContainsString('<orte>Penzberg (82377)</orte>', $fuerAnna);
        self::assertStringContainsString('Nur für Anna: Symfony.', $fuerAnna);
        self::assertStringContainsString('<quellen>Bundesagentur für Arbeit</quellen>', $fuerBen);
        self::assertStringContainsString('<orte>unbekannt</orte>', $fuerBen);
        self::assertStringContainsString('(keine Beschreibung)', $fuerBen);
        self::assertStringNotContainsString('Anna', $fuerBen);
    }

    private function profil(Jobsuchender $jobsuchender): Kandidatenprofil
    {
        return new Kandidatenprofil($jobsuchender, self::LEBENSLAUF, self::PRIORITAETEN, new \DateTimeImmutable());
    }

    private function stelle(): Stelle
    {
        $stelle = new Stelle('Muster Software GmbH', 'Senior PHP-Entwickler (m/w/d)', new \DateTimeImmutable());
        $stelle->setBeschreibung("## Aufgaben\n- Symfony-Anwendungen weiterentwickeln\n- Code-Reviews");
        $stelle->ortHinzufuegen('Leipzig', '04109', 51.34, 12.37);
        $stelle->ortHinzufuegen('Halle (Saale)', null, null, null);
        new Anzeige($stelle, 'ba', '12345-678', new \DateTimeImmutable());

        return $stelle;
    }
}

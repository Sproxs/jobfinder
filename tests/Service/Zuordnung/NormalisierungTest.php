<?php

declare(strict_types=1);

namespace App\Tests\Service\Zuordnung;

use App\Service\Zuordnung\Normalisierung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormalisierungTest extends TestCase
{
    #[DataProvider('firmen')]
    public function testNormalisiertFirma(string $roh, string $erwartet): void
    {
        self::assertSame($erwartet, (new Normalisierung())->firma($roh));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function firmen(): iterable
    {
        yield 'GmbH' => ['Muster GmbH', 'muster'];
        yield 'schon normalisiert' => ['muster', 'muster'];
        yield 'GmbH & Co. KG mit doppeltem Leerzeichen' => ['Muster  GmbH & Co. KG', 'muster'];
        yield 'GmbH & Co KG ohne Punkt' => ['Muster GmbH & Co KG', 'muster'];
        yield 'GmbH & Co. KGaA' => ['Muster GmbH & Co. KGaA', 'muster'];
        yield 'GmbH & Co. ohne KG (BA)' => ['Wink Stanzwerkzeuge GmbH & Co.', 'wink stanzwerkzeuge'];
        yield 'AG & Co. KG' => ['Muster AG & Co. KG', 'muster'];
        yield 'SE & Co. KG' => ['Muster SE & Co. KG', 'muster'];
        yield 'AG' => ['Muster AG', 'muster'];
        yield 'SE' => ['Muster SE', 'muster'];
        yield 'KG' => ['Muster KG', 'muster'];
        yield 'OHG' => ['Muster OHG', 'muster'];
        yield 'GbR' => ['Muster GbR', 'muster'];
        yield 'eG' => ['Muster eG', 'muster'];
        yield 'mbH' => ['Gesellschaft für Muster mbH', 'gesellschaft für muster'];
        yield 'gGmbH' => ['Muster gGmbH', 'muster'];
        yield 'UG (haftungsbeschränkt)' => ['Muster UG (haftungsbeschränkt)', 'muster'];
        yield 'UG' => ['Muster UG', 'muster'];
        yield 'e. V. mit Leerzeichen (BA)' => ['Schwesternschaft München vom B Roten Kreuz e. V.', 'schwesternschaft münchen vom b roten kreuz'];
        yield 'e.V. ohne Leerzeichen' => ['Muster e.V.', 'muster'];
        yield 'Ltd.' => ['Muster Ltd.', 'muster'];
        yield 'Inc.' => ['Muster Inc.', 'muster'];
        yield 'GmbH mitten im Namen (BA)' => ['zeitconcept GmbH Landshut', 'zeitconcept landshut'];
        yield 'GmbH mit geschütztem Leerzeichen am Ende (BA)' => ["zeitconcept GmbH Personaldienstleistungen \u{00A0}", 'zeitconcept personaldienstleistungen'];
        yield 'kurze Rechtsform am Anfang bleibt' => ['SE Consulting GmbH', 'se consulting'];
        yield 'Satzzeichen (BA)' => ['MPI für Psych. Klinik', 'mpi für psych klinik'];
        yield 'Und-Zeichen (BA)' => ['R & D GmbH Bodenleger und Malermeisterbetrieb', 'r d bodenleger und malermeisterbetrieb'];
        yield 'Großbuchstaben und Umlaute' => ['ÄRZTEKAMMER BAYERN', 'ärztekammer bayern'];
        yield 'nur Rechtsform bleibt stehen' => ['AG', 'ag'];
        yield 'leer' => ['  ', ''];
    }

    #[DataProvider('titel')]
    public function testNormalisiertTitel(string $roh, string $erwartet): void
    {
        self::assertSame($erwartet, (new Normalisierung())->titel($roh));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function titel(): iterable
    {
        yield '(m/w/d)' => ['Softwareentwickler (m/w/d)', 'softwareentwickler'];
        yield '(w/m/d) (BA)' => ['Senior PHP Fullstack Developer (w/m/d)', 'senior php fullstack developer'];
        yield '(d/m/w) mit doppeltem Leerzeichen (BA)' => ['IT Cloud Engineer  (d/m/w)', 'it cloud engineer'];
        yield '(m/w/x)' => ['Softwareentwickler (m/w/x)', 'softwareentwickler'];
        yield '(m/f/d)' => ['Software Engineer (m/f/d)', 'software engineer'];
        yield '(all genders)' => ['Software Engineer (all genders)', 'software engineer'];
        yield '(gn)' => ['Softwareentwickler (gn)', 'softwareentwickler'];
        yield '(gn*)' => ['Softwareentwickler (gn*)', 'softwareentwickler'];
        yield 'eckige Klammern' => ['Softwareentwickler [m/w/d]', 'softwareentwickler'];
        yield 'm/w/d ohne Klammern' => ['Softwareentwickler m/w/d', 'softwareentwickler'];
        yield 'm|w|d ohne Klammern' => ['Softwareentwickler - m|w|d', 'softwareentwickler'];
        yield 'all genders ohne Klammern' => ['Software Engineer - all genders', 'software engineer'];
        yield 'Gendersternchen' => ['Entwickler*in', 'entwickler'];
        yield 'Gender-Doppelpunkt' => ['Entwickler:in', 'entwickler'];
        yield 'Unterstrich' => ['Entwickler_in', 'entwickler'];
        yield 'Schrägstrich' => ['Fachinformatiker/in Anwendungsentwicklung', 'fachinformatiker anwendungsentwicklung'];
        yield 'Schrägstrich mit Bindestrich' => ['Fachinformatiker/-in', 'fachinformatiker'];
        yield 'Plural mit Sternchen' => ['Entwickler*innen gesucht', 'entwickler gesucht'];
        yield 'Innendienst bleibt' => ['Berater/Innendienst', 'berater/innendienst'];
        yield 'zwei Berufe mit Schrägstrich bleiben (BA)' => ['Fachärztin/Facharzt für Laboratoriumsmedizin(m/w/d)', 'fachärztin/facharzt für laboratoriumsmedizin'];
        yield 'Klammerzusatz vorne (BA)' => ['(Junior) PHP Fullstack Entwickler (m/w/d) Mietwagen International', 'php fullstack entwickler mietwagen international'];
        yield 'abgeschnittene Klammer (BA)' => ['Pflegefachkraft (m/w/d) für unsere Tagklinik Transition (junge...', 'pflegefachkraft für unsere tagklinik transition'];
        yield 'Auslassungszeichen' => ['Pflegefachkraft für unsere Station…', 'pflegefachkraft für unsere station'];
        yield 'geschütztes Leerzeichen (BA)' => ["Produktionsmitarbeiter (m/w/d)\u{00A0}Montage", 'produktionsmitarbeiter montage'];
        yield 'Gedankenstrich wie Bindestrich (BA)' => ['Senior Systems Engineer – Business Applications (m/w/d)', 'senior systems engineer business applications'];
        yield 'einzelnes Komma (BA)' => ['Area Manager (m/w/d) , München', 'area manager münchen'];
        yield 'Komma am Wort' => ['Erzieher, Vollzeit', 'erzieher vollzeit'];
        yield 'einzelner Schrägstrich (BA)' => ['Software Developer Go / Golang', 'software developer go golang'];
        yield 'Bindestrich im Wort bleibt' => ['Full-Stack-Entwickler', 'full-stack-entwickler'];
        yield 'C++ bleibt' => ['C++ Entwickler (m/w/d)', 'c++ entwickler'];
        yield '.NET bleibt' => ['.NET Developer', '.net developer'];
        yield 'Node.js bleibt' => ['Node.js Entwickler', 'node.js entwickler'];
        yield 'Großbuchstaben und Umlaute' => ['SACHBEARBEITER BÜRO', 'sachbearbeiter büro'];
        yield 'leer' => [' (m/w/d) ', ''];
    }

    #[DataProvider('gleicheStellen')]
    public function testGleicherFingerprint(string $firmaA, string $titelA, string $firmaB, string $titelB): void
    {
        $normalisierung = new Normalisierung();

        self::assertSame(
            $normalisierung->fingerprint($firmaA, $titelA),
            $normalisierung->fingerprint($firmaB, $titelB),
        );
    }

    /**
     * Beispielpaare, die dieselbe Stelle sind. Die mit „BA“ stammen aus `tests/Fixtures/ba/`.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function gleicheStellen(): iterable
    {
        yield 'BA vs. Arbeitnow ohne Rechtsform' => ['Muster GmbH', 'PHP Entwickler (m/w/d)', 'Muster', 'PHP Entwickler'];
        yield 'GmbH & Co. KG vs. GmbH' => ['Muster  GmbH & Co. KG', 'Softwareentwickler (m/w/d)', 'muster gmbh', 'Softwareentwickler (w/m/d)'];
        yield 'Gendersternchen vs. m/w/d' => ['Muster AG', 'Entwickler*in Backend', 'Muster', 'Entwickler (m/w/d) Backend'];
        yield 'Gender-Doppelpunkt vs. all genders' => ['Muster SE', 'Entwickler:in', 'Muster', 'Entwickler (all genders)'];
        yield 'BA: Airbus, Titel mit doppeltem Leerzeichen' => ['Airbus Defence and Space GmbH', 'IT Cloud Engineer  (d/m/w)', 'Airbus Defence and Space', 'IT Cloud Engineer'];
        yield 'BA: AVENDIS, w/m/d vs. m/w/d' => ['AVENDIS GmbH', 'Senior PHP Fullstack Developer (w/m/d)', 'Avendis', 'Senior PHP Fullstack Developer (m/w/d)'];
        yield 'BA: Wink, GmbH & Co. vs. GmbH & Co. KG' => ['Wink Stanzwerkzeuge GmbH & Co.', "Produktionsmitarbeiter (m/w/d)\u{00A0}Montage", 'Wink Stanzwerkzeuge GmbH & Co. KG', 'Produktionsmitarbeiter Montage (m/w/d)'];
        yield 'BA: abgeschnittener Titel vs. vollständiger' => ['MPI für Psych. Klinik', 'Pflegefachkraft (m/w/d) für unsere Tagklinik Transition (junge...', 'MPI für Psych. Klinik', 'Pflegefachkraft (m/w/d) für unsere Tagklinik Transition (junge Erwachsene)'];
        yield 'BA: e. V. vs. e.V.' => ['Schwesternschaft München vom B Roten Kreuz e. V.', 'Pflegedienstleitung (m/w/d)', 'Schwesternschaft München vom B Roten Kreuz e.V.', 'Pflegedienstleitung (w/m/d)'];
        yield 'BA: Gedankenstrich vs. Bindestrich' => ['BWI GmbH', 'Senior Systems Engineer – Business Applications (m/w/d)', 'BWI', 'Senior Systems Engineer - Business Applications'];
        yield 'BA: Klammerzusatz Junior' => ['CHECK24 Services Personal GmbH', '(Junior) PHP Fullstack Entwickler (m/w/d) Mietwagen International', 'Check24 Services Personal', 'PHP Fullstack Entwickler Mietwagen International (m/w/d)'];
        yield 'BA: geschütztes Leerzeichen in der Firma' => ["zeitconcept GmbH Personaldienstleistungen \u{00A0}", 'Technischer Sachbearbeiter (m/w/d)', 'Zeitconcept Personaldienstleistungen GmbH', 'Technischer Sachbearbeiter'];
        yield 'UG (haftungsbeschränkt) vs. UG' => ['Muster UG (haftungsbeschränkt)', 'Fachinformatiker/in', 'Muster UG', 'Fachinformatiker (m/w/d)'];
    }

    #[DataProvider('verschiedeneStellen')]
    public function testVerschiedenerFingerprint(string $firmaA, string $titelA, string $firmaB, string $titelB): void
    {
        $normalisierung = new Normalisierung();

        self::assertNotSame(
            $normalisierung->fingerprint($firmaA, $titelA),
            $normalisierung->fingerprint($firmaB, $titelB),
        );
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function verschiedeneStellen(): iterable
    {
        yield 'andere Firma' => ['Muster GmbH', 'PHP Entwickler', 'Beispiel GmbH', 'PHP Entwickler'];
        yield 'anderer Titel' => ['Muster GmbH', 'PHP Entwickler', 'Muster GmbH', 'Java Entwickler'];
        yield 'C++ vs. C' => ['Muster GmbH', 'C++ Entwickler (m/w/d)', 'Muster GmbH', 'C Entwickler (m/w/d)'];
        yield 'BA: Niederlassungen im Firmennamen' => ['zeitconcept GmbH Landshut', 'Lagerist (m/w/d)', 'zeitconcept GmbH München', 'Lagerist (m/w/d)'];
        yield 'Firma und Titel nicht verwechselbar' => ['Muster Software', 'Entwickler', 'Muster', 'Software Entwickler'];
    }

    public function testFingerprintIstEinSha256Hash(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (new Normalisierung())->fingerprint('Muster GmbH', 'Entwickler (m/w/d)'));
    }
}

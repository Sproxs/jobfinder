<?php

declare(strict_types=1);

namespace App\Tests\Service\Lebenslauf;

use App\Service\Lebenslauf\PdfNichtLesbar;
use App\Service\Lebenslauf\PdfOhneText;
use App\Service\Lebenslauf\PdfTextExtraktion;
use App\Service\Lebenslauf\Textbereinigung;
use PHPUnit\Framework\TestCase;

/**
 * Läuft gegen synthetische PDFs in tests/Fixtures/lebenslauf/ (keine echten Personendaten).
 */
final class PdfTextExtraktionTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/lebenslauf/';

    private PdfTextExtraktion $extraktion;

    protected function setUp(): void
    {
        $this->extraktion = new PdfTextExtraktion(new Textbereinigung());
    }

    public function testLiestDenTextAusEinemPdf(): void
    {
        $text = $this->extraktion->extrahieren(self::FIXTURES.'lebenslauf.pdf');

        self::assertSame(<<<'TEXT'
            Lebenslauf
            Erika Musterfrau
            Softwareentwicklerin, Musterstadt

            Berufserfahrung
            2021 - heute: PHP-Entwicklerin bei der Beispiel GmbH
            Symfony, Doctrine, PostgreSQL, Docker

            Ausbildung
            Fachinformatikerin für Anwendungsentwicklung
            TEXT, $text);
    }

    public function testPdfNurMitBildHatKeinenText(): void
    {
        $this->expectException(PdfOhneText::class);

        $this->extraktion->extrahieren(self::FIXTURES.'gescannt.pdf');
    }

    public function testKaputtesPdfIstNichtLesbar(): void
    {
        $this->expectException(PdfNichtLesbar::class);

        $this->extraktion->extrahieren(self::FIXTURES.'kaputt.pdf');
    }
}

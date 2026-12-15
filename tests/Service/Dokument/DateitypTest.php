<?php

declare(strict_types=1);

namespace App\Tests\Service\Dokument;

use App\Service\Dokument\Dateityp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Dateitypen der Dokumentenablage (Konzept § 4.11, #211): PDF, JPG und PNG, erkannt am Inhalt, nicht an der Endung.
 */
final class DateitypTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function erlaubte(): iterable
    {
        yield 'PDF' => ["%PDF-1.7\n%âãÏÓ\n1 0 obj", 'application/pdf'];
        yield 'PDF 1.4' => ["%PDF-1.4\n", 'application/pdf'];
        yield 'JPG (JFIF)' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF\x00", 'image/jpeg'];
        yield 'JPG (Exif)' => ["\xFF\xD8\xFF\xE1\x00\x10Exif\x00", 'image/jpeg'];
        yield 'PNG' => ["\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR", 'image/png'];
    }

    #[DataProvider('erlaubte')]
    public function testErkenntErlaubteTypenAmInhalt(string $inhalt, string $mimeTyp): void
    {
        self::assertSame($mimeTyp, Dateityp::erkennen($inhalt));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function abgelehnte(): iterable
    {
        yield 'leer' => [''];
        yield 'Text' => ['Hallo Welt'];
        yield 'GIF' => ['GIF89a'];
        yield 'Word (docx, ZIP)' => ["PK\x03\x04\x14\x00\x06\x00"];
        yield 'altes Word' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"];
        yield 'HTML' => ['<!DOCTYPE html><html>'];
        yield 'nur halber PNG-Kopf' => ["\x89PNG"];
        yield 'PDF-Kennung nicht am Anfang' => ["  %PDF-1.7\n"];
    }

    #[DataProvider('abgelehnte')]
    public function testAnderesIstKeinErlaubterTyp(string $inhalt): void
    {
        self::assertNull(Dateityp::erkennen($inhalt));
    }

    public function testEndungPasstZumTyp(): void
    {
        self::assertSame('pdf', Dateityp::endung('application/pdf'));
        self::assertSame('jpg', Dateityp::endung('image/jpeg'));
        self::assertSame('png', Dateityp::endung('image/png'));
    }
}

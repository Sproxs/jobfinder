<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Stellenansicht;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Vermittlerkriterium (Konzept § 4.5, Glossar „Vermittlerstelle“), nur für Suchprofile, die
 * Vermittlerstellen ausschließen: Eine Stelle scheitert, wenn die Quelle sie als Vermittlerstelle
 * kennzeichnet oder ein Vermittler-Textmuster in Beschreibung oder Firma trifft. „Keine Vermittlerstelle“
 * und unbekannt lassen sonst durch.
 *
 * Ein Textmuster trifft am Wortanfang (davor Textanfang oder ein Zeichen, das weder Buchstabe noch Ziffer
 * ist; danach darf das Wort weitergehen), ohne Groß/klein, Mehrwort als Phrase. Leerraum zählt wie bei den
 * Keywords als ein Leerzeichen. Die Muster stehen global in `config/vermittler_textmuster.yaml`.
 */
final class Vermittlerregel
{
    /** @var list<array{muster: string, regex: string}> */
    private readonly array $textmuster;

    /**
     * @param list<string> $textmuster
     */
    public function __construct(
        #[Autowire(param: 'vermittler_textmuster')]
        array $textmuster,
    ) {
        $kompiliert = [];
        foreach ($textmuster as $muster) {
            $vergleichbar = self::vergleichbar($muster);
            if ('' !== $vergleichbar) {
                $kompiliert[] = ['muster' => $muster, 'regex' => '/(?<![\p{L}\p{N}])'.preg_quote($vergleichbar, '/').'/u'];
            }
        }

        $this->textmuster = $kompiliert;
    }

    /**
     * Der Filtergrund, an dem die Stelle scheitert; null = bestanden. Eine Kennzeichnung der Quelle geht
     * einem Textmuster vor.
     */
    public function grund(Stellenansicht $stelle): ?string
    {
        if (true === $stelle->istVermittlerstelle()) {
            return 'Vermittlerstelle (laut Quelle)';
        }

        $muster = (null !== $stelle->getBeschreibung() ? $this->treffendesTextmuster($stelle->getBeschreibung()) : null)
            ?? $this->treffendesTextmuster($stelle->getFirma());

        return null === $muster ? null : \sprintf('Vermittlerstelle (Textmuster „%s“)', $muster);
    }

    /**
     * Das erste Textmuster (wie in der Liste geschrieben), das den Text trifft; null, wenn keins trifft.
     */
    public function treffendesTextmuster(string $text): ?string
    {
        $text = self::vergleichbar($text);

        foreach ($this->textmuster as $eintrag) {
            if (1 === preg_match($eintrag['regex'], $text)) {
                return $eintrag['muster'];
            }
        }

        return null;
    }

    /**
     * Case-Folding und Leerraum, auch geschützte Leerzeichen, als ein Leerzeichen (wie bei der Keywordregel).
     */
    private static function vergleichbar(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_convert_case($text, \MB_CASE_FOLD, 'UTF-8')));
    }
}

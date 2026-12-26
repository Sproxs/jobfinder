<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Der Ort einer Stelle aus einer Mail (Konzept § 4.3, #251), wie LinkedIn ihn nennt: ein Ortsname („München“), mit
 * Bundesland und Land („München, Bayern, Deutschland“), eine reine PLZ („80339“) oder „Deutschland“.
 *
 * „PLZ Ort“ wird wie bei „Stelle hinzufügen“ in PLZ und Label zerlegt, damit der Ort mit demselben Ort aus einer
 * anderen Quelle übereinstimmt; eine reine PLZ bleibt das Label, gesucht wird dann nur sie. Nennt die Mail nur
 * „Deutschland“, ist der Ort unbekannt: Er wird nicht geocodiert, auch nicht beim Nachholen, und die Stelle gilt als
 * im Umkreis (vom PO am 25.12.2026 entschieden, ADR 0003). Ebenso „Home Office“, das Indeed bei Stellen ohne
 * Arbeitsort nennt (#253; Annahme, siehe Konzept § 8).
 */
final readonly class OrtAusMail
{
    /** Angaben, die kein Ort sind: nur das Land oder Home Office (klein geschrieben) */
    private const array KEIN_ORT = ['deutschland', 'home office', 'homeoffice'];

    private function __construct(
        public string $label,
        public ?string $plz,
    ) {
    }

    public static function zerlegen(string $ort): self
    {
        $ort = self::bereinigt($ort);
        if (1 === preg_match('/^(\d{5}) (.+)$/u', $ort, $teile)) {
            return new self($teile[2], $teile[1]);
        }

        return new self($ort, null);
    }

    /**
     * Ob die Angabe nur das Land oder Home Office nennt (Ort unbekannt).
     */
    public static function istUnbekannt(string $ort): bool
    {
        return \in_array(mb_strtolower(self::bereinigt($ort)), self::KEIN_ORT, true);
    }

    private static function bereinigt(string $ort): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $ort));
    }
}

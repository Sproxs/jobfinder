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
 * im Umkreis (vom PO am 25.12.2026 entschieden, ADR 0003). Ebenso „Home Office“ oder „Homeoffice“, wie Indeed es statt
 * eines Orts nennt (vom PO am 26.12.2026 entschieden, #293).
 */
final readonly class OrtAusMail
{
    /** Angaben, die kein Ort sind: nur das Land oder das Homeoffice (klein geschrieben) */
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
     * Ob die Angabe kein Ort ist, sondern nur das Land oder das Homeoffice nennt (Ort unbekannt).
     */
    public static function istUnbekannt(string $ort): bool
    {
        return \in_array(mb_strtolower(self::bereinigt($ort)), self::KEIN_ORT, true);
    }

    /**
     * Ob die Angabe statt eines Orts das Homeoffice nennt („Home Office“, „Homeoffice“; Indeed, #293).
     */
    public static function istHomeoffice(string $ort): bool
    {
        return \in_array(mb_strtolower(self::bereinigt($ort)), ['home office', 'homeoffice'], true);
    }

    private static function bereinigt(string $ort): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $ort));
    }
}

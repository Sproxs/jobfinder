<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Ob eine Anzeige nach Gehaltswunsch oder Startdatum fragt (Konzept § 4.12, „Gehaltswunsch und Startdatum“, #302):
 * feste Regeln ohne LLM, damit die Angaben nur dann an Anthropic gehen, wenn die Anzeige danach fragt.
 *
 * - **Gehaltswunsch:** ein Wort, das schon selbst nach dem Wunsch fragt: „Gehaltsvorstellung“, „Gehaltswunsch“,
 *   „Gehaltserwartung“, „Gehaltsangabe“, „Vergütungsvorstellung“, „Einkommensvorstellung“, „Wunschgehalt“,
 *   „gewünschtes Gehalt“, englisch „salary expectations“. Ein bloßes „Gehalt“ (etwa „attraktives Gehalt“) zählt nicht.
 * - **Startdatum:** „frühestmöglicher Eintritt“ (auch Start, Beginn, Einstieg, „frühester“, „möglicher“), englisch
 *   „earliest start date“, „notice period“, „your availability“; oder „Eintrittstermin“, „Eintrittsdatum“, „Starttermin“,
 *   „Startdatum“, „Einstiegstermin“, „Kündigungsfrist“ oder „Verfügbarkeit“ zusammen mit einer Bitte um Angabe im selben
 *   Absatz („Angabe“, „angeben“, „nennen“, „mitteilen“, „inkl.“, „inklusive“, „einschließlich“, „sowie“). Ohne diese
 *   Bitte nennt die Anzeige meist nur ihren eigenen Termin („Starttermin: 01.03.“) oder meint etwas anderes
 *   („hohe Verfügbarkeit der Systeme“).
 *
 * Im Zweifel fragt die Anzeige nicht: Dann geht die Angabe nicht in den Mailtext, und die zweite KI bekommt
 * „(nicht gefragt)“. Fragt die Anzeige doch, soll die zweite KI das als „Verlangtes fehlt“ melden
 * (prompts/bewerbung-pruefen.md), und die Bewerbung wartet; ob sie das zuverlässig tut, zeigt erst der Probelauf.
 */
final readonly class VerlangteAngaben
{
    private const string GEHALT = '/\b(?:gehalts|verg[üu]tungs|einkommens|lohn|entgelt)(?:vorstellung|wunsch|w[üu]nsche|erwartung|angabe|forderung)|\bwunschgehalt|\bgew[üu]nschte[snmr]?\s+(?:brutto)?(?:jahres)?(?:gehalt|verg[üu]tung|einkommen)|\bsalary\s+(?:expectation|requirement)/iu';

    private const string START_FRUEHESTENS = '/\b(?:fr[üu]hestm[öo]glich|fr[üu]hest|m[öo]glich)e?[nmrs]?\s+(?:eintritt|start|beginn|einstieg|arbeitsbeginn|arbeitsantritt|antritt)|\bearliest\s+(?:possible\s+)?start|\bnotice\s+period|\bavailability\s+date|\byour\s+availability/iu';

    private const string START_BEGRIFF = '/\b(?:eintritts(?:termin|datum|zeitpunkt)|start(?:termin|datum|zeitpunkt)|einstiegs(?:termin|datum)|k[üu]ndigungsfrist|verf[üu]gbarkeit)/iu';

    private const string BITTE_UM_ANGABE = '/\b(?:angabe|angeben|nennen|nennst|nennung|mitteilen|mitteilst|teilen\s+sie\s+uns|teil\s+uns|inkl\b|inklusive|einschlie[ßs]lich|sowie)/iu';

    public function __construct(
        public bool $gehaltswunsch,
        public bool $startdatum,
    ) {
    }

    public static function ausText(?string $text): self
    {
        $gehalt = false;
        $start = false;
        foreach (preg_split('/\R+/u', (string) $text) ?: [] as $absatz) {
            $gehalt = $gehalt || 1 === preg_match(self::GEHALT, $absatz);
            $start = $start
                || 1 === preg_match(self::START_FRUEHESTENS, $absatz)
                || (1 === preg_match(self::START_BEGRIFF, $absatz) && 1 === preg_match(self::BITTE_UM_ANGABE, $absatz));
        }

        return new self($gehalt, $start);
    }
}

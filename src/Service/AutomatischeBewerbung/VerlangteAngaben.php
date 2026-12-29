<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Ob eine Anzeige nach Gehaltswunsch oder Startdatum fragt (Konzept § 4.12, „Gehaltswunsch und Startdatum“, #302):
 * feste Regeln ohne LLM, damit die Angaben nur dann an Anthropic gehen, wenn die Anzeige danach fragt.
 *
 * Geprüft wird Satz für Satz. Eine Nachfrage braucht im selben Satz einen Begriff und eine Bitte:
 *
 * - **Begriff Gehaltswunsch:** ein Wort, das schon selbst nach dem Wunsch fragt: „Gehaltsvorstellung“,
 *   „Gehaltswunsch“, „Gehaltserwartung“, „Gehaltsangabe“, „Vergütungsvorstellung“, „Wunschgehalt“, „gewünschtes Gehalt“,
 *   englisch „salary expectations“. Ein bloßes „Gehalt“ (etwa „attraktives Gehalt“) zählt nie.
 * - **Begriff Startdatum:** „frühestmöglicher Eintritt“ (auch Start, Beginn, Einstieg, „frühester“, „möglicher“),
 *   „Eintrittstermin“, „Eintrittsdatum“, „Starttermin“, „Startdatum“, „Einstiegstermin“, „Kündigungsfrist“, englisch
 *   „start date“, „notice period“; „Verfügbarkeit“ und „availability“ nur direkt nach „Ihre“, „deine“ oder „your“ und
 *   nicht vor „für“, „im“, „for“ und Ähnlichem („Ihre Verfügbarkeit für Rufbereitschaft“).
 * - **Bitte:** eine Anrede („Ihr“, „dein“, „your“), eine Bitte („bitte“, „Angabe“, „nennen“, „mitteilen“, „please“,
 *   „include“, „let us know“, „wann“) oder Bewerbungsunterlagen („Lebenslauf“, „Zeugnisse“, „Unterlagen“,
 *   „Bewerbung“, „CV“).
 *
 * Nicht als Nachfrage zählen:
 * - ein Begriff direkt nach „zum“, „zur“, „ab“, „ab dem“, „per“, „bis“ („Wir suchen zum frühestmöglichen Eintritt“),
 *   vor einem Doppelpunkt oder vor „ist“, „ab“, „zum“, „am“ („Starttermin: 01.03.“, „Ihr Eintrittstermin ab März“):
 *   Das ist der Termin der Firma;
 * - ein ganzer Satz mit einer Floskel der Firma: „bieten“, „entspricht“, „erfüllen“, „zahlen“, „berücksichtigen“,
 *   „abwarten“, „richten uns nach“, „richtet sich“, „nach Ihrer …“, „gemeinsam“, „individuell“, „abstimmen“,
 *   „vereinbaren“, „nach Absprache“, „flexibel“, „ab sofort“, „wählbar“, „im Gespräch“, englisch „offer“, „meet“,
 *   „match“, „respect“, „wait“, „depending on“, „flexible“, „competitive“ („Startdatum flexibel“, „Gerne berücksichtigen wir
 *   Ihre Kündigungsfrist“, „ein Gehalt, das deinen Gehaltsvorstellungen entspricht“).
 * „inkl.“, „sowie“ und Ähnliches sind keine Bitte: Sie stehen ebenso in Aufzählungen der Firma („Vergütung inkl.
 * Urlaubsgeld“, „Stabilität und Verfügbarkeit unserer Systeme sowie …“).
 *
 * Im Zweifel fragt die Anzeige nicht: Dann geht die Angabe nicht in den Mailtext, und die zweite KI bekommt
 * „(nicht gefragt)“. Fragt die Anzeige doch, soll die zweite KI das als „Verlangtes fehlt“ melden
 * (prompts/bewerbung-pruefen.md), und die Bewerbung wartet; ob sie das zuverlässig tut, zeigt erst der Probelauf.
 */
final readonly class VerlangteAngaben
{
    private const string GEHALT = '/\b(?:gehalts|verg[üu]tungs|einkommens|lohn|entgelt)(?:vorstellung|wunsch|w[üu]nsche|erwartung|angabe|forderung)\w*|\bwunschgehalt\w*|\bgew[üu]nschte[snmr]?\s+(?:brutto)?(?:jahres)?(?:gehalt|verg[üu]tung|einkommen)\w*|\bsalary\s+(?:expectation|requirement)s?\b/iu';

    private const string START = '/\b(?:(?:fr[üu]hestm[öo]glich|fr[üu]hest|m[öo]glich)e?[nmrs]?\s+(?:eintritt|start|beginn|einstieg|arbeitsbeginn|arbeitsantritt|antritt)\w*|eintritts(?:termin|datum|zeitpunkt)\w*|start(?:termin|datum|zeitpunkt)\w*|einstiegs(?:termin|datum)\w*|k[üu]ndigungsfrist\w*|(?:earliest\s+(?:possible\s+)?)?start\s+date|notice\s+period|availability\s+date)\b/iu';

    private const string VERFUEGBARKEIT = '/\b(?:ihre?r?|deine?r?|eure?r?|your)\s+(?:[\wäöüß]+\s+)?(?:verf[üu]gbarkeit|availability)\b(?!\s+(?:f[üu]r|im|in|zu|zur|zum|am|an|bei|von|vor|w[äa]hrend|der|des|unserer|for|of|on|at|during|to)\b)/iu';

    /** Der Begriff ist ein Termin der Firma, wenn er direkt danach steht */
    private const string FIRMENTERMIN_DAVOR = '/\b(?:zum|zur|ab|per|bis|ab\s+dem|zu\s+dem|f[üu]r\s+den|zu\s+einem)\s+$/iu';

    /** … oder wenn das direkt dahinter steht */
    private const string FIRMENTERMIN_DANACH = '/^(?:\s*:|\s+(?:ist|w[äa]re|liegt|wird|ab|zum|am|im|is|was)\b)/iu';

    private const string BITTE = '/\b(?:ihr(?:e[nmrs]?)?|dein(?:e[nmrs]?)?|eure?[nmrs]?|your|bitte|angabe|angeben|anzugeben|nenn(?:e|en|st|t|ung)?|mitteilen|mitzuteilen|mitteilst|teilen\s+sie\s+uns|teil\s+uns|verrat\w*|please|include|let\s+us\s+know|tell\s+us|wann|lebenslauf|zeugniss?e?|unterlagen|bewerbung(?:en)?|cv|resume)\b/iu';

    private const string FLOSKEL = '/\b(?:biete[nt]?|entspr(?:icht|echen|echend)|gerecht|erf[üu]ll\w*|zahlen|abwarten|abzuwarten|warten\b[^.]*\bab|ber[üu]cksichtig\w*|respektier\w*|richt(?:en|et)\s+(?:uns|wir\s+uns|sich)|nach\s+(?:ihrer|deiner|eurer)\b|gemeinsam|individuell|abstimmen|stimmen\b[^.]*\bab|vereinbar\w*|absprache|flexibel|ab\s+sofort|w[äa]hlbar|im\s+gespr[äa]ch|[üu]bertreff\w*|offer\w*|meet|match\w*|respect\w*|accommodat\w*|wait\w*|depending\s+on|according\s+to|flexible|competitive)\b/iu';

    /** Abkürzungen, deren Punkt keinen Satz beendet */
    private const string ABKUERZUNG = '/\b(?:inkl|bzw|ggf|evtl|ca|usw|etc|zzgl|bspw|mind|max|min|tel|nr|str|z\.\s?b|u\.\s?a|d\.\s?h|o\.\s?ä)\./iu';

    public function __construct(
        public bool $gehaltswunsch,
        public bool $startdatum,
    ) {
    }

    public static function ausText(?string $text): self
    {
        $gehalt = false;
        $start = false;
        $ohneAbkuerzungen = preg_replace_callback(self::ABKUERZUNG, static fn (array $treffer): string => str_replace('.', '', $treffer[0]), (string) $text) ?? '';
        foreach (preg_split('/\R+|(?<=[.!?])\s+/u', $ohneAbkuerzungen) ?: [] as $satz) {
            if (1 !== preg_match(self::BITTE, $satz) || 1 === preg_match(self::FLOSKEL, $satz)) {
                continue;
            }
            $gehalt = $gehalt || self::fragt(self::GEHALT, $satz);
            $start = $start || self::fragt(self::START, $satz) || self::fragt(self::VERFUEGBARKEIT, $satz);
        }

        return new self($gehalt, $start);
    }

    /**
     * Ob der Begriff im Satz vorkommt, ohne als Termin der Firma dazustehen.
     */
    private static function fragt(string $begriff, string $satz): bool
    {
        preg_match_all($begriff, $satz, $treffer, \PREG_OFFSET_CAPTURE);
        foreach ($treffer[0] as [$wort, $stelle]) {
            if (1 !== preg_match(self::FIRMENTERMIN_DAVOR, substr($satz, 0, $stelle))
                && 1 !== preg_match(self::FIRMENTERMIN_DANACH, substr($satz, $stelle + \strlen($wort)))) {
                return true;
            }
        }

        return false;
    }
}

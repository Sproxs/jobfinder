<?php

declare(strict_types=1);

namespace App\Service\Kandidatenprofil;

/**
 * Warum sich Lebenslauf und Prioritäten gerade nicht speichern lassen (#152). Solange eine Sperre gilt, bleibt
 * Gespeichertes unberührt; der Wohnort lässt sich weiter ändern.
 */
enum KandidatenprofilSperre
{
    /** Ohne gültigen LLM_KEY_SCHLUESSEL lässt sich nichts verschlüsseln */
    case SchluesselFehlt;

    /** Gespeichertes lässt sich nicht entschlüsseln (Server-Schlüssel fehlt oder passt nicht, Wert verfälscht) */
    case NichtEntschluesselbar;

    public function hinweis(): string
    {
        return match ($this) {
            self::SchluesselFehlt => 'Lebenslauf und Prioritäten lassen sich gerade nicht speichern, weil auf diesem Server der Schlüssel LLM_KEY_SCHLUESSEL fehlt. Der Betreiber ergänzt ihn mit bin/wizard-server.sh (README). Bis dahin bleibt alles, wie es gespeichert ist.',
            self::NichtEntschluesselbar => 'Lebenslauf und Prioritäten lassen sich gerade nicht entschlüsseln: Der Server-Schlüssel LLM_KEY_SCHLUESSEL fehlt oder passt nicht zu den gespeicherten Daten. Sie bleiben unverändert gespeichert und werden nicht überschrieben. Bis der Betreiber den Schlüssel korrigiert, lassen sie sich hier weder anzeigen noch ändern, und Treffer werden nicht bewertet.',
        };
    }
}

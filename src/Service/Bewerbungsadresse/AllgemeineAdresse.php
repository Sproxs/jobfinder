<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Eine allgemeine Adresse der Firma (info@, kontakt@, hello@ …) auf ihrer Webseite oder in der Originalanzeige, die der
 * Jobsuchende mit „Übernehmen“ zu seiner eigenen Angabe machen kann (#365, Regel 2, K2). Automatisch geht nichts an sie
 * (E7 aus #327).
 */
final readonly class AllgemeineAdresse
{
    public function __construct(
        public string $adresse,
        /** Die Seite, auf der sie steht */
        public string $seite,
        public Fundort $fundort,
        /** Wie der Fundort heißt, wenn anders als Fundort::bezeichnung() (bei einem Jobportal „in der Anzeige auf …“, #365) */
        public ?string $fundortBezeichnung = null,
    ) {
    }

    /** Wo sie steht, etwa „auf der Webseite der Firma“ oder „in der Anzeige auf get-in-it.de“ (#365, K7) */
    public function wo(): string
    {
        return $this->fundortBezeichnung ?? $this->fundort->bezeichnung();
    }
}

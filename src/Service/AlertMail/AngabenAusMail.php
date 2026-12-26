<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Was der Jobfinder aus einer Mail über eine Stelle aufhebt (Konzept § 4.3, #251, #252): Titel, Firma, Ort und den
 * Link, dazu eine Kennung der Stelle, die von Mail zu Mail gleich bleibt.
 *
 * - **LinkedIn:** der auf die reine Adresse der Stelle gekürzte Link (`link`); die Kennung ist die ID der Stelle.
 * - **StepStone:** Der Link lässt sich ohne Abruf nicht kürzen; er steht als `originalLink` da und wird nur
 *   verschlüsselt gespeichert (vom PO am 24.12.2026 entschieden). Die Kennung ergibt sich aus Firma, Titel und Ort.
 *   Dazu kommen die Orte einzeln, der Ausschnitt (etwa Firmengröße, Anstellungsart, Arbeitszeit) und das Gehalt, wie
 *   die Mail sie nennt.
 */
final readonly class AngabenAusMail
{
    /**
     * @param string            $ort          der Ort, wie die Mail ihn nennt (auch nur eine PLZ, „Deutschland“ oder
     *                                        mehrere Orte in einer Zeile)
     * @param string|null       $link         die reine Adresse der Stelle, ohne persönliche Kennungen; null, wenn sie
     *                                        sich nicht kürzen lässt
     * @param string            $externeId    die Kennung der Stelle beim Portal, von Mail zu Mail gleich
     * @param list<string>|null $orte         die einzelnen Orte; null = der Ort ist genau einer
     * @param list<string>      $ausschnitt   weitere Zeilen der Mail zur Stelle, ohne das Gehalt
     * @param string|null       $gehalt       das Gehalt, wie die Mail es nennt
     * @param string|null       $originalLink der Link aus der Mail samt persönlicher Kennungen; nur verschlüsselt
     *                                        speichern
     */
    public function __construct(
        public string $titel,
        public string $firma,
        public string $ort,
        public ?string $link,
        public string $externeId,
        public ?array $orte = null,
        public array $ausschnitt = [],
        public ?string $gehalt = null,
        public ?string $originalLink = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function orte(): array
    {
        return $this->orte ?? [$this->ort];
    }
}

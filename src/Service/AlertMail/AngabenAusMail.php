<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Arbeitsmodell;
use App\Service\Zuordnung\Normalisierung;

/**
 * Was der Jobfinder aus einer Mail über eine Stelle aufhebt (Konzept § 4.3, #251, #252): Titel, Firma, Ort und den
 * Link, dazu eine Kennung der Stelle, die von Mail zu Mail gleich bleibt.
 *
 * - **LinkedIn:** der auf die reine Adresse der Stelle gekürzte Link (`link`); die Kennung ist die ID der Stelle.
 * - **StepStone:** Der Link lässt sich ohne Abruf nicht kürzen; er steht als `originalLink` da und wird nur
 *   verschlüsselt gespeichert (vom PO am 24.12.2026 entschieden). Die Kennung ergibt sich aus Firma, Titel und Ort.
 *   Dazu kommen die Orte einzeln, der Ausschnitt (etwa Firmengröße, Anstellungsart, Arbeitszeit) und das Gehalt, wie
 *   die Mail sie nennt.
 * - **Indeed:** wie StepStone (#253), mit genau einem Ort je Stelle; für die Kennung wird der Ort bereinigt
 *   (kennungMitBereinigtemOrt()), bei StepStone nicht.
 *
 * Dazu das Arbeitsmodell, wenn die Mail eins nennt (#293); es gilt nur für den Empfänger. Ein Einzelvorschlag von
 * StepStone (#320) nennt außerdem die Beschreibung der Stelle (`beschreibung`) und im HTML-Teil den vollen Titel.
 */
final readonly class AngabenAusMail
{
    /**
     * @param string            $ort           der Ort, wie die Mail ihn nennt (auch nur eine PLZ, „Deutschland“ oder
     *                                         mehrere Orte in einer Zeile)
     * @param string|null       $link          die reine Adresse der Stelle, ohne persönliche Kennungen; null, wenn sie
     *                                         sich nicht kürzen lässt
     * @param string            $externeId     die Kennung der Stelle beim Portal, von Mail zu Mail gleich
     * @param list<string>|null $orte          die einzelnen Orte; null = der Ort ist genau einer
     * @param list<string>      $ausschnitt    weitere Zeilen der Mail zur Stelle, ohne das Gehalt
     * @param string|null       $gehalt        das Gehalt, wie die Mail es nennt
     * @param string|null       $originalLink  der Link aus der Mail samt persönlicher Kennungen; nur verschlüsselt
     *                                         speichern
     * @param Arbeitsmodell     $arbeitsmodell wie die Mail es nennt; unbekannt, wenn sie keins nennt
     * @param string|null       $beschreibung  die Beschreibung der Stelle als reiner Text, wie die Mail sie nennt
     *                                         (Absätze durch leere Zeilen getrennt, ohne Links); null, wenn die Mail
     *                                         nur kurze Angaben nennt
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
        public Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt,
        public ?string $beschreibung = null,
    ) {
    }

    /**
     * Die Kennung einer Stelle aus einer StepStone-Mail (#252): SHA-256 aus normalisierter Firma, normalisiertem Titel
     * und dem klein geschriebenen Ort. Bleibt bewusst so, wie mit #252 eingeführt, damit bestehende StepStone-Anzeigen
     * bei der nächsten Mail wiedergefunden werden (#253).
     */
    public static function kennung(string $firma, string $titel, string $ort): string
    {
        return self::hash($firma, $titel, mb_strtolower($ort));
    }

    /**
     * Die Kennung einer Stelle aus einer Indeed-Mail (#253): wie kennung(), aber mit bereinigtem Ort (siehe
     * ortBereinigt()), weil Indeed denselben Ort in verschiedenen Schreibweisen nennt.
     */
    public static function kennungMitBereinigtemOrt(string $firma, string $titel, string $ort): string
    {
        return self::hash($firma, $titel, self::ortBereinigt($ort));
    }

    private static function hash(string $firma, string $titel, string $ort): string
    {
        $normalisierung = new Normalisierung();

        return hash('sha256', implode("\n", [$normalisierung->firma($firma), $normalisierung->titel($titel), $ort]));
    }

    /**
     * Der Ort für die Kennung bei Indeed: klein geschrieben, ohne PLZ vor einem Ortsnamen, ohne Leerraum und
     * Bindestriche. So ergeben „93049 Regensburg“ und „Regensburg“ oder „Home Office“ und „Homeoffice“ dieselbe
     * Kennung (#253). Eine reine PLZ bleibt stehen; stehen mehrere Orte in einer Zeile, wird jeder bereinigt.
     */
    private static function ortBereinigt(string $ort): string
    {
        $ort = mb_strtolower($ort);
        $ort = (string) preg_replace('/(^|,)\s*\d{5}\s+(?=\S)/u', '$1', $ort);

        return (string) preg_replace('/[\s\-]+/u', '', $ort);
    }

    /**
     * Dieselbe Stelle mit dem Arbeitsmodell.
     */
    public function mitArbeitsmodell(Arbeitsmodell $arbeitsmodell): self
    {
        return new self($this->titel, $this->firma, $this->ort, $this->link, $this->externeId, $this->orte, $this->ausschnitt, $this->gehalt, $this->originalLink, $arbeitsmodell, $this->beschreibung);
    }

    /**
     * @return list<string>
     */
    public function orte(): array
    {
        return $this->orte ?? [$this->ort];
    }
}

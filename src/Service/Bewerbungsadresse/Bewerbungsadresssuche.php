<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Sucht Mailadressen im Anzeigentext und ordnet sie ein (#299, Konzept § 4.12 „Bewerbungsadresse“, Festlegungen 1
 * und 2), ohne LLM und ohne Netz.
 *
 * Gefunden werden gewöhnliche Adressen, Adressen in Markdown-Links (`mailto:`) und verschleierte Schreibweisen wie
 * „name (at) firma.de“, „name[at]firma[dot]de“ oder „name (ät) firma (punkt) de“. Eingeordnet wird nach festen
 * Regeln über die Zeile der Adresse (bei einer Adresse, vor der in ihrer Zeile nur „E-Mail:“ o. Ä. steht, auch über
 * die Zeile davor) und den Absatz:
 * 1. Links zum Teilen der Stelle (`mailto:…?body=…`, „teilen“) dienen einem anderen Zweck.
 * 2. Datenschutz-Adressen (Lokalteil `datenschutz@`, `dsb@`, `privacy@` …) dienen einem anderen Zweck.
 * 3. Steht die Adresse bei Datenschutz oder Barrierefreiheit (Schwerbehinderung, Inklusion), ohne dass dort steht,
 *    man solle die Bewerbung dorthin schicken (ein bloßes „per E-Mail“ genügt nicht): anderer Zweck.
 * 4. Im Impressum (Überschrift „Impressum“, Handelsregister, Amtsgericht, Geschäftsführer …) ohne jeden Hinweis
 *    auf eine Bewerbung (ein bloßes „per E-Mail“ ist keiner): info@, kontakt@ und Ähnliche dienen einem anderen
 *    Zweck, andere sind unklar.
 * 5. Bei Rückfragen („Fragen“, „Auskunft“, „wende dich an“) ohne Aufforderung, etwas dorthin zu schicken („senden“,
 *    „schicken“, „richten“, „Bewerbung an“; ein bloßes „per E-Mail“ genügt nicht): anderer Zweck. Nennt der Satz
 *    Bewerbung und Fragen in einem Atemzug („Bewerbungen und Anfragen bitte an“, „Für Fragen und Bewerbungen:“), gilt
 *    die Adresse dagegen als zum Bewerben; „Anfragen“ allein ist keine Rückfrage.
 * 6. Mit Hinweis auf eine Bewerbung („Bewerbung“, „Unterlagen“, „Lebenslauf“, „senden Sie“ …) oder, wo keine der
 *    Regeln 3 bis 5 greift, einem bloßen „per E-Mail“: zum Bewerben; ebenso mit einem Lokalteil wie `bewerbung@`, `jobs@`, `karriere@`, wenn die Adresse im Satz steht.
 *    Steht sie allein in ihrer Zeile (höchstens mit „E-Mail:“ o. Ä. davor), etwa im Firmenblock unter Anschrift und
 *    Telefon, zählt der Lokalteil allein nicht.
 * 7. Sonst unklar.
 * Nach der Adresse zählt nur der Rest ihres Satzes. Dieselbe Adresse an mehreren Stellen zählt einmal, mit der besten
 * Einordnung. Nennt der Text eine Adresse zum Bewerben, dienen unklare info@, kontakt@ und Ähnliche einem anderen
 * Zweck. Verlangt die Anzeige ausdrücklich das Portal oder ein Formular („ausschließlich über unser Bewerberportal“,
 * „nur noch über unser Bewerberportal“, „keine Bewerbungen per E-Mail“, „Bewerbung bitte nicht per Mail“, „bewerben Sie sich ausschließlich online“;
 * „nur online“ ohne Bewerben im selben Satz zählt nicht), gilt keine Adresse als Bewerbungsadresse.
 */
final readonly class Bewerbungsadresssuche
{
    private const string ADRESSE = '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}/u';

    /** Längste Fundstelle, sonst gekürzt um die Adresse */
    private const int FUNDSTELLE_MAX = 250;

    /** Zeichen vor und nach der Adresse, die für die Einordnung zählen */
    private const int UMFELD_VORHER = 200;
    private const int UMFELD_NACHHER = 60;

    /** @var list<string> */
    private const array PORTAL = [
        '/\b(?:ausschlie(?:ß|ss)lich|nur(?:\s+noch)?)\s+(?:über|ueber|via|per|mit)\s+(?:unser\w*\s+|das\s+|den\s+|die\s+)?(?:online[- ]?)?\w*(?:portal|formular|plattform|karriereseite|button)\b/u',
        // „nur online“ nur beim Bewerben, nicht „Unser Team arbeitet nur online“ oder „Bewerbungsgespräche nur online“
        '/\b(?:bewerb(?:e|en|t|ung|ungen)|bewirb)\b[^.!?]{0,40}?\b(?:ausschlie(?:ß|ss)lich|nur)\s+online\b/u',
        '/\b(?:ausschlie(?:ß|ss)lich|nur)\s+online\b[^.!?]{0,40}?\b(?:bewerb(?:e|en|t|ung|ungen)|bewirb)\b/u',
        '/\bkeine\s+bewerbung(?:en)?\s+(?:per|via|über|ueber)\s+(?:e-?mail|mail)\b/u',
        // „Bewerbung bitte nicht per Mail“, „Unterlagen nicht per E-Mail schicken“, „bitte nicht per E-Mail bewerben“
        '/\b(?:bewerb(?:e|en|t|ung|ungen)|bewirb|unterlagen)\b[^.!?]{0,40}?\bnicht\s+(?:per|via|über|ueber)\s+(?:e-?mail|mail)\b/u',
        '/\bnicht\s+(?:per|via)\s+(?:e-?mail|mail)\s+(?:zu\s+)?(?:bewerb|schick|send)/u',
        '/\bnicht\s+mehr\s+(?:per|via|über|ueber)\s+(?:post\s*(?:\/|oder|und)\s*)?(?:e-?mail|mail)\b/u',
        '/\bbewerbung(?:en)?\s+(?:per|via)\s+(?:e-?mail|mail)\s+(?:können|koennen|werden|nehmen)\s+(?:wir\s+)?(?:leider\s+)?(?:nicht|keine)\b/u',
        '/\bonly\s+(?:via|through|using|on)\s+(?:our|the)\s+[\w\s-]{0,30}?(?:portal|form|website)\b/u',
        '/\b(?:we\s+do\s+not|we\s+don\'t|cannot|can\'t)\s+accept\s+applications\s+(?:via|by)\s+e-?mail\b/u',
    ];

    private const string TEILEN = '/teilen\b|weiterempfehlen|\bshare\b/u';
    private const string DATENSCHUTZ = '/datenschutz|privacy|dsgvo|\bgdpr\b/u';
    private const string BARRIERE = '/barrierefrei|schwerbehind|behinderung|inklusion|accessibility/u';
    private const string IMPRESSUM = '/impressum|handelsregister|registergericht|amtsgericht|\bhrb\b|\bhra\b|ust\.?-?id|umsatzsteuer|geschäftsführ|geschaeftsfuehr|sitz der gesellschaft|vertretungsberechtigt/u';
    private const string RUECKFRAGE = '/\bfragen\b|fragen\?|\bfrage\b|rückfrage|rueckfrage|auskunft|auskünfte|auskuenfte|question|wende dich|wenden sie sich|wendet euch/u';
    /** Bewerbung und Fragen in einem Atemzug („Bewerbungen und Anfragen bitte an“, „Für Fragen und Bewerbungen:“) */
    private const string BEWERBUNG_UND_FRAGEN = '/\b(?:bewerbung(?:en)?|unterlagen)\s+(?:und|oder|sowie|&|\/)\s+(?:an|rück|rueck)?fragen\b|\b(?:an|rück|rueck)?fragen\s+(?:und|oder|sowie|&|\/)\s+(?:\w+\s+)?(?:bewerbung(?:en)?|unterlagen)\b/u';
    private const string BEWERBEN = '/bewerb|unterlagen|lebenslauf|\bcv\b|anschreiben|\bapply\b|application|résumé|\bresume\b/u';
    /** Aufforderung, etwas an die Adresse zu schicken */
    private const string SENDEN_AUFFORDERUNG = '/\b(?:send|senden|sende|sendet|schicken|schick|schicke|schickt|richten|übermitteln|uebermitteln|zukommen|mailen)\b|bewirb dich|bewerben sie sich|bewerbt euch|\bbewerbung(?:en)?\s+(?:bitte\s+)?(?:per\s+e-?mail\s+|per\s+mail\s+)?an\b|unterlagen\s+(?:bitte\s+)?(?:per\s+e-?mail\s+|per\s+mail\s+)?an\b/u';
    /** Dazu der bloße Weg per Mail; er zählt nur als Hinweis auf eine Bewerbung, wo nichts auf einen anderen Zweck deutet (Regel 6) */
    private const string SENDEN = '/\b(?:send|senden|sende|sendet|schicken|schick|schicke|schickt|richten|übermitteln|uebermitteln|zukommen|mailen)\b|bewirb dich|bewerben sie sich|bewerbt euch|per e-?mail|per mail|via e-?mail|by e-?mail|\bbewerbung(?:en)?\s+(?:bitte\s+)?an\b|unterlagen\s+(?:bitte\s+)?an\b/u';

    /** Lokalteile, die nach Datenschutz klingen */
    private const string LOKAL_DATENSCHUTZ = '/^(?:datenschutz|dsb|privacy|dataprotection|data-protection|data\.protection|gdpr|dsgvo)/u';
    /** Lokalteile, die nach Bewerbung klingen */
    private const string LOKAL_BEWERBEN = '/^(?:bewerbung|bewerbungen|bewerber|jobs?|karriere|career|careers|recruiting|recruitment|recruiter|hr|personal|personalabteilung|talent|talents|apply|application|applications|stellen|stellenangebote|ausbildung)(?:[._+-]|$)/u';
    /** Allgemeine Lokalteile, die im Impressum nicht zum Bewerben gedacht sind */
    private const string LOKAL_ALLGEMEIN = '/^(?:info|kontakt|contact|office|mail|post|service|hello|hallo|zentrale|empfang|team)(?:[._+-]|$)/u';
    /** Was vor der Adresse in ihrer Zeile stehen darf, damit die Zeile davor mitzählt */
    private const string NUR_BEZEICHNUNG = '/^[\s\-–*•>#|:\[\]()<]*(?:(?:e-?mail|mail|kontakt|contact|adresse|e-?mail-adresse)\s*:?)?[\s\-–*•>#|:\[\]()<]*$/iu';

    /** Freemail-Anbieter (Festlegung 2), nur die ganze Domain */
    private const array FREEMAIL = [
        'gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'gmx.com', 'gmx.eu', 'web.de',
        't-online.de', 'freenet.de', 'outlook.com', 'outlook.de', 'outlook.at', 'hotmail.com', 'hotmail.de', 'hotmail.at',
        'live.com', 'live.de', 'live.at', 'msn.com', 'yahoo.com', 'yahoo.de', 'yahoo.at', 'ymail.com', 'icloud.com',
        'me.com', 'mac.com', 'aol.com', 'aol.de', 'posteo.de', 'mailbox.org', 'mail.de', 'arcor.de', 'online.de',
        'email.de', 'proton.me', 'protonmail.com', 'aon.at', 'chello.at', 'bluewin.ch',
    ];

    public function imText(?string $text): Adressergebnis
    {
        if (null === $text || '' === trim($text)) {
            return new Adressergebnis([], false);
        }
        $zeilen = preg_split('/\R/u', $text) ?: [];
        $portalVerlangt = $this->portalVerlangt($text);

        /** @var array<string, Adressfund> $funde */
        $funde = [];
        foreach ($zeilen as $nr => $zeile) {
            $entschleiert = self::entschleiern($zeile);
            if (false === preg_match_all(self::ADRESSE, $entschleiert, $treffer, \PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($treffer[0] as [$schreibweise, $byteOffset]) {
                $adresse = mb_strtolower($schreibweise);
                $einordnung = $this->einordnen($adresse, $zeilen, $nr, $entschleiert, $byteOffset, \strlen($schreibweise));
                $bisher = $funde[$adresse] ?? null;
                if (null === $bisher || $einordnung->rang() > $bisher->einordnung->rang()) {
                    $funde[$adresse] = new Adressfund($adresse, $einordnung, self::fundstelle($zeile, $adresse), self::istFreemail($adresse));
                }
            }
        }

        return new Adressergebnis(self::allgemeineNebenBewerbungsadresse(array_values($funde)), $portalVerlangt);
    }

    /**
     * Nennt der Text eine Adresse zum Bewerben, dienen unklare allgemeine Adressen (info@, kontakt@ …) einem anderen
     * Zweck, etwa info@ im Firmenblock unter der Anschrift.
     *
     * @param list<Adressfund> $funde
     *
     * @return list<Adressfund>
     */
    private static function allgemeineNebenBewerbungsadresse(array $funde): array
    {
        $zumBewerben = array_filter($funde, static fn (Adressfund $fund): bool => Adresseinordnung::ZumBewerben === $fund->einordnung);
        if ([] === $zumBewerben) {
            return $funde;
        }

        return array_map(static fn (Adressfund $fund): Adressfund => Adresseinordnung::Unklar === $fund->einordnung
            && 1 === preg_match(self::LOKAL_ALLGEMEIN, substr($fund->adresse, 0, (int) strpos($fund->adresse, '@')))
                ? new Adressfund($fund->adresse, Adresseinordnung::AndererZweck, $fund->fundstelle, $fund->freemail)
                : $fund, $funde);
    }

    public static function istFreemail(string $adresse): bool
    {
        $domain = mb_strtolower(substr($adresse, (int) strrpos($adresse, '@') + 1));

        return \in_array($domain, self::FREEMAIL, true);
    }

    private function portalVerlangt(string $text): bool
    {
        $text = mb_strtolower((string) preg_replace('/\s+/u', ' ', str_replace(['*', '_'], '', $text)));
        foreach (self::PORTAL as $muster) {
            if (1 === preg_match($muster, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $zeilen
     */
    private function einordnen(string $adresse, array $zeilen, int $nr, string $zeile, int $byteOffset, int $laenge): Adresseinordnung
    {
        $lokal = substr($adresse, 0, (int) strpos($adresse, '@'));
        $nachher = substr($zeile, $byteOffset + $laenge);

        // 1. Link zum Teilen: mailto mit Text für die Mail
        if (1 === preg_match('/^[^\s)>\]]*\?[^\s)>]*body=/iu', $nachher) || 1 === preg_match(self::TEILEN, mb_strtolower($zeile))) {
            return Adresseinordnung::AndererZweck;
        }
        // 2. Datenschutz-Adresse
        if (1 === preg_match(self::LOKAL_DATENSCHUTZ, $lokal)) {
            return Adresseinordnung::AndererZweck;
        }

        $umfeld = $this->umfeld($zeilen, $nr, $zeile, $byteOffset, $laenge);
        $senden = 1 === preg_match(self::SENDEN, $umfeld);
        $aufforderung = 1 === preg_match(self::SENDEN_AUFFORDERUNG, $umfeld);
        $bewerbungErwaehnt = $aufforderung || 1 === preg_match(self::BEWERBEN, $umfeld);
        $bewerben = $senden || $bewerbungErwaehnt;

        // 3. Datenschutz oder Barrierefreiheit, ohne Aufforderung zum Schicken (ein bloßes „per E-Mail“ genügt nicht)
        if (!$aufforderung && (1 === preg_match(self::DATENSCHUTZ, $umfeld) || 1 === preg_match(self::BARRIERE, $umfeld))) {
            return Adresseinordnung::AndererZweck;
        }
        // 4. Impressum ohne Hinweis auf eine Bewerbung (ein bloßes „per E-Mail“ ist keiner)
        if (!$bewerbungErwaehnt && 1 === preg_match(self::IMPRESSUM, $this->absatz($zeilen, $nr))) {
            return 1 === preg_match(self::LOKAL_ALLGEMEIN, $lokal) ? Adresseinordnung::AndererZweck : Adresseinordnung::Unklar;
        }
        // 5. Rückfragen ohne Aufforderung zum Schicken und ohne Bewerbung im selben Atemzug
        if (!$aufforderung && 1 !== preg_match(self::BEWERBUNG_UND_FRAGEN, $umfeld) && 1 === preg_match(self::RUECKFRAGE, $umfeld)) {
            return Adresseinordnung::AndererZweck;
        }
        // 6. Hinweis auf eine Bewerbung oder Lokalteil wie bewerbung@, wenn die Adresse im Satz steht
        $alleinInZeile = 1 === preg_match(self::NUR_BEZEICHNUNG, str_ireplace('mailto:', '', substr($zeile, 0, $byteOffset)));
        if ($bewerben || (!$alleinInZeile && 1 === preg_match(self::LOKAL_BEWERBEN, $lokal))) {
            return Adresseinordnung::ZumBewerben;
        }

        return Adresseinordnung::Unklar;
    }

    /**
     * Text vor der Adresse in ihrer Zeile und der Rest ihres Satzes, in Kleinbuchstaben. Steht vor der Adresse nur eine
     * Bezeichnung wie „E-Mail:“, zählt die letzte nicht leere Zeile davor mit.
     *
     * @param list<string> $zeilen
     */
    private function umfeld(array $zeilen, int $nr, string $zeile, int $byteOffset, int $laenge): string
    {
        $vorher = substr($zeile, 0, $byteOffset);
        $nachher = mb_substr(substr($zeile, $byteOffset + $laenge), 0, self::UMFELD_NACHHER);
        $nachher = (string) preg_replace('/[.!?](?:\s.*)?$/su', '', $nachher);
        $umfeld = mb_substr($vorher, -self::UMFELD_VORHER).' '.$nachher;
        $bezeichnung = str_ireplace('mailto:', '', $vorher);
        if (1 === preg_match(self::NUR_BEZEICHNUNG, $bezeichnung)) {
            for ($i = $nr - 1; $i >= 0; --$i) {
                if ('' !== trim($zeilen[$i])) {
                    $umfeld = mb_substr(self::entschleiern($zeilen[$i]), -self::UMFELD_VORHER).' '.$umfeld;
                    break;
                }
            }
        }

        return mb_strtolower($umfeld);
    }

    /**
     * Der Absatz bis zur Zeile der Adresse: zurück bis zur letzten Leerzeile oder Überschrift (diese eingeschlossen),
     * höchstens 8 Zeilen, in Kleinbuchstaben.
     *
     * @param list<string> $zeilen
     */
    private function absatz(array $zeilen, int $nr): string
    {
        $absatz = [];
        for ($i = $nr; $i >= 0 && $i > $nr - 8; --$i) {
            $zeile = trim($zeilen[$i]);
            if ('' === $zeile && $i < $nr) {
                break;
            }
            $absatz[] = $zeile;
            if (str_starts_with($zeile, '#')) {
                break;
            }
        }

        return mb_strtolower(implode("\n", array_reverse($absatz)));
    }

    /**
     * Löst „(at)“, „[at]“, „{at}“, „(ät)“, „(dot)“, „[punkt]“ und Leerzeichen um ein @ auf.
     */
    private static function entschleiern(string $zeile): string
    {
        $zeile = (string) preg_replace('/\s*[(\[{<]\s*(?:at|ät|@)\s*[)\]}>]\s*/iu', '@', $zeile);
        $zeile = (string) preg_replace('/\s*[(\[{<]\s*(?:dot|punkt)\s*[)\]}>]\s*/iu', '.', $zeile);

        return (string) preg_replace('/(?<=[\p{L}\p{N}._%+-])(?:\s+@\s*|\s*@\s+)(?=[\p{L}\p{N}])/u', '@', $zeile);
    }

    /**
     * Die Zeile ohne Leerraum am Rand; ist sie lang, ein Ausschnitt um die Adresse (gefunden über den Lokalteil, auch
     * in verschleierter Schreibweise).
     */
    private static function fundstelle(string $zeile, string $adresse): string
    {
        $zeile = trim((string) preg_replace('/\s+/u', ' ', $zeile));
        if (mb_strlen($zeile) <= self::FUNDSTELLE_MAX) {
            return $zeile;
        }
        $lokal = substr($adresse, 0, (int) strpos($adresse, '@'));
        $position = mb_stripos($zeile, $lokal);
        $position = false === $position ? 0 : $position;
        $start = max(0, $position - intdiv(self::FUNDSTELLE_MAX, 2));
        $ausschnitt = mb_substr($zeile, $start, self::FUNDSTELLE_MAX - 2);

        return ($start > 0 ? '…' : '').$ausschnitt.($start + self::FUNDSTELLE_MAX - 2 < mb_strlen($zeile) ? '…' : '');
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Sucht Mailadressen im Anzeigentext und ordnet sie ein (#299, Konzept § 4.12 „Bewerbungsadresse“, Festlegungen 1
 * und 2), ohne LLM und ohne Netz.
 *
 * Gefunden werden gewöhnliche Adressen, Adressen in Markdown-Links (`mailto:`) und verschleierte Schreibweisen wie
 * „name (at) firma.de“, „name[at]firma[dot]de“ oder „name (ät) firma (punkt) de“.
 *
 * Eingeordnet wird vorsichtig: Im Zweifel ist eine Adresse unklar oder dient einem anderen Zweck. Maßgeblich ist ihr
 * **Satz**: in ihrer Zeile vom letzten Satzende („.“, „!“, „?“; nicht nach Abkürzungen wie „Dr.“ oder „z. B.“) bis
 * zum nächsten. Steht vor ihr im selben Satz schon eine andere Adresse, beginnt ihr Teil erst danach; folgt eine,
 * endet er am nächsten Komma davor. Steht vor der Adresse in ihrer Zeile nur „E-Mail:“ o. Ä., gehört der letzte
 * Satz der Zeile davor dazu, sofern diese nicht mit einem Satzende schließt.
 * 1. Links zum Teilen der Stelle (`mailto:…?body=…`, „teilen“) dienen einem anderen Zweck.
 * 2. Datenschutz-Adressen (Lokalteil `datenschutz@`, `dsb@`, `privacy@` …) dienen einem anderen Zweck.
 * 3. Zum Bewerben ist eine Adresse nur, wenn ihr Satz klar sagt, dass die Bewerbung oder die Unterlagen dorthin
 *    gehen: „Bewerbung“, „Unterlagen“, „Lebenslauf“ zusammen mit „senden“, „schicken“, „richten“ …; „Bewerbung …
 *    an“ oder „Bewerbung:“ direkt vor der Adresse; „bewirb dich“, „bewerben Sie sich“, „jetzt bewerben“; oder
 *    Bewerbung und Fragen in einem Atemzug („Bewerbungen und Anfragen bitte an“, „Für Fragen und Bewerbungen:“).
 *    Ein bloßes „per E-Mail“, „Kontakt“, ein Lokalteil wie `bewerbung@` oder ein Wort wie „Bewerbungsprozess“
 *    genügen nicht. Auch dann nicht zum Bewerben, wenn der Satz Rückfragen („Fragen“, „Auskunft“, „wende dich an“;
 *    „Anfragen“ allein zählt nicht) oder Datenschutz nennt, Barrierefreiheit (außer bei „Bewerbung … an“ direkt vor
 *    der Adresse) oder einen anderen Weg (Portal, Formular, online, Button, Website …), außer mit „oder“, „sondern“,
 *    „alternativ“, „auch“. Ebenso nicht, wenn der Satz verneint, ersetzt oder vorbehält („nicht an“, „keine
 *    Bewerbungen an“, „unerwünscht“, „ausgeschlossen“, „statt“, „ehemals“, „nur nach Absprache“, „do not“) oder
 *    Bewerbungen von anderen meint (Vermittler, Agenturen, interne, Initiativbewerbungen); steht vor der Adresse
 *    „sondern“, zählt nur, was danach kommt. Harmlos sind „zögern Sie nicht“, „kein Anschreiben nötig“, „kein
 *    Problem“, „keine Anrufe“, „statt per Post“, „nicht nur“ und Wörter in Adressen und Links.
 * 4. Nennt ihr Satz Rückfragen, Datenschutz oder Barrierefreiheit: anderer Zweck.
 * 5. Im Impressum (Überschrift „Impressum“, Handelsregister, Amtsgericht, Geschäftsführer …): info@, kontakt@ und
 *    Ähnliche dienen einem anderen Zweck, andere sind unklar.
 * 6. Nennt das Umfeld (die Zeile bis zu 200 Zeichen vor der Adresse, bei „E-Mail:“ auch die Zeile davor)
 *    Rückfragen, Datenschutz oder Barrierefreiheit: anderer Zweck.
 * 7. Sonst unklar.
 * Dieselbe Adresse an mehreren Stellen zählt einmal, mit der besten Einordnung. Nennt der Text eine Adresse zum
 * Bewerben, dienen unklare info@, kontakt@ und Ähnliche einem anderen Zweck. Verlangt die Anzeige ausdrücklich das
 * Portal oder ein Formular („ausschließlich über unser Bewerberportal“, „nur noch über unser Bewerberportal“, „keine
 * Bewerbungen per E-Mail“, „Bewerbung bitte nicht per Mail“, „bewerben Sie sich ausschließlich online“; „nur online“
 * ohne Bewerben im selben Satz zählt nicht, „nicht nur“ und „nicht ausschließlich“ nie), gilt keine Adresse als
 * Bewerbungsadresse.
 */
final readonly class Bewerbungsadresssuche
{
    private const string ADRESSE = '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}/u';

    /** Längste Fundstelle, sonst gekürzt um die Adresse */
    private const int FUNDSTELLE_MAX = 250;

    /** Zeichen vor und nach der Adresse, die für die Einordnung zählen */
    private const int UMFELD_VORHER = 200;
    private const int UMFELD_NACHHER = 60;

    /** Nicht leere Zeilen vor der Adresse, in denen nieZumBewerben() nach Datenschutz oder Teilen sucht */
    private const int BLOCK_ZEILEN = 8;

    /** @var list<string> */
    private const array PORTAL = [
        '/(?<!nicht\s)\b(?:ausschlie(?:ß|ss)lich|nur(?:\s+noch)?)\s+(?:über|ueber|via|per|mit)\s+(?:unser\w*\s+|das\s+|den\s+|die\s+)?(?:online[- ]?)?\w*(?:portal|formular|plattform|karriereseite|button)\b/u',
        // „nur online“ nur beim Bewerben, nicht „Unser Team arbeitet nur online“ oder „Bewerbungsgespräche nur online“
        '/\b(?:bewerb(?:e|en|t|ung|ungen)|bewirb)\b[^.!?]{0,40}?(?<!nicht\s)\b(?:ausschlie(?:ß|ss)lich|nur)\s+online\b/u',
        '/(?<!nicht\s)\b(?:ausschlie(?:ß|ss)lich|nur)\s+online\b[^.!?]{0,40}?\b(?:bewerb(?:e|en|t|ung|ungen)|bewirb)\b/u',
        '/\bkeine\s+bewerbung(?:en)?\s+(?:per|via|über|ueber)\s+(?:e-?mail|mail)\b/u',
        // „Bewerbung bitte nicht per Mail“, „Unterlagen nicht per E-Mail schicken“, „bitte nicht per E-Mail bewerben“
        '/\b(?:bewerb(?:e|en|t|ung|ungen)|bewirb|unterlagen)\b[^.!?]{0,40}?\bnicht\s+(?:per|via|über|ueber)\s+(?:e-?mail|mail)\b/u',
        '/\bnicht\s+(?:per|via)\s+(?:e-?mail|mail)\s+(?:zu\s+)?(?:bewerb|schick|send)/u',
        '/\bnicht\s+mehr\s+(?:per|via|über|ueber)\s+(?:post\s*(?:\/|oder|und)\s*)?(?:e-?mail|mail)\b/u',
        '/\bbewerbung(?:en)?\s+(?:per|via)\s+(?:e-?mail|mail)\s+(?:können|koennen|werden|nehmen)\s+(?:wir\s+)?(?:leider\s+)?(?:nicht|keine)\b/u',
        '/(?<!not\s)\bonly\s+(?:via|through|using|on)\s+(?:our|the)\s+[\w\s-]{0,30}?(?:portal|form|website)\b/u',
        '/\b(?:we\s+do\s+not|we\s+don\'t|cannot|can\'t)\s+accept\s+applications\s+(?:via|by)\s+e-?mail\b/u',
    ];

    /** „teilen“ in der Zeile der Adresse (auch für Adresstext, #363) */
    public const string TEILEN = '/teilen\b|weiterempfehlen|\bshare\b/u';
    /**
     * Teilen der Stelle in einer Zeile vor der Adresse: „Stelle teilen“, „Diese Anzeige weiterempfehlen“, „Teilen:“,
     * „Jetzt teilen“, „Share“; nicht „mitteilen“ oder „Wir teilen unsere Begeisterung“.
     */
    private const string TEILEN_DAVOR = '/\b(?:stelle|anzeige|job|stellenangebot|stellenanzeige|jobangebot)\w*\b[^.!?]{0,40}?\b(?:teilen|weiterempfehlen|weiterleiten)\b|^[\W_]*(?:jetzt\s+)?teilen\b|\bteilen[\W_]*$|weiterempfehlen|\bshare\b/u';
    private const string DATENSCHUTZ = '/datenschutz|privacy|dsgvo|\bgdpr\b/u';
    private const string BARRIERE = '/barrierefrei|schwerbehind|behinderung|inklusion|accessibility/u';
    private const string IMPRESSUM = '/impressum|handelsregister|registergericht|amtsgericht|\bhrb\b|\bhra\b|ust\.?-?id|umsatzsteuer|geschäftsführ|geschaeftsfuehr|sitz der gesellschaft|vertretungsberechtigt/u';
    private const string RUECKFRAGE = '/\bfragen\b|\bfrage\b|rückfrage|rueckfrage|auskunft|auskünfte|auskuenfte|question|wende dich|wenden sie sich|wendet euch/u';
    /** Bewerbung und Fragen in einem Atemzug („Bewerbungen und Anfragen bitte an“, „Für Fragen und Bewerbungen:“) */
    private const string BEWERBUNG_UND_FRAGEN = '/\b(?:bewerbung(?:en)?|unterlagen)\s+(?:und|oder|sowie|&|\/)\s+(?:\w+\s+){0,2}(?:an|rück|rueck)?fragen\b|\b(?:an|rück|rueck)?fragen\s+(?:und|oder|sowie|&|\/)\s+(?:\w+\s+){0,2}(?:bewerbung(?:en)?|unterlagen)\b/u';
    /** Was geschickt wird: die Bewerbung selbst, nicht „Bewerbungsprozess“ oder „Bewerbungsverfahren“ */
    private const string BEWERBUNG = '/\b(?:bewerbung(?:en)?|bewerbungsunterlagen|unterlagen|bewerbungsmappe|lebenslauf|cv|applications?|résumé|resume)\b/u';
    /** Aufforderung zum Schicken */
    private const string SENDEN = '/\b(?:send\w*|schick\w*|richte|richten|richtet|übermittel\w*|uebermittel\w*|zukommen|mailen|mailt|maile|e-?mailen|einreichen|reichen\s+sie|reiche)\b/u';
    /** „Bewerbung … an“ oder „Bewerbung:“ direkt vor der Adresse */
    private const string BEWERBUNG_AN = '/\b(?:bewerbung(?:en)?|bewerbungsunterlagen|unterlagen|bewerbungsmappe|lebenslauf|cv|applications?)\b[^.!?]{0,50}?(?:\san|\sto|:)\s*[\[*<(_\s]*$/u';
    /** „Bewerbung bitte per E-Mail unter“ direkt vor der Adresse */
    private const string BEWERBUNG_UNTER = '/\b(?:bewerbung(?:en)?|bewerbungsunterlagen|unterlagen)\s+(?:(?:bitte|gerne|gern|per|via|e-?mail|mail)\s+)*(?:unter|bei)\s*:?\s*[\[*<(_\s]*$/u';
    /** Aufforderung, sich zu bewerben */
    private const string BEWERBEN = '/\bbewirb\b|\bbewirbst\b|\bbewerbt\s+euch\b|\bbewerben\s+sie\b|\bsie\s+sich\s+(?:\w+\s+){0,4}bewerben\b|\bdich\s+(?:\w+\s+){0,4}bewerben\b|\bjetzt\s+bewerben\b|\bbewerben\s*:|\bbewerben\s+(?:per|via|unter|bei)\b|\bapply\b/u';
    /** Ein anderer Weg zum Bewerben im selben Satz */
    private const string ANDERER_WEG = '/\b(?:\w*portal\w*|\w*formular\w*|online|button|schaltfläche|website|webseite|homepage|karriereseite|plattform|link|xing|linkedin|form)\b/u';
    /** … außer die Mail ist ausdrücklich ein weiterer Weg */
    private const string AUCH_MAIL = '/\b(?:oder|sondern|alternativ|wahlweise|auch)\b/u';
    /**
     * Verneinung, Ersatz oder Vorbehalt im Satz: „nicht an“, „keine … an“, „unerwünscht“, „ausgeschlossen“, „sehen
     * Sie von … ab“, „statt“, „ehemals“, „nur nach Absprache“, „do not“.
     */
    private const string VERNEINUNG = '/\b(?:nicht|kein\w*|nie|niemals|keinesfalls|unerwünscht|unerwuenscht|unzulässig|unzulaessig|ausgeschlossen|abzusehen|absehen|verzicht\w*|statt|anstatt|anstelle|stattdessen|ehemal\w*|veraltet\w*|not|no|never|don\'t|doesn\'t|won\'t|cannot|can\'t|ignored?|excluded)\b|\b(?:sehen\s+sie|sieh|seht)\s+(?:\w+\s+){0,3}von\b|\bins\s+leere\b|\bnur\s+nach\s+(?:vorheriger\s+)?(?:absprache|rücksprache|ruecksprache|aufforderung|vereinbarung)\b/u';
    /**
     * … außer sie ist harmlos: „zögern Sie nicht“, „vergiss nicht“, „kein Anschreiben nötig“, „kein Problem“, „keine
     * Anrufe“, „keine Papierbewerbungen“, „statt per Post“, „nicht nur“.
     */
    private const string HARMLOSE_VERNEINUNG = '/\b(?:zöger|zoeger|vergiss|vergesst|vergessen)\w*\s+(?:sie\s+|du\s+|ihr\s+)?nicht\b|\bnicht\s+(?:zu\s+)?(?:zöger|zoeger|vergess)\w*|\bkein\w*\s+(?:\w+\s+)?(?:anschreiben|motivationsschreiben|deckblatt|(?:bewerbungs)?fotos?|lichtbild|zeugnisse?|sorge|angst|scheu|problem|anrufe?|telefon\w*|papierbewerbung\w*|postbewerbung\w*|bewerbungsmappen?|erfahrung|vorkenntnisse)\b|\b(?:anschreiben|motivationsschreiben|deckblatt|foto|lichtbild)\b[^.!?,;]{0,30}?\bnicht\b|\b(?:an)?statt\s+(?:\w+\s+){0,3}(?:per\s+post|post\w*|papier\w*|anruf\w*|telefon\w*|anschreiben\w*)\b|\banstelle\s+(?:\w+\s+){0,3}(?:per\s+post|post\w*|papier\w*|anruf\w*|telefon\w*|anschreiben\w*)\b|\bnicht\s+nur\b/u';
    /** Was nach „sondern“ kommt, gilt statt des Verneinten davor */
    private const string SONDERN = '/\bsondern\b/u';
    /** Bewerbungen von Vermittlern, interne Bewerbungen und Initiativbewerbungen sind nicht die Bewerbung auf die Anzeige */
    private const string ANDERE_BEWERBER = '/vermittler|personaldienstleister|headhunter|personalagentur|\bagenturen\b|\bagencies\b|\bintern(?:e|en|er|es)\b|initiativ/u';
    /** Adressen und Links im Satz, die für Verneinung und andere Bewerber nicht zählen („no-reply@…“, „mailto:…“) */
    private const string ADRESSE_ODER_LINK = '/\S*@\S*|\b(?:https?|mailto):\S*/u';
    /** Abkürzungen, nach denen ein Punkt kein Satzende ist */
    private const string ABKUERZUNG = '/(?:^|[^\p{L}])(?:\p{L}|dr|fr|frl|hr|hrn|prof|bzw|ggf|inkl|ca|nr|tel|evtl|str|st|vgl|zzgl|bspw|mind|max|min|abs|mobil)$/iu';
    /** Zwischen einer Adresse und der nächsten nur das Linkziel eines Markdown-Links */
    private const string LINKZIEL = '/^[*_]*\]\s*\(\s*<?\s*(?:mailto:|https?:\/\/(?:mailto:)?)?\s*$/iu';

    /** Lokalteile, die nach Datenschutz klingen */
    private const string LOKAL_DATENSCHUTZ = '/^(?:datenschutz|dsb|privacy|dataprotection|data-protection|data\.protection|gdpr|dsgvo)/u';
    /** Lokalteile von Bewerbungs- und Personaladressen (K5, #364) */
    private const string LOKAL_PERSONAL = '/^(?:jobs?|karriere|careers?|bewerbung\w*|bewerber\w*|recruiting|recruitment|recruiter|personal\w*|hr|human[._-]?resources|talent\w*|applications?|stellen\w*)(?:[._+-]|$)/u';
    /** Fachliche Fragen zur Stelle: Dafür zählt eine Personaladresse nicht (K5, #364) */
    private const string FACHLICH = '/fachlich|inhaltlich|zu den aufgaben|zum aufgabengebiet|zur tätigkeit|zur taetigkeit/u';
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
        return $this->suchen($text, false);
    }

    /**
     * @param bool $seite eine abgerufene Seite der Firma (#364): mit Überschrift und Umgebung je Adresse, und Bewerbungs-
     *                    oder Personaladressen nur für Fragen zur Bewerbung sind unklar statt anderer Zweck (K5)
     */
    private function suchen(?string $text, bool $seite): Adressergebnis
    {
        if (null === $text || '' === trim($text)) {
            return new Adressergebnis([], false);
        }
        $zeilen = preg_split('/\R/u', $text) ?: [];
        $portalVerlangt = self::verlangtPortal($text);

        /** @var array<string, Adressfund> $funde */
        $funde = [];
        foreach ($zeilen as $nr => $zeile) {
            $entschleiert = self::entschleiern($zeile);
            if (false === preg_match_all(self::ADRESSE, $entschleiert, $treffer, \PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($treffer[0] as [$schreibweise, $byteOffset]) {
                $adresse = mb_strtolower($schreibweise);
                $einordnung = $this->einordnen($adresse, $zeilen, $nr, $entschleiert, $byteOffset, \strlen($schreibweise), $seite);
                $bisher = $funde[$adresse] ?? null;
                if (null === $bisher || $einordnung->rang() > $bisher->einordnung->rang()) {
                    $funde[$adresse] = $seite
                        ? new Adressfund($adresse, $einordnung, self::fundstelle($zeile, $adresse), self::istFreemail($adresse), ueberschrift: self::ueberschrift($zeilen, $nr), davor: self::davor($zeilen, $nr), danach: self::danach($zeilen, $nr))
                        : new Adressfund($adresse, $einordnung, self::fundstelle($zeile, $adresse), self::istFreemail($adresse));
                }
            }
        }

        return new Adressergebnis(self::allgemeineNebenBewerbungsadresse(array_values($funde)), $portalVerlangt);
    }

    /**
     * Die Adressen einer abgerufenen Seite (Originalanzeige, Webseite der Firma, #363): wie im Text, „Portal verlangt“
     * aber auch durch Links, die nicht im Text stehen (Adresstext::$portalVerlangt). Seit #364 je Adresse mit Überschrift
     * des Abschnitts und höchstens Adressfund::UMGEBUNG_MAX Zeichen vor und nach ihrer Zeile für die Auswahl durch die KI
     * (Regel 3), und eine Bewerbungs- oder Personaladresse (jobs@, karriere@, bewerbung@, recruiting@, personal@ …), die
     * die Seite nur für Fragen zur Bewerbung oder Stelle nennt, ist unklar statt anderer Zweck, damit die KI sie wählen
     * darf (Regel 4, K5); nicht bei fachlichen Fragen, Datenschutz, Barrierefreiheit oder Verneinung.
     */
    public function imAdresstext(Adresstext $text): Adressergebnis
    {
        $ergebnis = $this->suchen($text->text, true);

        return $text->portalVerlangt && !$ergebnis->portalVerlangt ? new Adressergebnis($ergebnis->funde, true, $ergebnis->bewerbungslink) : $ergebnis;
    }

    /**
     * Adressen des Texts, die nie eine Bewerbungsadresse sein können, gleich was eine KI sagt (#326, F2): Links zum Teilen
     * der Stelle und Datenschutz-Adressen. Erkannt am Lokalteil (`datenschutz@`, `dsb@` …), an `mailto:…?body=`, an
     * Datenschutz im Satz der Adresse, an „teilen“ in ihrer Zeile oder an Datenschutz oder Teilen davor in ihrem Block
     * (siehe zweckDavor()). Rückfragen gehören nicht dazu, denn eine Person aus dem Recruiting, die als Kontakt genannt
     * ist, kann die Bewerbungsadresse sein (E8).
     *
     * @return list<string> in Kleinbuchstaben
     */
    public function nieZumBewerben(string $text): array
    {
        $zeilen = preg_split('/\R/u', $text) ?: [];
        $nie = [];
        foreach ($zeilen as $nr => $zeile) {
            $entschleiert = self::entschleiern($zeile);
            if (false === preg_match_all(self::ADRESSE, $entschleiert, $treffer, \PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($treffer[0] as [$schreibweise, $byteOffset]) {
                $adresse = mb_strtolower($schreibweise);
                $nachher = substr($entschleiert, $byteOffset + \strlen($schreibweise));
                [, $satz] = $this->satz($zeilen, $nr, $entschleiert, $byteOffset, \strlen($schreibweise));
                if (1 === preg_match('/^[^\s)>\]]*\?[^\s)>]*body=/iu', $nachher) || 1 === preg_match(self::TEILEN, mb_strtolower($entschleiert))
                    || 1 === preg_match(self::LOKAL_DATENSCHUTZ, substr($adresse, 0, (int) strpos($adresse, '@')))
                    || 1 === preg_match(self::DATENSCHUTZ, $satz)
                    || $this->zweckDavor($zeilen, $nr, $adresse, substr($entschleiert, 0, $byteOffset))) {
                    $nie[$adresse] = true;
                }
            }
        }

        return array_keys($nie);
    }

    /**
     * Nennt eine Zeile vor der Adresse in ihrem Block Datenschutz oder das Teilen der Stelle, etwa „Bei Fragen zum
     * Datenschutz wenden Sie sich an:“ oder die Überschrift „Datenschutzbeauftragter“ über Name und Adresse?
     *
     * Geprüft wird Zeile für Zeile nach oben, die nächste zuerst, höchstens BLOCK_ZEILEN nicht leere Zeilen. Schluss
     * ist, ohne Treffer, an einer Zeile, die zum Bewerben einleitet („Bewerbung“, „Unterlagen“, „bewerben Sie sich“ …;
     * auch schon vor der Adresse in ihrer Zeile), an einer Zeile mit einer anderen Adresse (auch vor der Adresse in
     * ihrer Zeile) und nach einer Markdown-Überschrift („#“). An einer Leerzeile geht es nur weiter, wenn die nächste
     * nicht leere Zeile davor eine Überschrift ist (Markdown, ganz fett oder höchstens vier Wörter ohne Satzzeichen;
     * nur diese Zeile zählt dann noch) oder mit einem Doppelpunkt einleitet (dann weiter wie im Block).
     *
     * @param list<string> $zeilen
     */
    private function zweckDavor(array $zeilen, int $nr, string $adresse, string $vorher): bool
    {
        $vorher = mb_strtolower($vorher);
        if (1 === preg_match(self::ADRESSE, $vorher) || 1 === preg_match(self::BEWERBUNG, $vorher) || 1 === preg_match(self::BEWERBEN, $vorher)) {
            return false;
        }
        $geprueft = 0;
        $nurDieseZeile = false;
        for ($i = $nr - 1; $i >= 0 && $geprueft < self::BLOCK_ZEILEN; --$i) {
            $zeile = trim(self::entschleiern($zeilen[$i]));
            if ('' === $zeile) {
                $j = $i - 1;
                while ($j >= 0 && '' === trim($zeilen[$j])) {
                    --$j;
                }
                if ($j < 0) {
                    return false;
                }
                $davor = trim(self::entschleiern($zeilen[$j]));
                $ueberschrift = self::istUeberschrift($davor);
                if (!$ueberschrift && !str_ends_with($davor, ':')) {
                    return false;
                }
                $nurDieseZeile = $ueberschrift;
                $i = $j + 1;
                continue;
            }
            ++$geprueft;
            $klein = mb_strtolower($zeile);
            if (false !== preg_match_all(self::ADRESSE, $klein, $andere) && [] !== array_diff($andere[0], [$adresse])) {
                return false;
            }
            if (1 === preg_match(self::DATENSCHUTZ, $klein) || 1 === preg_match(self::TEILEN_DAVOR, $klein)) {
                return true;
            }
            if ($nurDieseZeile || str_starts_with($zeile, '#') || 1 === preg_match(self::BEWERBUNG, $klein) || 1 === preg_match(self::BEWERBEN, $klein)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Markdown-Überschrift, ganz fette Zeile oder kurze Zeile (höchstens vier Wörter) ohne Satzzeichen und Adresse.
     */
    private static function istUeberschrift(string $zeile): bool
    {
        if (str_starts_with($zeile, '#') || 1 === preg_match('/^(?:\*\*|__)[^*_]+(?:\*\*|__)\s*:?$/u', $zeile)) {
            return true;
        }

        return 1 !== preg_match('/[.!?…,;@]/u', $zeile) && (int) preg_match_all('/[\p{L}\p{N}]+/u', $zeile) <= 4;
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
                ? $fund->mitEinordnung(Adresseinordnung::AndererZweck)
                : $fund, $funde);
    }

    /**
     * Ob eine Adresse von einer Seite der Firma eine allgemeine ist, die der Jobsuchende übernehmen kann (#365, K2):
     * info@, kontakt@, hello@ und Ähnliche, nicht für Datenschutz (in ihrer Zeile oder der Überschrift ihres Abschnitts)
     * und nicht zum Teilen der Stelle.
     */
    public function istAllgemeineAdresse(Adressfund $fund): bool
    {
        $lokal = substr($fund->adresse, 0, (int) strpos($fund->adresse, '@'));
        if (1 !== preg_match(self::LOKAL_ALLGEMEIN, $lokal)
            || 1 === preg_match(self::DATENSCHUTZ, mb_strtolower($fund->fundstelle.' '.$fund->ueberschrift))) {
            return false;
        }

        return !\in_array($fund->adresse, $this->nieZumBewerben($fund->fundstelle), true);
    }

    public static function istFreemail(string $adresse): bool
    {
        $domain = mb_strtolower(substr($adresse, (int) strrpos($adresse, '@') + 1));

        return \in_array($domain, self::FREEMAIL, true);
    }

    /** Verlangt der Text eine Bewerbung über ein Portal oder Formular? (auch für Linktexte im Adresstext, #363) */
    public static function verlangtPortal(string $text): bool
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
    private function einordnen(string $adresse, array $zeilen, int $nr, string $zeile, int $byteOffset, int $laenge, bool $seite = false): Adresseinordnung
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

        [$satzVorher, $satz] = $this->satz($zeilen, $nr, $zeile, $byteOffset, $laenge);
        $atemzug = 1 === preg_match(self::BEWERBUNG_UND_FRAGEN, $satz);
        $rueckfrage = !$atemzug && 1 === preg_match(self::RUECKFRAGE, $satz);
        $datenschutz = 1 === preg_match(self::DATENSCHUTZ, $satz);
        $barriere = 1 === preg_match(self::BARRIERE, $satz);
        $bewerbungAn = 1 === preg_match(self::BEWERBUNG_AN, $satzVorher) || 1 === preg_match(self::BEWERBUNG_UNTER, $satzVorher);

        // 3. Klarer Bezug auf Bewerbung oder Unterlagen im Satz, ohne Hinweis auf einen anderen Zweck oder Weg
        $aufforderung = $atemzug || $bewerbungAn || 1 === preg_match(self::BEWERBEN, $satz)
            || (1 === preg_match(self::BEWERBUNG, $satz) && 1 === preg_match(self::SENDEN, $satz));
        $andererWeg = 1 === preg_match(self::ANDERER_WEG, $satz) && 1 !== preg_match(self::AUCH_MAIL, $satz);
        $verneint = self::verneint($satzVorher, $satz)
            || 1 === preg_match(self::ANDERE_BEWERBER, (string) preg_replace(self::ADRESSE_ODER_LINK, ' ', $satz));
        if ($aufforderung && !$verneint && !$rueckfrage && !$datenschutz && (!$barriere || $bewerbungAn) && !$andererWeg) {
            return Adresseinordnung::ZumBewerben;
        }
        // K5 (#364): Auf einer Seite der Firma ist eine Bewerbungs- oder Personaladresse nur für Fragen zur Bewerbung
        // unklar, nicht anderer Zweck; die KI darf sie wählen. Nicht bei fachlichen Fragen, Datenschutz, Barrierefreiheit
        // oder Verneinung („keine Bewerbungen an“)
        $personalFragen = $seite && 1 === preg_match(self::LOKAL_PERSONAL, $lokal) && !$verneint;
        // 4. Rückfragen, Datenschutz oder Barrierefreiheit im Satz
        if ($personalFragen && $rueckfrage && !$datenschutz && !$barriere && 1 !== preg_match(self::FACHLICH, $satz)) {
            return Adresseinordnung::Unklar;
        }
        if ($rueckfrage || $datenschutz || $barriere) {
            return Adresseinordnung::AndererZweck;
        }
        // 5. Impressum
        if (1 === preg_match(self::IMPRESSUM, $this->absatz($zeilen, $nr))) {
            return 1 === preg_match(self::LOKAL_ALLGEMEIN, $lokal) ? Adresseinordnung::AndererZweck : Adresseinordnung::Unklar;
        }
        // 6. Rückfragen, Datenschutz oder Barrierefreiheit im Umfeld (etwa „Fragen?“ im Satz davor)
        $umfeld = $this->umfeld($zeilen, $nr, $zeile, $byteOffset, $laenge);
        $andererZweckImUmfeld = 1 === preg_match(self::DATENSCHUTZ, $umfeld) || 1 === preg_match(self::BARRIERE, $umfeld);
        if ($personalFragen && !$andererZweckImUmfeld && 1 === preg_match(self::RUECKFRAGE, $umfeld) && 1 !== preg_match(self::FACHLICH, $umfeld)) {
            return Adresseinordnung::Unklar;
        }
        if (1 === preg_match(self::RUECKFRAGE, $umfeld) || $andererZweckImUmfeld) {
            return Adresseinordnung::AndererZweck;
        }

        return Adresseinordnung::Unklar;
    }

    /**
     * Verneint der Satz der Adresse etwas („nicht an“, „keine Bewerbungen an“, „unerwünscht“, „statt“)? Steht vor der
     * Adresse „sondern“, zählt nur, was danach kommt: Bei „nicht per Post, sondern per Mail an …“ ist die Adresse
     * gemeint. Harmlose Wendungen wie „zögern Sie nicht“ oder „kein Anschreiben nötig“ zählen nicht.
     */
    private static function verneint(string $satzVorher, string $satz): bool
    {
        $teil = $satz;
        if (false !== preg_match_all(self::SONDERN, $satzVorher, $sondern, \PREG_OFFSET_CAPTURE) && [] !== $sondern[0]) {
            $teil = substr($satz, end($sondern[0])[1]);
        }

        $teil = (string) preg_replace(self::ADRESSE_ODER_LINK, ' ', $teil);

        return 1 === preg_match(self::VERNEINUNG, (string) preg_replace(self::HARMLOSE_VERNEINUNG, ' ', $teil));
    }

    /**
     * Der Satz der Adresse in Kleinbuchstaben, als Paar aus dem Teil vor der Adresse und dem ganzen Satz (die Adresse
     * selbst durch ein Leerzeichen ersetzt). Er reicht in ihrer Zeile vom letzten Satzende bis zum nächsten; steht im
     * selben Satz davor eine andere Adresse, beginnt er hinter ihr, folgt eine, endet er am Komma davor. Steht vor der
     * Adresse in ihrer Zeile nur eine Bezeichnung wie „E-Mail:“, kommt der letzte Satz der letzten nicht leeren Zeile
     * davor hinzu, sofern diese nicht mit einem Satzende schließt.
     *
     * @param list<string> $zeilen
     *
     * @return array{string, string}
     */
    private function satz(array $zeilen, int $nr, string $zeile, int $byteOffset, int $laenge): array
    {
        $vorher = substr($zeile, 0, $byteOffset);
        $nachher = substr($zeile, $byteOffset + $laenge);

        // Vorher: ab dem letzten Satzende, ab einer anderen Adresse davor (außer sie ist nur das Linkziel dieser)
        $ende = self::satzenden($vorher);
        $start = [] === $ende ? 0 : max($ende);
        if (false !== preg_match_all(self::ADRESSE, $vorher, $davor, \PREG_OFFSET_CAPTURE)) {
            foreach (array_reverse($davor[0]) as [$andere, $offset]) {
                $bis = $offset + \strlen($andere);
                if ($bis > $start && 1 !== preg_match(self::LINKZIEL, substr($vorher, $bis))) {
                    $start = $bis;
                    break;
                }
            }
        }
        $teilVorher = substr($vorher, $start);

        // Nachher: bis zum nächsten Satzende, vor einer weiteren Adresse schon am Komma davor
        $ende = self::satzenden($nachher);
        $teilNachher = [] === $ende ? $nachher : substr($nachher, 0, min($ende));
        if (1 === preg_match(self::ADRESSE, $teilNachher, $danach, \PREG_OFFSET_CAPTURE)
            && 1 !== preg_match(self::LINKZIEL, substr($teilNachher, 0, $danach[0][1]))) {
            $bisAdresse = substr($teilNachher, 0, $danach[0][1]);
            $komma = strcspn($bisAdresse, ',;');
            $teilNachher = substr($bisAdresse, 0, $komma);
        }

        if (1 === preg_match(self::NUR_BEZEICHNUNG, str_ireplace('mailto:', '', $vorher))) {
            for ($i = $nr - 1; $i >= 0; --$i) {
                $davorZeile = rtrim(self::entschleiern($zeilen[$i]));
                if ('' === $davorZeile) {
                    continue;
                }
                if (1 !== preg_match('/[.!?…][*_)\]"“”]*$/u', $davorZeile)) {
                    $ende = self::satzenden($davorZeile);
                    $teilVorher = substr($davorZeile, [] === $ende ? 0 : max($ende)).' '.$teilVorher;
                }
                break;
            }
        }

        return [mb_strtolower($teilVorher), mb_strtolower($teilVorher.' '.$teilNachher)];
    }

    /**
     * Byte-Positionen direkt hinter jedem Satzende („.“, „!“, „?“, „…“ vor Leerraum oder dem Ende), ohne Punkte nach
     * Abkürzungen wie „Dr.“, „Tel.“ oder „z. B.“.
     *
     * @return list<int>
     */
    private static function satzenden(string $text): array
    {
        if (false === preg_match_all('/[.!?…]+[*_)\]"“”]*(?=\s|$)/u', $text, $treffer, \PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $enden = [];
        foreach ($treffer[0] as [$zeichen, $offset]) {
            if (str_starts_with($zeichen, '.') && !str_starts_with($zeichen, '..') && 1 === preg_match(self::ABKUERZUNG, substr($text, 0, $offset))) {
                continue;
            }
            $enden[] = $offset + \strlen($zeichen);
        }

        return $enden;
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
     * Die Überschrift des Abschnitts der Zeile $nr (#364): die nächste Markdown-Überschrift darüber, ohne „#“, höchstens
     * Adressfund::UEBERSCHRIFT_MAX Zeichen; leer ohne.
     *
     * @param list<string> $zeilen
     */
    private static function ueberschrift(array $zeilen, int $nr): string
    {
        for ($i = $nr - 1; $i >= 0; --$i) {
            if (1 === preg_match('/^\s*#+\s*(.*)$/u', $zeilen[$i], $treffer)) {
                return self::gekuerzt(self::ohneLeerraum($treffer[1]), Adressfund::UEBERSCHRIFT_MAX, false);
            }
        }

        return '';
    }

    /**
     * Höchstens Adressfund::UMGEBUNG_MAX Zeichen Text direkt vor der Zeile $nr, nicht leere Zeilen durch Zeilenumbrüche
     * getrennt; gekürzt mit „…“ am Anfang (#364, Regel 3).
     *
     * @param list<string> $zeilen
     */
    private static function davor(array $zeilen, int $nr): string
    {
        return self::gekuerzt(self::zusammen(\array_slice($zeilen, 0, $nr)), Adressfund::UMGEBUNG_MAX, true);
    }

    /**
     * Höchstens Adressfund::UMGEBUNG_MAX Zeichen Text direkt nach der Zeile $nr; gekürzt mit „…“ am Ende (#364, Regel 3).
     *
     * @param list<string> $zeilen
     */
    private static function danach(array $zeilen, int $nr): string
    {
        return self::gekuerzt(self::zusammen(\array_slice($zeilen, $nr + 1)), Adressfund::UMGEBUNG_MAX, false);
    }

    /**
     * @param list<string> $zeilen
     */
    private static function zusammen(array $zeilen): string
    {
        return implode("\n", array_values(array_filter(array_map(self::ohneLeerraum(...), $zeilen), static fn (string $zeile): bool => '' !== $zeile)));
    }

    private static function ohneLeerraum(string $text): string
    {
        return trim((string) preg_replace('/[^\S\n]+/u', ' ', $text));
    }

    /** Höchstens $max Zeichen samt „…“: vom Ende her ($vonHinten) oder vom Anfang */
    private static function gekuerzt(string $text, int $max, bool $vonHinten): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return $vonHinten ? '…'.ltrim(mb_substr($text, -($max - 1))) : rtrim(mb_substr($text, 0, $max - 1)).'…';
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

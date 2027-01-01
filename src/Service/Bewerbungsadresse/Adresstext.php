<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\Seitentext;

/**
 * Der Text einer abgerufenen Seite für die Suche nach der Bewerbungsadresse (#363, Konzept § 4.12), für die
 * Originalanzeige und die Webseite der Firma. Anders als der Seitentext („Stelle per URL“, der unverändert bleibt) liest
 * er die ganze Seite:
 *
 * - auch Fuß, Navigation, Formulare, Knöpfe und `noscript`; draußen bleiben Skripte, Stile, eingebettete Inhalte und
 *   versteckte Teile (Attribute `hidden` und `aria-hidden="true"` wie im Seitentext, `display:none` oder
 *   `visibility:hidden` direkt am Element);
 * - `mailto:`-Links stehen mit ihrem Ziel da: „Linktext an adresse“, wenn der Linktext die Adresse nicht schon nennt, damit
 *   die festen Regeln die Adresse einordnen wie im gleichen Satz ohne Link (auch info@ und kontakt@).
 *   Links mit vorgegebenem Text (`body=`) sind Links zum Teilen der Stelle und stehen als Markdown-Link da, damit die
 *   festen Regeln sie wie im Anzeigentext erkennen (Leerraum und Klammern im Ziel kodiert); Links ohne Empfänger bleiben bloßer Linktext;
 * - Links und Knöpfe zum Teilen (mit „teilen“, „weiterempfehlen“, „share“ im Text oder `body=` im Ziel) stehen mit ihrer
 *   Adresse in einer eigenen Zeile, damit sie die Einordnung benachbarter Adressen nicht färben;
 * - Linkleisten (Links und Knöpfe nebeneinander, nur durch Leerraum, Trennzeichen wie „·“, „|“, „/“, „,“ oder leere
 *   Elemente getrennt, auch als Liste, darunter ein Knopf, ein Mail-Link oder einer in Fuß, Navigation, Formular oder
 *   `noscript`; oder dort ein einzelner Link oder Knopf, der nicht in einem Satz steht): Links und Knöpfe ohne
 *   Mailadresse darin zählen nicht zum Text, die übrigen stehen durch „; “ getrennt in einer Zeile. So färbt kein
 *   Nachbarlink wie „Jetzt bewerben“ in Fuß, Navigation oder Knopfleiste die Einordnung einer Adresse, und der Linktext
 *   eines Mail-Links zählt nur für seine eigene Adresse. Die weggelassenen Linktexte zählen weiter für den Firmennamen und
 *   dafür, ob die Seite lesbar ist, und für „Portal verlangt“: Das gilt, wenn der Text mit allen Linktexten an ihrer Stelle
 *   (wie im Seitentext) das Portal verlangt (portalVerlangt). Ein Link in einem Satz („… über unser Bewerberportal
 *   entgegen.“) bleibt im Text, in Überschriften bleiben Links immer. Alle anderen Links (ohne Adresse, außerhalb dieser
 *   Teile) stehen im Text wie im Seitentext, damit Adressen, die schon der Seitentext las, gleich eingeordnet werden;
 * - Fuß und Navigation stehen zwischen Trennlinien (`---`), damit Text davor oder danach ihre Adressen nicht färbt;
 * - zwischen Nachbar-Elementen ohne Leerraum dazwischen steht ein Leerzeichen;
 * - Adressen hinter dem Spamschutz von Cloudflare (`data-cfemail`, `/cdn-cgi/l/email-protection#…`) werden
 *   entschlüsselt. Skripte führt der Jobfinder nicht aus.
 *
 * Überschriften, Listen, Absätze und Tabellen werden wie im Seitentext zu Markdown, damit die festen Regeln Sätze,
 * Überschriften und Blöcke gleich sehen. Der Seitentitel steht davor, wenn die Seite keine `h1` hat (wie im
 * Seitentext); für den Firmennamen zählt er immer (titel).
 */
final readonly class Adresstext
{
    /** Unter so vielen Zeichen gilt eine Seite als nicht lesbar (wie bei „Stelle per URL“) */
    public const int MIN_TEXT = 200;

    /** Elemente, deren Inhalt man auf der Seite nicht liest */
    private const array WEG = [
        'script', 'style', 'template', 'svg', 'math', 'iframe', 'object', 'embed', 'canvas', 'audio', 'video',
        'select', 'input', 'textarea', 'head', 'dialog:not([open])',
    ];

    /** Elemente, die als eigener Absatz stehen (wie im Seitentext, dazu die, die der Seitentext weglässt) */
    private const array ABSATZ = [
        'p', 'div', 'section', 'article', 'main', 'header', 'aside', 'ul', 'ol', 'dl', 'blockquote', 'pre',
        'figure', 'figcaption', 'address', 'table', 'details', 'summary', 'center', 'hr', 'nav', 'footer', 'form',
        'noscript', 'dialog', 'fieldset', 'legend',
    ];

    private const string LEERRAUM = '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u';

    private const string VERSTECKT = '/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)\s*(?:!important\s*)?(?:;|$)/i';

    private const string ADRESSE = '/^[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}$/u';

    /** Nur Leerraum und Trennzeichen, wie sie zwischen Links einer Linkleiste stehen */
    private const string TRENNER = '/^[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}·•|\/\\\\,;–—\-]*$/u';

    /** Eine Mailadresse, auch verschleiert („(at)“), irgendwo im Text */
    private const string MIT_ADRESSE = '/@|[(\[{]\s*(?:at|ät)\s*[)\]}]/iu';

    /**
     * Elemente, die eine eigene Zeile bekommen: Steht eins in einer Linkleiste, ist sie ein eigener Absatz. Tabellenzellen
     * stehen in der Zeile ihrer Tabellenzeile und zählen wie Text daneben.
     */
    private const array ZEILE = ['li', 'tr', 'dt', 'dd', 'br'];

    /** Elemente, die der Adresstext liest, der Seitentext aber nicht */
    private const array NICHT_IM_SEITENTEXT = ['button', 'footer', 'nav', 'form', 'noscript', 'dialog'];

    /**
     * Fuß und Navigation stehen zwischen zwei solchen Trennlinien, damit eine Beschriftung davor oder danach („Bewerbung“,
     * „Jetzt bewerben“) nicht die Adressen darin färbt und umgekehrt (Kriterium 3 des Tickets #363).
     */
    private const string TRENNLINIE = "\n\n---\n\n";

    public function __construct(
        /** Der Text für die festen Regeln */
        public string $text,
        /** Der Seitentitel (`title`), leer ohne */
        public string $titel = '',
        /** Texte der Links und Knöpfe aus Linkleisten, die nicht im Text stehen (für Firmenname und Lesbarkeit) */
        public string $linktexte = '',
        /**
         * Verlangt die Seite das Portal, gelesen mit allen Linktexten an ihrer Stelle wie im Seitentext? So greift „Portal
         * verlangt“ auch durch Links, die nicht im Text stehen (Regel 7 des Tickets #363, Mängelliste PR #367).
         */
        public bool $portalVerlangt = false,
    ) {
    }

    public static function aus(AbgerufeneSeite $seite): self
    {
        if ('text/plain' === $seite->inhaltstyp) {
            $text = Seitentext::ausText($seite->inhalt, $seite->zeichensatz);

            return new self($text, portalVerlangt: Bewerbungsadresssuche::verlangtPortal($text));
        }

        return self::ausHtml($seite->inhalt, $seite->zeichensatz);
    }

    public static function ausHtml(string $html, ?string $zeichensatz = null): self
    {
        $dokument = self::dokument($html, $zeichensatz);
        $titel = trim((string) preg_replace(self::LEERRAUM, ' ', $dokument->title));

        $weg = implode(', ', [...self::WEG, '[hidden]', '[aria-hidden="true" i]']);
        foreach ($dokument->querySelectorAll($weg.', [style]') as $element) {
            if ($element->matches($weg) || 1 === preg_match(self::VERSTECKT, (string) $element->getAttribute('style'))) {
                $element->remove();
            }
        }

        $text = '';
        $linktexte = [];
        // Derselbe Text mit allen Linktexten an ihrer Stelle, ohne Linkleisten zu suchen: nur für „Portal verlangt“
        $mitAllenLinks = '';
        $ohneBelang = [];
        if (null !== $dokument->body) {
            self::knotenLesen($dokument->body, $text, $linktexte);
            self::knotenLesen($dokument->body, $mitAllenLinks, $ohneBelang, true);
        }
        $text = self::aufraeumen($text);
        $linktexte = trim((string) preg_replace(self::LEERRAUM, ' ', implode(' ', $linktexte)));

        if ('' !== $titel && null === $dokument->querySelector('h1')) {
            $text = '' === $text ? '# '.$titel : '# '.$titel."\n\n".$text;
        }

        // Beide Texte für sich, damit kein Muster über die Nahtstelle zwischen ihnen greift
        return new self($text, $titel, $linktexte, Bewerbungsadresssuche::verlangtPortal($text) || Bewerbungsadresssuche::verlangtPortal(self::aufraeumen($mitAllenLinks)));
    }

    /** Ob die Seite genug Text ergab; sonst heißt sie in der Detailansicht „nicht lesbar“ */
    public function istLesbar(): bool
    {
        $text = (string) preg_replace('/^---$/m', '', $this->text);

        return mb_strlen('' === $this->linktexte ? $text : $text."\n".$this->linktexte) >= self::MIN_TEXT;
    }

    /** Text, Titel und weggelassene Linktexte, für den Firmennamen */
    public function mitTitel(): string
    {
        return implode("\n", array_filter([$this->titel, $this->text, $this->linktexte], static fn (string $teil): bool => '' !== $teil));
    }

    /**
     * Entschlüsselt eine Adresse hinter dem Spamschutz von Cloudflare: das erste Byte ist der Schlüssel, jedes weitere
     * Byte mit ihm verknüpft (XOR) ein Zeichen. Null, wenn keine Mailadresse herauskommt.
     */
    public static function cloudflare(string $hex): ?string
    {
        if (1 !== preg_match('/^(?:[0-9a-f]{2}){2,}$/i', $hex)) {
            return null;
        }
        $bytes = (string) hex2bin($hex);
        $adresse = substr($bytes, 1) ^ str_repeat($bytes[0], \strlen($bytes) - 1);

        return mb_check_encoding($adresse, 'UTF-8') && 1 === preg_match(self::ADRESSE, $adresse) ? $adresse : null;
    }

    private static function dokument(string $html, ?string $zeichensatz): \Dom\HTMLDocument
    {
        if (null !== $zeichensatz) {
            try {
                return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR, $zeichensatz);
            } catch (\ValueError) {
                // Unbekannter Zeichensatz im Header: Die Seite selbst entscheidet.
            }
        }

        return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
    }

    /**
     * @param list<string> $linktexte die weggelassenen Texte von Links und Knöpfen aus Linkleisten
     * @param bool         $imSatz    innerhalb eines Links, einer Überschrift oder eines Links in einem Satz: keine Linkleisten suchen
     */
    private static function knotenLesen(\Dom\Node $knoten, string &$text, array &$linktexte, bool $imSatz = false): void
    {
        $kinder = iterator_to_array($knoten->childNodes, false);
        $arten = $imSatz ? [] : array_map(self::art(...), $kinder);
        for ($i = 0; $i < \count($kinder); ++$i) {
            $kind = $kinder[$i];

            // Eine Linkleiste: Links und Knöpfe nebeneinander, nur durch Trenner getrennt
            if (!$imSatz && 'link' === $arten[$i]) {
                $bis = $i;
                for ($j = $i + 1; $j < \count($kinder) && \in_array($arten[$j], ['link', 'trenner'], true); ++$j) {
                    if ('link' === $arten[$j]) {
                        $bis = $j;
                    }
                }
                $leiste = \array_slice($kinder, $i, $bis - $i + 1);
                $links = [];
                foreach ($leiste as $teil) {
                    if ($teil instanceof \Dom\Element) {
                        array_push($links, ...self::linksDarin($teil));
                    }
                }
                // Nur wo der Seitentext nichts oder keine Adresse las, ist das eine Linkleiste: zwei oder mehr Links, von
                // denen einer ein Knopf, ein Mail-Link oder in Fuß, Navigation oder Formular ist, oder ein einzelner Link
                // oder Knopf für sich in einem solchen Teil. Sonst bleiben Links als Satz, Beschriftung oder Überschrift im
                // Text wie im Seitentext (Regel 7 des Tickets, Mängelliste PR #367, 5. Prüfung).
                $neu = [] !== array_filter($links, self::nichtWieImSeitentext(...));
                if ((\count($links) >= 2 && $neu) || (self::nichtImSeitentext($links[0]) && !self::stehtImSatz($kinder, $arten, $i, $bis))) {
                    self::leisteLesen($leiste, $links, $text, $linktexte);
                    $i = $bis;

                    continue;
                }
                // Sonst: wie jedes Element, ohne weiter nach Linkleisten zu suchen
                if ($kind->previousSibling instanceof \Dom\Element) {
                    $text .= ' ';
                }
                if ($kind instanceof \Dom\Element) {
                    self::elementLesen($kind, $text, $linktexte, true);
                }

                continue;
            }

            if ($kind instanceof \Dom\Text) {
                $text .= preg_replace(self::LEERRAUM, ' ', $kind->data);
            } elseif ($kind instanceof \Dom\Element) {
                // Nachbar-Elemente ohne Leerraum dazwischen („<span>…</span><span>…</span>“) stehen nicht zusammengeschrieben da.
                if ($kind->previousSibling instanceof \Dom\Element) {
                    $text .= ' ';
                }
                self::elementLesen($kind, $text, $linktexte, $imSatz);
            }
        }
    }

    /**
     * Was ein Knoten für die Suche nach Linkleisten ist: „link“ (ein Link, ein Knopf oder ein Element, das außer Links und
     * Knöpfen nur Trenner enthält, etwa ein Listenpunkt), „trenner“ (Leerraum, Trennzeichen, leere Elemente wie `br` oder
     * Bilder) oder „text“.
     */
    private static function art(\Dom\Node $knoten): string
    {
        if ($knoten instanceof \Dom\Text) {
            return 1 === preg_match(self::TRENNER, $knoten->data) ? 'trenner' : 'text';
        }
        if (!$knoten instanceof \Dom\Element) {
            return 'trenner';
        }
        $name = strtolower($knoten->localName);
        if (1 === preg_match('/^h[1-6]$/', $name)) {
            return 'text';
        }
        if ('a' === $name || 'button' === $name) {
            return 'link';
        }
        if (1 !== preg_match(self::TRENNER, self::textOhneLinks($knoten))) {
            return 'text';
        }

        return [] === self::linksDarin($knoten) ? 'trenner' : 'link';
    }

    /** Der Text eines Elements ohne den Text seiner Links und Knöpfe; ein Element mit Spamschutz von Cloudflare zählt als Text */
    private static function textOhneLinks(\Dom\Element $element): string
    {
        $text = '';
        foreach ($element->childNodes as $kind) {
            if ($kind instanceof \Dom\Text) {
                $text .= $kind->data;
            } elseif ($kind instanceof \Dom\Element) {
                $name = strtolower($kind->localName);
                if (null !== $kind->getAttribute('data-cfemail') || 1 === preg_match('/^h[1-6]$/', $name)) {
                    $text .= 'x';
                } elseif ('a' !== $name && 'button' !== $name) {
                    $text .= self::textOhneLinks($kind);
                }
            }
        }

        return $text;
    }

    /**
     * Die äußersten Links und Knöpfe in einem Element (das Element selbst, wenn es einer ist).
     *
     * @return list<\Dom\Element>
     */
    private static function linksDarin(\Dom\Element $element): array
    {
        $name = strtolower($element->localName);
        if ('a' === $name || 'button' === $name) {
            return [$element];
        }
        $links = [];
        foreach ($element->children as $kind) {
            array_push($links, ...self::linksDarin($kind));
        }

        return $links;
    }

    /**
     * Steht die Folge von Kindern $von bis $bis in einem Satz? Das heißt: Direkt davor oder danach (über Trenner hinweg)
     * steht Text, der nicht als eigener Absatz oder eigene Zeile steht.
     *
     * @param list<\Dom\Node> $kinder
     * @param list<string>    $arten
     */
    private static function stehtImSatz(array $kinder, array $arten, int $von, int $bis): bool
    {
        foreach ([[$von - 1, -1], [$bis + 1, 1]] as [$i, $schritt]) {
            for (; $i >= 0 && $i < \count($kinder) && 'trenner' === $arten[$i]; $i += $schritt) {
            }
            if ($i < 0 || $i >= \count($kinder) || 'text' !== $arten[$i]) {
                continue;
            }
            $nachbar = $kinder[$i];
            if ($nachbar instanceof \Dom\Text || ($nachbar instanceof \Dom\Element && !self::stehtFuerSich($nachbar))) {
                return true;
            }
        }

        return false;
    }

    /** Ein Knopf oder ein Link in einem Teil der Seite, den der Seitentext nicht liest */
    private static function nichtImSeitentext(\Dom\Element $link): bool
    {
        for ($element = $link; null !== $element; $element = $element->parentElement) {
            if (\in_array(strtolower($element->localName), self::NICHT_IM_SEITENTEXT, true)) {
                return true;
            }
        }

        return false;
    }

    /** Ein Link, den der Seitentext anders oder gar nicht las: ein Knopf, ein Mail-Link oder einer in Fuß, Navigation, Formular */
    private static function nichtWieImSeitentext(\Dom\Element $link): bool
    {
        $href = trim((string) $link->getAttribute('href'));

        return self::nichtImSeitentext($link)
            || 1 === preg_match('~^mailto:|/cdn-cgi/l/email-protection#~i', $href)
            || null !== $link->getAttribute('data-cfemail') || null !== $link->querySelector('[data-cfemail]');
    }

    /** Ein Element, das als eigener Absatz, eigene Zeile oder Überschrift steht */
    private static function stehtFuerSich(\Dom\Element $element): bool
    {
        $name = strtolower($element->localName);

        return \in_array($name, self::ABSATZ, true) || \in_array($name, self::ZEILE, true) || 1 === preg_match('/^h[1-6]$/', $name);
    }

    /**
     * Eine Linkleiste: Nur Links und Knöpfe mit Mailadresse kommen in den Text, durch „; “ getrennt; die übrigen zählen
     * nur als Linktexte. Steht darin ein Absatz oder eine Zeile (etwa eine Liste), steht die Leiste als eigener Absatz.
     *
     * @param list<\Dom\Node>    $leiste
     * @param list<\Dom\Element> $links
     * @param list<string>       $linktexte
     */
    private static function leisteLesen(array $leiste, array $links, string &$text, array &$linktexte): void
    {
        $absatz = false;
        foreach ($leiste as $teil) {
            if ($teil instanceof \Dom\Element && (self::stehtFuerSich($teil) || null !== $teil->querySelector(implode(', ', [...self::ABSATZ, ...self::ZEILE])))) {
                $absatz = true;
            }
        }

        $stehen = [];
        foreach ($links as $link) {
            $gelesen = '';
            self::elementLesen($link, $gelesen, $linktexte, true);
            if (1 === preg_match(self::MIT_ADRESSE, $gelesen)) {
                $stehen[] = $gelesen;
            } else {
                $linktexte[] = $gelesen;
            }
        }

        $text .= ($absatz ? "\n\n" : ' ').implode('; ', $stehen).($absatz ? "\n\n" : ' ');
    }

    /**
     * @param list<string> $linktexte
     */
    private static function elementLesen(\Dom\Element $element, string &$text, array &$linktexte, bool $imSatz = false): void
    {
        $name = strtolower($element->localName);

        $geschuetzt = $element->getAttribute('data-cfemail');
        if (null !== $geschuetzt) {
            $adresse = self::cloudflare(trim($geschuetzt));
            if (null !== $adresse) {
                $text .= $adresse;

                return;
            }
        }

        // Ein Link oder Knopf zum Teilen steht für sich in einer eigenen Zeile, damit „teilen“ nicht die Einordnung benachbarter
        // Adressen färbt (Regel 3 der Regeln zum Lesen, Mängelliste PR #367).
        if (('a' === $name || 'button' === $name) && self::istZumTeilen($element)) {
            $teilen = '';
            if ('a' !== $name || !self::linkLesen($element, $teilen, $linktexte)) {
                self::knotenLesen($element, $teilen, $linktexte, true);
            }
            $text .= "\n".$teilen."\n";

            return;
        }

        if ('a' === $name && self::linkLesen($element, $text, $linktexte)) {
            return;
        }

        if ('br' === $name) {
            $text .= "\n";

            return;
        }

        if (1 === preg_match('/^h([1-6])$/', $name, $treffer)) {
            $text .= "\n\n".str_repeat('#', (int) $treffer[1]).' ';
            self::knotenLesen($element, $text, $linktexte, true);
            $text .= "\n\n";

            return;
        }

        $bereich = 'footer' === $name || 'nav' === $name;
        match (true) {
            $bereich => $text .= self::TRENNLINIE,
            'li' === $name => $text .= "\n- ",
            'tr' === $name, 'dt' === $name, 'dd' === $name => $text .= "\n",
            ('td' === $name || 'th' === $name) && null !== $element->previousElementSibling => $text .= ' | ',
            \in_array($name, self::ABSATZ, true) => $text .= "\n\n",
            default => null,
        };

        self::knotenLesen($element, $text, $linktexte, $imSatz || 'a' === $name || 'button' === $name);

        if ($bereich) {
            $text .= self::TRENNLINIE;
        } elseif (\in_array($name, self::ABSATZ, true)) {
            $text .= "\n\n";
        }
    }

    /**
     * Ein Link oder Knopf zum Teilen der Stelle: „teilen“, „weiterempfehlen“ oder „share“ im Text wie in den festen Regeln,
     * oder ein `mailto:`-Link mit vorgegebenem Text (`body=`).
     */
    private static function istZumTeilen(\Dom\Element $element): bool
    {
        $href = trim((string) $element->getAttribute('href'));

        return 1 === preg_match(Bewerbungsadresssuche::TEILEN, mb_strtolower((string) $element->textContent))
            || 1 === preg_match('/^mailto:[^?]*\?(?:.*&)?body=/is', $href);
    }

    /**
     * Ein Link auf eine Mailadresse (`mailto:` oder der Spamschutz von Cloudflare): Linktext und Ziel. False, wenn der
     * Link keiner ist; dann wird er gelesen wie jedes Element.
     *
     * @param list<string> $linktexte
     */
    private static function linkLesen(\Dom\Element $link, string &$text, array &$linktexte): bool
    {
        $href = trim((string) $link->getAttribute('href'));
        $query = '';
        if (1 === preg_match('~/cdn-cgi/l/email-protection#([0-9a-f]+)$~i', $href, $treffer)) {
            $adresse = self::cloudflare($treffer[1]);
            $adressen = null === $adresse ? [] : [$adresse];
        } elseif (1 === preg_match('/^mailto:([^?]*)(?:\?(.*))?$/is', $href, $treffer)) {
            $adressen = array_values(array_filter(
                array_map(static fn (string $adresse): string => trim(rawurldecode($adresse)), explode(',', $treffer[1])),
                static fn (string $adresse): bool => 1 === preg_match(self::ADRESSE, $adresse),
            ));
            $query = $treffer[2] ?? '';
        } else {
            return false;
        }

        $linktext = '';
        self::knotenLesen($link, $linktext, $linktexte, true);
        $linktext = trim((string) preg_replace(self::LEERRAUM, ' ', $linktext));

        if ([] === $adressen) {
            $text .= $linktext;

            return true;
        }

        // Vorgegebener Text: ein Link zum Teilen der Stelle, als Markdown-Link wie im Anzeigentext (Regel 1 der festen Regeln).
        // Leerraum, Klammern und spitze Klammern im Ziel werden kodiert, sonst fänden die festen Regeln `body=` nicht.
        if (1 === preg_match('/(?:^|&)body=/i', $query)) {
            $query = (string) preg_replace_callback('/[\s()<>\[\]]/u', static fn (array $zeichen): string => rawurlencode($zeichen[0]), $query);
            $text .= '['.('' === $linktext ? $adressen[0] : $linktext).'](mailto:'.implode(',', $adressen).'?'.$query.')';

            return true;
        }

        $fehlend = array_values(array_filter($adressen, static fn (string $adresse): bool => false === mb_stripos($linktext, $adresse)));
        if ([] === $fehlend) {
            $text .= $linktext;
        } elseif ('' === $linktext) {
            $text .= implode(', ', $fehlend);
        } else {
            // „an“ statt Klammern, damit die festen Regeln die Adresse einordnen wie im gleichen Satz ohne Link
            // („Bewerbungen bitte per Mail an info@…“, Mängelliste PR #367)
            $text .= $linktext.' an '.implode(', ', $fehlend);
        }

        return true;
    }

    /**
     * Leerraum pro Zeile zusammenfassen, Trennpunkte (·, •) am Zeilenrand weg, leere Überschriften und Listenpunkte entfernen, höchstens eine Leerzeile,
     * Trennlinien nur zwischen Text.
     */
    private static function aufraeumen(string $text): string
    {
        $zeilen = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $zeile) {
            $zeile = trim((string) preg_replace(self::LEERRAUM, ' ', $zeile));
            // Trennpunkte am Rand, etwa vor einem Link zum Teilen in eigener Zeile („Datenschutz ·“)
            $zeile = trim((string) preg_replace('/^(?:[·•;]\s*)+|(?:\s*[·•;])+$/u', '', $zeile));
            if (1 === preg_match('/^(?:#+|-|\|)$/', $zeile)) {
                $zeile = '';
            }
            $zeilen[] = $zeile;
        }

        $text = trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $zeilen)));

        // Trennlinien (TRENNLINIE) nur zwischen Text: keine doppelten, keine am Anfang oder Ende
        $text = (string) preg_replace('/^---(?:\n\n---)*$(?:\n\n---$)*/m', '---', $text);

        return trim((string) preg_replace('/\A(?:---\n*)+|(?:\n*---)+\z/', '', $text));
    }
}

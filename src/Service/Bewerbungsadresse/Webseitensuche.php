<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Die Suche nach der Bewerbungsadresse auf der Webseite der Firma für eine Anzeige (#327, Konzept § 4.12), höchstens
 * einmal je Anzeige: welche Links (aus der Websuche im Claude-Abo oder nur aus der Anzeige), welche Seiten abgerufen
 * wurden, welche Adressen darauf stehen und welche die KI gewählt hat. Steht verschlüsselt an der Anzeige
 * (Webseitenablage).
 *
 * Solange etwas aussteht (Suche, Abruf oder Auswahl), ist die Auswahl offen: Sie nennt den Treffer, über dessen Konto es
 * läuft, und seit wann (wie bei der Auswahl in der Originalanzeige).
 *
 * Wiederholt wird die Suche nur, solange der Treffer keine Bewerbungsadresse hat (#366): einmal nach dem Deployment,
 * wenn sie vor #366 abgeschlossen war (Regel 1), nach einem vorübergehenden Ausfall einer Seite (K6) und nach „Erneut
 * suchen“ (Regel 4). Bis das neue Ergebnis da ist, bleibt das bisherige sichtbar ($vorherige, sichtbar()); scheitert die
 * Wiederholung, bleibt es bestehen (Regel 6).
 */
final readonly class Webseitensuche
{
    /**
     * @param list<string>          $links             die Links, die abgerufen werden (höchstens 3)
     * @param bool                  $mitWebsuche       die Links stammen aus der Websuche im Claude-Abo, nicht nur aus der Anzeige
     * @param list<Webseite>        $seiten            die abgerufenen Seiten, auch die weiteren derselben Domain
     * @param Adressergebnis        $adressen          die Adressen auf den Seiten (Fundort Webseite), wie die festen Regeln sie
     *                                                 einordnen; nur von Domains, deren Seiten den Firmennamen nennen
     *                                                 (F4)
     * @param array<string, string> $fundseiten        Adresse => URL der Seite, auf der sie steht
     * @param ?string               $bewerbungslink    die erste abgerufene Seite mit einem Formular zum Bewerben, nur von
     *                                                 Domains, deren Seiten den Firmennamen nennen (#365, Regel 3)
     * @param Abrufwiederholung     $wiederholung      weitere Abrufe nach einem vorübergehenden Ausfall (#366, K6)
     * @param ?Webseitensuche       $vorherige         das bisherige Ergebnis, solange eine Wiederholung aussteht (#366, Regel 6)
     * @param bool                  $erneutGewuenscht  „Erneut suchen“ gedrückt, die neue Suche hat noch nicht begonnen
     * @param ?\DateTimeImmutable   $erneutAm          wann zuletzt „Erneut suchen“ gedrückt wurde (einmal am Tag, #366)
     * @param bool                  $einmalWiederholen vor #366 abgeschlossen: wird nach dem Deployment einmal wiederholt
     *                                                 (#366, Regel 1); nur beim Lesen gesetzt
     */
    public function __construct(
        public Webseitenstand $stand,
        public Adressauswahl $auswahl,
        public array $links = [],
        public bool $mitWebsuche = false,
        public ?\DateTimeImmutable $abgerufenAm = null,
        public array $seiten = [],
        public Adressergebnis $adressen = new Adressergebnis([], false),
        public array $fundseiten = [],
        public ?string $bewerbungslink = null,
        public Abrufwiederholung $wiederholung = new Abrufwiederholung(),
        public ?Webseitensuche $vorherige = null,
        public bool $erneutGewuenscht = false,
        public ?\DateTimeImmutable $erneutAm = null,
        public bool $einmalWiederholen = false,
    ) {
    }

    public static function sucheOffen(int $sichtungId, \DateTimeImmutable $seit): self
    {
        return new self(Webseitenstand::SucheOffen, Adressauswahl::offen($sichtungId, $seit));
    }

    /**
     * @param list<string> $links
     */
    public static function abrufOffen(int $sichtungId, \DateTimeImmutable $seit, array $links, bool $mitWebsuche): self
    {
        return new self(Webseitenstand::AbrufOffen, Adressauswahl::offen($sichtungId, $seit), $links, $mitWebsuche);
    }

    public static function keineSeite(bool $mitWebsuche, \DateTimeImmutable $am): self
    {
        return new self(Webseitenstand::KeineSeite, Adressauswahl::regeln(), [], $mitWebsuche, $am);
    }

    /**
     * @param list<Webseite>        $seiten
     * @param array<string, string> $fundseiten
     * @param ?string               $bewerbungslink Seite mit einem Formular zum Bewerben (#365)
     */
    public function abgerufen(\DateTimeImmutable $am, array $seiten, Adressergebnis $adressen, array $fundseiten, ?string $bewerbungslink = null): self
    {
        return new self(Webseitenstand::Abgerufen, Adressauswahl::regeln(), $this->links, $this->mitWebsuche, $am, $seiten, $adressen, $fundseiten, $bewerbungslink, $this->wiederholung, $this->vorherige, $this->erneutGewuenscht, $this->erneutAm);
    }

    /**
     * Mit der Auswahl durch die KI. Ist damit eine Wiederholung abgeschlossen, gilt das neue Ergebnis, außer die
     * Wiederholung scheiterte (#366, Regel 6, aufgeloest()).
     */
    public function mitAuswahl(Adressauswahl $auswahl): self
    {
        return new self($this->stand, $auswahl, $this->links, $this->mitWebsuche, $this->abgerufenAm, $this->seiten, $this->adressen, $this->fundseiten, $this->bewerbungslink, $this->wiederholung, $this->vorherige, $this->erneutGewuenscht, $this->erneutAm)->aufgeloest();
    }

    /**
     * Die Links stehen fest (aus der Websuche im Abo oder nur aus der Anzeige): Abruf offen, ohne Links „keine Seite“.
     * Weitere Versuche, bisheriges Ergebnis und „Erneut suchen“ bleiben (#366).
     *
     * @param list<string> $links
     */
    public function mitLinks(int $sichtungId, array $links, bool $mitWebsuche, \DateTimeImmutable $am): self
    {
        $neu = [] === $links ? self::keineSeite($mitWebsuche, $am) : self::abrufOffen($sichtungId, $am, $links, $mitWebsuche);

        return new self($neu->stand, $neu->auswahl, $neu->links, $neu->mitWebsuche, $neu->abgerufenAm, wiederholung: [] === $links ? $this->wiederholung->ohneAusfall() : $this->wiederholung, vorherige: $this->vorherige, erneutGewuenscht: $this->erneutGewuenscht, erneutAm: $this->erneutAm)->aufgeloest();
    }

    /** Mit anderen weiteren Versuchen nach einem vorübergehenden Ausfall (#366, K6) */
    public function mitWiederholung(Abrufwiederholung $wiederholung): self
    {
        return new self($this->stand, $this->auswahl, $this->links, $this->mitWebsuche, $this->abgerufenAm, $this->seiten, $this->adressen, $this->fundseiten, $this->bewerbungslink, $wiederholung, $this->vorherige, $this->erneutGewuenscht, $this->erneutAm);
    }

    /**
     * Diese (neue, meist noch offene) Suche wiederholt $bisher (#366): Das bisherige Ergebnis bleibt sichtbar, bis das
     * neue da ist; „Erneut suchen“ ist damit begonnen. Ist die neue Suche sofort fertig (keine Seite), gilt gleich
     * aufgeloest().
     */
    public function wiederholtVon(self $bisher, Abrufwiederholung $wiederholung): self
    {
        $vorherige = $bisher->sichtbar();
        $vorherige = new self($vorherige->stand, $vorherige->auswahl, $vorherige->links, $vorherige->mitWebsuche, $vorherige->abgerufenAm, $vorherige->seiten, $vorherige->adressen, $vorherige->fundseiten, $vorherige->bewerbungslink);

        return new self($this->stand, $this->auswahl, $this->links, $this->mitWebsuche, $this->abgerufenAm, $this->seiten, $this->adressen, $this->fundseiten, $this->bewerbungslink, $wiederholung, $vorherige, false, $bisher->erneutAm)->aufgeloest();
    }

    /** „Erneut suchen“ gedrückt (#366, Regel 4): Die neue Suche beginnt beim nächsten Schritt (Worker oder Lauf) */
    public function erneutGewuenschtAm(\DateTimeImmutable $am): self
    {
        return new self($this->stand, $this->auswahl, $this->links, $this->mitWebsuche, $this->abgerufenAm, $this->seiten, $this->adressen, $this->fundseiten, $this->bewerbungslink, $this->wiederholung, $this->vorherige, true, $am);
    }

    /** Der Wunsch nach „Erneut suchen“ entfällt, weil nichts mehr zu suchen ist (#366) */
    public function ohneErneutWunsch(): self
    {
        return new self($this->stand, $this->auswahl, $this->links, $this->mitWebsuche, $this->abgerufenAm, $this->seiten, $this->adressen, $this->fundseiten, $this->bewerbungslink, $this->wiederholung, $this->vorherige, false, $this->erneutAm, $this->einmalWiederholen);
    }

    /**
     * Was der Jobsuchende sieht (#366, Regel 6): solange eine Wiederholung aussteht, das bisherige Ergebnis, sonst diese
     * Suche.
     */
    public function sichtbar(): self
    {
        return $this->istOffen() && null !== $this->vorherige ? $this->vorherige : $this;
    }

    /** Ob gerade eine Wiederholung aussteht („Erneut suchen“ gedrückt oder eine neue Suche offen, #366) */
    public function wirdWiederholt(): bool
    {
        return $this->erneutGewuenscht || ($this->istOffen() && null !== $this->vorherige);
    }

    /**
     * Ob eine Wiederholung etwas Neues bringen könnte (#366, Regel 1): abgeschlossen und nicht nur Seiten, deren Abruf die
     * robots.txt verbot.
     */
    public function istWiederholbar(): bool
    {
        if ($this->istOffen()) {
            return false;
        }

        return [] === $this->seiten || [] !== array_filter($this->seiten, static fn (Webseite $seite): bool => Abrufergebnis::RobotsVerboten !== $seite->ergebnis);
    }

    /** Ob eine Seite vorübergehend nicht erreichbar war (#366, K6) */
    public function hatVoruebergehendenAusfall(): bool
    {
        return [] !== array_filter($this->seiten, static fn (Webseite $seite): bool => Abrufergebnis::Fehlgeschlagen === $seite->ergebnis && $seite->voruebergehend);
    }

    /**
     * Ob „Erneut suchen“ heute noch geht (#366, Regel 4): abgeschlossen, nichts steht aus und heute (Europe/Berlin) noch
     * nicht gedrückt. Ob der Treffer eine Adresse hat, prüft der Aufrufer.
     */
    public function erneutMoeglichAm(\DateTimeImmutable $jetzt): bool
    {
        return !$this->istOffen() && !$this->erneutGewuenscht && !self::amSelbenTag($this->erneutAm, $jetzt);
    }

    /** Ob $erneutAm auf denselben Kalendertag (Europe/Berlin) fällt wie $jetzt („Erneut suchen“ einmal am Tag, #366) */
    public static function amSelbenTag(?\DateTimeImmutable $erneutAm, \DateTimeImmutable $jetzt): bool
    {
        $zone = new \DateTimeZone('Europe/Berlin');

        return null !== $erneutAm && $erneutAm->setTimezone($zone)->format('Y-m-d') === $jetzt->setTimezone($zone)->format('Y-m-d');
    }

    /**
     * Ist eine Wiederholung abgeschlossen, gilt das neue Ergebnis, außer sie scheiterte (#366, Regel 6): keine Seite
     * gelesen, obwohl bisher eine gelesen war, oder die Auswahl durch die KI scheiterte. Dann bleibt das bisherige, mit
     * den weiteren Versuchen der Wiederholung.
     */
    private function aufgeloest(): self
    {
        $bisher = $this->vorherige;
        if (null === $bisher || $this->istOffen()) {
            return $this;
        }
        $gescheitert = (Auswahlstand::Gescheitert === $this->auswahl->stand && Auswahlstand::Gescheitert !== $bisher->auswahl->stand)
            || (!$this->hatGeleseneSeite() && $bisher->hatGeleseneSeite());
        $gilt = $gescheitert ? $bisher : $this;

        return new self($gilt->stand, $gilt->auswahl, $gilt->links, $gilt->mitWebsuche, $gilt->abgerufenAm, $gilt->seiten, $gilt->adressen, $gilt->fundseiten, $gilt->bewerbungslink, $this->wiederholung, null, $this->erneutGewuenscht, $this->erneutAm);
    }

    /** Ob mindestens eine Seite gelesen wurde */
    public function hatGeleseneSeite(): bool
    {
        return [] !== array_filter($this->seiten, static fn (Webseite $seite): bool => $seite->istGelesen());
    }

    /** Ob noch etwas aussteht: die Suche, der Abruf oder die Auswahl durch die KI */
    public function istOffen(): bool
    {
        return $this->auswahl->istOffen();
    }

    public function firmaGenannt(): bool
    {
        foreach ($this->seiten as $seite) {
            if ($seite->firmaGenannt) {
                return true;
            }
        }

        return false;
    }

    /**
     * Die Bewerbungsadresse von der Webseite: die Adresse, die die KI gewählt hat, wenn sie auf einer abgerufenen Seite
     * steht und die festen Regeln sie keinem anderen Zweck zuordnen; sonst null (nur vorbereiten).
     */
    public function bewerbungsadresse(): ?Adressfund
    {
        if (Webseitenstand::Abgerufen !== $this->stand || Auswahlstand::Gewaehlt !== $this->auswahl->stand || null === $this->auswahl->adresse) {
            return null;
        }
        $fund = $this->adressen->nachAuswahl($this->auswahl->adresse)->bewerbungsadresse();

        return null === $fund ? null : new Adressfund($fund->adresse, Adresseinordnung::ZumBewerben, $fund->fundstelle, $fund->freemail, Fundort::Webseite);
    }

    /** Die Seite, auf der die gewählte Adresse steht */
    public function fundseite(): ?string
    {
        $fund = $this->bewerbungsadresse();

        return null === $fund ? null : ($this->fundseiten[$fund->adresse] ?? null);
    }

    /**
     * Hinweis für die Detailansicht, ohne Adressen außer der gewählten.
     */
    public function hinweis(): string
    {
        $begruendung = null === $this->auswahl->begruendung || '' === $this->auswahl->begruendung ? '' : ' Begründung: '.rtrim($this->auswahl->begruendung, '.').'.';
        $wie = $this->mitWebsuche ? 'per Websuche' : 'nur mit den Links und Mail-Domains aus der Anzeige';

        $gewaehlt = $this->bewerbungsadresse();

        return match ($this->stand) {
            Webseitenstand::SucheOffen => 'Die KI sucht die Webseite der Firma noch; bis dahin wird eine Bewerbung nur vorbereitet.',
            Webseitenstand::AbrufOffen => 'Der Jobfinder ruft die Webseite der Firma noch ab; bis dahin wird eine Bewerbung nur vorbereitet.',
            Webseitenstand::KeineSeite => 'Die Webseite der Firma wurde '.$wie.' gesucht, aber nicht gefunden.',
            Webseitenstand::Abgerufen => match (true) {
                !$this->firmaGenannt() => $this->ohneFirmenname(),
                [] === $this->adressen->funde => 'Auf der Webseite der Firma steht keine Mailadresse.',
                $this->auswahl->istOffen() => 'Die KI wählt die Bewerbungsadresse unter den Adressen auf der Webseite der Firma noch aus; bis dahin gilt keine von ihnen.',
                Auswahlstand::Gescheitert === $this->auswahl->stand => 'Die Auswahl der Bewerbungsadresse auf der Webseite der Firma durch die KI ist gescheitert; von dort gilt keine Adresse.',
                Auswahlstand::Regeln === $this->auswahl->stand => 'Auf der Webseite der Firma steht keine Adresse, die in Frage kommt.',
                null === $gewaehlt => 'Die KI hat auf der Webseite der Firma keine eindeutige Bewerbungsadresse gefunden.'.$begruendung,
                default => 'Die KI hat '.$gewaehlt->adresse.' auf der Webseite der Firma als Bewerbungsadresse gewählt.'.$begruendung,
            },
        };
    }

    /**
     * Warum keine Seite den Firmennamen nennt (#363, Regel 6): keine abgerufen, keine gelesen (nicht erreichbar, von der
     * Firma nicht erlaubt oder beides), nur kaum Text (mit oder ohne Seiten, die nicht gelesen wurden), oder die gelesenen
     * nennen ihn nicht.
     */
    private function ohneFirmenname(): string
    {
        $gelesen = array_values(array_filter($this->seiten, static fn (Webseite $seite): bool => $seite->istGelesen()));
        $ergebnisse = array_unique(array_map(static fn (Webseite $seite): string => $seite->ergebnis->value, $this->seiten));

        return match (true) {
            [] === $this->seiten => 'Es wurde keine Seite der Firma abgerufen; von dort gilt keine Adresse.',
            [] === $gelesen && [Abrufergebnis::Fehlgeschlagen->value] === array_values($ergebnisse) => 'Keine Seite der Firma war erreichbar; gelesen wurde keine, deshalb gilt von dort keine Adresse.',
            [] === $gelesen && [Abrufergebnis::RobotsVerboten->value] === array_values($ergebnisse) => 'Die Firma erlaubt den Abruf ihrer Seiten nicht (robots.txt); gelesen wurde keine, deshalb gilt von dort keine Adresse.',
            [] === $gelesen => 'Keine Seite der Firma wurde gelesen: Einige waren nicht erreichbar, bei den übrigen erlaubt die Firma den Abruf nicht (robots.txt). Von dort gilt keine Adresse.',
            [] === array_filter($gelesen, static fn (Webseite $seite): bool => !$seite->nichtLesbar) && \count($gelesen) === \count($this->seiten) => 'Die abgerufenen Seiten ergaben kaum Text (vielleicht laden sie ihn erst per JavaScript) und nennen den Firmennamen nicht; von dort gilt keine Adresse.',
            [] === array_filter($gelesen, static fn (Webseite $seite): bool => !$seite->nichtLesbar) => 'Die gelesenen Seiten ergaben kaum Text (vielleicht laden sie ihn erst per JavaScript) und nennen den Firmennamen nicht, die übrigen waren nicht erreichbar oder von der Firma nicht erlaubt; von dort gilt keine Adresse.',
            default => 'Keine gelesene Seite nennt den Firmennamen; ob sie zur Firma gehören, ist unklar, deshalb gilt keine Adresse von dort.',
        };
    }
}

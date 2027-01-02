<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Alle Adressen eines Anzeigentexts mit Einordnung und ob die Anzeige ausdrücklich das Portal verlangt (#299), auch
 * der Originalanzeige der Firma oder beider zusammen (#300), dann mit dem Bewerbungslink, falls die Originalanzeige ein
 * Formular zum Bewerben enthält.
 */
final readonly class Adressergebnis
{
    /**
     * @param list<Adressfund> $funde jede Adresse einmal, in der Reihenfolge des Texts
     */
    public function __construct(
        public array $funde,
        public bool $portalVerlangt,
        /** Link der Originalanzeige, wenn sie ein Formular zum Bewerben enthält (#300); sonst null */
        public ?string $bewerbungslink = null,
    ) {
    }

    /**
     * Dasselbe Ergebnis als Fund in der Originalanzeige der Firma (#300).
     *
     * @param ?string $bewerbungslink Link der Originalanzeige, wenn sie ein Formular zum Bewerben enthält
     */
    public function ausOriginalanzeige(?string $bewerbungslink): self
    {
        return new self(
            array_map(static fn (Adressfund $fund): Adressfund => $fund->mitFundort(Fundort::Originalanzeige), $this->funde),
            $this->portalVerlangt,
            $bewerbungslink,
        );
    }

    /**
     * Anzeigentext (dieses Ergebnis) und Originalanzeige der Firma zusammen (#300, Konzept § 4.12): Nennt der Text eine
     * Bewerbungsadresse, bleibt es beim Text. Sonst zählen die Adressen beider (dieselbe Adresse einmal mit der besten
     * Einordnung, bei gleicher die aus dem Text), und verlangt einer von beiden das Portal, gibt es keine
     * Bewerbungsadresse. Der Bewerbungslink kommt aus der Originalanzeige.
     */
    public function mitOriginalanzeige(self $originalanzeige): self
    {
        if (Adressstand::Bewerbungsadresse === $this->stand()) {
            return $this;
        }
        $funde = [];
        foreach ([...$this->funde, ...$originalanzeige->funde] as $fund) {
            $bisher = $funde[$fund->adresse] ?? null;
            if (null === $bisher || $fund->einordnung->rang() > $bisher->einordnung->rang()) {
                $funde[$fund->adresse] = $fund;
            }
        }

        return new self(array_values($funde), $this->portalVerlangt || $originalanzeige->portalVerlangt, $originalanzeige->bewerbungslink ?? $this->bewerbungslink);
    }

    /**
     * Dazu die Bewerbungsadresse von der Webseite der Firma (#327, F1): nur, wenn dieses Ergebnis (Text und
     * Originalanzeige) keine Bewerbungsadresse nennt und kein Portal verlangt. Dann ist die Adresse von der Webseite die
     * einzige zum Bewerben; andere Adressen zum Bewerben (etwa mehrere im Text) gelten als unklar. Den Bewerbungslink
     * der Webseite (#365, Regel 3) übernimmt es, wenn es noch keinen hat (etwa aus der Originalanzeige).
     */
    public function mitWebseite(Webseitensuche $webseite): self
    {
        $fund = $webseite->bewerbungsadresse();
        $link = $this->bewerbungslink ?? $webseite->bewerbungslink;
        if (null === $fund || $this->portalVerlangt || Adressstand::Bewerbungsadresse === $this->stand()) {
            return $link === $this->bewerbungslink ? $this : new self($this->funde, $this->portalVerlangt, $link);
        }
        $funde = [];
        foreach ($this->funde as $bisher) {
            if ($bisher->adresse === $fund->adresse) {
                continue;
            }
            $funde[] = Adresseinordnung::ZumBewerben === $bisher->einordnung
                ? new Adressfund($bisher->adresse, Adresseinordnung::Unklar, $bisher->fundstelle, $bisher->freemail, $bisher->fundort, $bisher->vonKi)
                : $bisher;
        }
        $funde[] = $fund;

        return new self($funde, false, $link);
    }

    /**
     * Steht in Zeile, Überschrift und Umgebung der übrigen Adressen statt einer Adresse, die ohneDomain() entfernt (#365,
     * K7; Mängelliste 2 zu PR #374).
     */
    public const string ENTFERNT = '[Adresse des Jobportals entfernt]';

    /**
     * Eine Mailadresse irgendwo in einem Text, auch verschleiert („name (at) firma (dot) de“, „name [at] firma [punkt]
     * de“, Leerzeichen um das @), wie Bewerbungsadresssuche sie findet.
     */
    private const string ADRESSE_IM_TEXT = '/[\p{L}\p{N}._%+-]+(?:\s*[(\[{<]\s*(?:at|ät|@)\s*[)\]}>]\s*|\s*@\s*)[\p{L}\p{N}-]+(?:(?:\.|\s*[(\[{<]\s*(?:dot|punkt)\s*[)\]}>]\s*)[\p{L}\p{N}-]+)*/iu';

    /**
     * Dasselbe Ergebnis ohne die Adressen einer Domain samt Subdomains (#365, K7: Adressen eines Jobportals zählen nie).
     * Auch in Zeile, Überschrift und Umgebung der übrigen Adressen werden sie unkenntlich gemacht (ENTFERNT), damit sie
     * weder gespeichert werden noch an die KI gehen (Mängelliste 2 zu PR #374).
     */
    public function ohneDomain(string $domain): self
    {
        $domain = strtolower($domain);
        $funde = [];
        foreach ($this->funde as $fund) {
            if (self::gehoertZu($fund->adresse, $domain)) {
                continue;
            }
            $funde[] = new Adressfund(
                $fund->adresse,
                $fund->einordnung,
                self::unkenntlich($fund->fundstelle, $domain),
                $fund->freemail,
                $fund->fundort,
                $fund->vonKi,
                self::unkenntlich($fund->ueberschrift, $domain),
                self::unkenntlich($fund->davor, $domain),
                self::unkenntlich($fund->danach, $domain),
            );
        }

        return new self($funde, $this->portalVerlangt, $this->bewerbungslink);
    }

    /**
     * Nach der Auswahl durch die KI (Korrektur zu #300): Die gewählte Adresse ist die einzige zum Bewerben, andere
     * Adressen zum Bewerben gelten als unklar. Ohne Auswahl (null) oder mit einer Adresse, die nicht unter den Funden
     * steht, ist keine Adresse zum Bewerben; eine solche Adresse wird verworfen und nicht aufgenommen. Ebenso verworfen
     * wird eine Adresse, die die festen Regeln einem anderen Zweck zuordnen (Datenschutz, Teilen der Stelle, Rückfragen
     * …; Festlegung 1, nicht nur per Prompt). Verlangt die Anzeige das Portal, bleibt es dabei.
     */
    public function nachAuswahl(?string $adresse): self
    {
        if (null !== $adresse && $this->istAndererZweck($adresse)) {
            $adresse = null;
        }

        return new self(
            array_map(static fn (Adressfund $fund): Adressfund => match (true) {
                $fund->adresse === $adresse => new Adressfund($fund->adresse, Adresseinordnung::ZumBewerben, $fund->fundstelle, $fund->freemail, $fund->fundort),
                Adresseinordnung::ZumBewerben === $fund->einordnung => new Adressfund($fund->adresse, Adresseinordnung::Unklar, $fund->fundstelle, $fund->freemail, $fund->fundort),
                default => $fund,
            }, $this->funde),
            $this->portalVerlangt,
            $this->bewerbungslink,
        );
    }

    public function stand(): Adressstand
    {
        if ($this->portalVerlangt) {
            return Adressstand::PortalVerlangt;
        }
        $zumBewerben = \count($this->mit(Adresseinordnung::ZumBewerben));

        return match (true) {
            1 === $zumBewerben => Adressstand::Bewerbungsadresse,
            $zumBewerben > 1 => Adressstand::Mehrdeutig,
            [] !== $this->mit(Adresseinordnung::Unklar) => Adressstand::Unklar,
            [] !== $this->funde => Adressstand::AndererZweck,
            default => Adressstand::Keine,
        };
    }

    /**
     * Die erkannte Bewerbungsadresse: die einzige Adresse zum Bewerben, wenn die Anzeige kein Portal verlangt.
     */
    public function bewerbungsadresse(): ?Adressfund
    {
        return Adressstand::Bewerbungsadresse === $this->stand() ? $this->mit(Adresseinordnung::ZumBewerben)[0] : null;
    }

    /**
     * Ob die festen Regeln diese Adresse einem anderen Zweck zuordnen; dann darf sie keine Auswahl zum Bewerben machen.
     */
    public function istAndererZweck(string $adresse): bool
    {
        foreach ($this->funde as $fund) {
            if ($fund->adresse === $adresse) {
                return Adresseinordnung::AndererZweck === $fund->einordnung;
            }
        }

        return false;
    }

    /** Ob die Adresse (aufgelöst, in Kleinbuchstaben) zur Domain oder einer ihrer Subdomains gehört */
    private static function gehoertZu(string $adresse, string $domain): bool
    {
        $host = rtrim(strtolower(substr($adresse, (int) strrpos($adresse, '@') + 1)), '.');

        return $host === $domain || str_ends_with($host, '.'.$domain);
    }

    /** Der Text mit ENTFERNT statt jeder Adresse der Domain, auch einer verschleiert geschriebenen */
    private static function unkenntlich(string $text, string $domain): string
    {
        if ('' === $text) {
            return $text;
        }

        return (string) preg_replace_callback(self::ADRESSE_IM_TEXT, static function (array $treffer) use ($domain): string {
            $adresse = (string) preg_replace('/\s*[(\[{<]\s*(?:at|ät|@)\s*[)\]}>]\s*/iu', '@', $treffer[0]);
            $adresse = (string) preg_replace('/\s*[(\[{<]\s*(?:dot|punkt)\s*[)\]}>]\s*/iu', '.', $adresse);
            $adresse = (string) preg_replace('/\s+/u', '', $adresse);

            return self::gehoertZu($adresse, $domain) ? self::ENTFERNT : $treffer[0];
        }, $text);
    }

    /**
     * @return list<Adressfund>
     */
    private function mit(Adresseinordnung $einordnung): array
    {
        return array_values(array_filter($this->funde, static fn (Adressfund $fund): bool => $fund->einordnung === $einordnung));
    }
}

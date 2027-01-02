<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stellenansicht;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;

/**
 * Speichert das Ergebnis des Abrufs der Originalanzeige an der Anzeige (#300, Konzept § 4.12, § 5) und liest es für
 * die Anzeigen, die ein Jobsuchender sehen darf (Stellenansicht). Link, Ergebnis, Adressen samt Einordnung, Fundstelle
 * und Freemail, „Portal verlangt“ und Bewerbungslink stehen als JSON verschlüsselt mit LLM_KEY_SCHLUESSEL wie die im
 * Anzeigentext erkannten Adressen (Bewerbungsadressenablage); der Zeitpunkt des Abrufs steht unverschlüsselt daneben.
 * Seit der Korrektur zu #300 (Format 2) steht dort auch die Auswahl durch die KI; ein Ergebnis im Format 1 (vor der
 * Korrektur) gilt nach den Regeln. Seit #366 (Format 3) stehen dort auch, ob der Abruf vorübergehend scheiterte, und die
 * weiteren Versuche danach (K6), das bisherige Ergebnis, solange nach einem weiteren Abruf die Auswahl der KI aussteht
 * (Regel 6), und „Erneut suchen“ (Regel 4); ein Ergebnis in Format 1 oder 2 wurde vor #366 abgeschlossen und wird nach dem
 * Deployment einmal wiederholt (Regel 1, Originalanzeige::$einmalWiederholen).
 */
final readonly class Originalanzeigenablage
{
    private const int FORMAT = 3;

    /** Mit Auswahl, aber vor #366 geschrieben: einmal zu wiederholen */
    private const int FORMAT_VOR_WIEDERHOLUNG = 2;

    /** Ohne Auswahl, vor der Korrektur zu #300 geschrieben; gilt nach den Regeln */
    private const int FORMAT_OHNE_AUSWAHL = 1;

    public function __construct(
        private ApiKeyVerschluesselung $verschluesselung,
    ) {
    }

    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    /**
     * @throws \App\Service\Llm\ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function speichern(Anzeige $anzeige, Originalanzeige $originalanzeige): void
    {
        $anzeige->originalanzeigeSetzen($this->verschluesselt($originalanzeige), $originalanzeige->abgerufenAm);
    }

    /**
     * Ersetzt das schon gespeicherte Ergebnis, etwa mit der Auswahl durch die KI. Der Zeitpunkt des Abrufs ist der des
     * Ergebnisses: meist derselbe, nach einem gescheiterten weiteren Abruf wieder der des bisherigen (#366, Regel 6).
     *
     * @throws \App\Service\Llm\ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function aktualisieren(Anzeige $anzeige, Originalanzeige $originalanzeige): void
    {
        if ($anzeige->getOriginalanzeigeAbgerufenAm() == $originalanzeige->abgerufenAm) {
            $anzeige->originalanzeigeAktualisieren($this->verschluesselt($originalanzeige));

            return;
        }
        $anzeige->originalanzeigeErneuern($this->verschluesselt($originalanzeige), $originalanzeige->abgerufenAm);
    }

    private function verschluesselt(Originalanzeige $originalanzeige): string
    {
        $vorherige = $originalanzeige->vorherige;

        return $this->verschluesselung->verschluesseln(json_encode([
            'format' => self::FORMAT,
            ...self::alsDaten($originalanzeige),
            // Das bisherige Ergebnis, solange die Auswahl der KI nach einem weiteren Abruf aussteht (#366, Regel 6)
            'vorherige' => null === $vorherige ? null : ['abgerufen_am' => $vorherige->abgerufenAm->format(\DateTimeInterface::ATOM), ...self::alsDaten($vorherige)],
            'erneut_gewuenscht' => $originalanzeige->erneutGewuenscht,
            'erneut_am' => $originalanzeige->erneutAm?->format(\DateTimeInterface::ATOM),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, mixed>
     */
    private static function alsDaten(Originalanzeige $originalanzeige): array
    {
        $adressen = $originalanzeige->adressen;

        return [
            'link' => $originalanzeige->link,
            'ergebnis' => $originalanzeige->ergebnis->value,
            'portal_verlangt' => $adressen->portalVerlangt,
            'bewerbungslink' => $adressen->bewerbungslink,
            'funde' => array_map(static fn (Adressfund $fund): array => [
                'adresse' => $fund->adresse,
                'einordnung' => $fund->einordnung->value,
                'fundstelle' => $fund->fundstelle,
                'freemail' => $fund->freemail,
                ...self::umgebungAlsDaten($fund),
            ], $adressen->funde),
            'auswahl' => self::auswahlAlsDaten($originalanzeige->auswahl),
            'voruebergehend' => $originalanzeige->voruebergehend,
            'wiederholung' => $originalanzeige->wiederholung->alsDaten(),
        ];
    }

    /**
     * Das gespeicherte Ergebnis; null, wenn die Originalanzeige nicht abgerufen wurde oder sich das Ergebnis nicht lesen
     * lässt (anderer Schlüssel, unbekanntes Format).
     */
    public function lesen(Anzeige $anzeige): ?Originalanzeige
    {
        $verschluesselt = $anzeige->getOriginalanzeige();
        $am = $anzeige->getOriginalanzeigeAbgerufenAm();
        if (null === $verschluesselt || null === $am) {
            return null;
        }
        try {
            $daten = json_decode($this->verschluesselung->entschluesseln($verschluesselt), true, 10, \JSON_THROW_ON_ERROR);
        } catch (ApiKeyNichtEntschluesselbar|\JsonException) {
            return null;
        }
        if (!\is_array($daten)) {
            return null;
        }
        $format = $daten['format'] ?? null;
        $originalanzeige = self::ausDaten($daten, $format, $am);
        if (null === $originalanzeige) {
            return null;
        }
        $vorherige = null;
        if (\is_array($daten['vorherige'] ?? null)) {
            $vorherigeAm = \is_string($daten['vorherige']['abgerufen_am'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['vorherige']['abgerufen_am']) : false;
            $vorherige = false === $vorherigeAm ? null : self::ausDaten($daten['vorherige'], self::FORMAT, $vorherigeAm);
            if (null === $vorherige) {
                return null;
            }
        }
        $erneutAm = \is_string($daten['erneut_am'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['erneut_am']) : null;

        return new Originalanzeige(
            $originalanzeige->link, $am, $originalanzeige->ergebnis, $originalanzeige->adressen, $originalanzeige->auswahl,
            $originalanzeige->voruebergehend, $originalanzeige->wiederholung,
            self::FORMAT !== $format,
            $vorherige,
            true === ($daten['erneut_gewuenscht'] ?? false),
            $erneutAm instanceof \DateTimeImmutable ? $erneutAm : null,
        );
    }

    /**
     * Ein Ergebnis ohne bisheriges und ohne „Erneut suchen“; null, wenn sich die Daten nicht lesen lassen.
     *
     * @param array<mixed> $daten
     */
    private static function ausDaten(array $daten, mixed $format, \DateTimeImmutable $am): ?Originalanzeige
    {
        $ergebnis = \is_string($daten['ergebnis'] ?? null) ? Abrufergebnis::tryFrom($daten['ergebnis']) : null;
        $auswahl = match ($format) {
            self::FORMAT_OHNE_AUSWAHL => Adressauswahl::regeln(),
            self::FORMAT_VOR_WIEDERHOLUNG, self::FORMAT => self::auswahlAusDaten($daten['auswahl'] ?? null),
            default => null,
        };
        if (null === $auswahl || null === $ergebnis || !\is_string($daten['link'] ?? null)
            || !\is_bool($daten['portal_verlangt'] ?? null) || !\is_array($daten['funde'] ?? null)
            || (null !== ($daten['bewerbungslink'] ?? null) && !\is_string($daten['bewerbungslink']))) {
            return null;
        }
        $funde = [];
        foreach ($daten['funde'] as $fund) {
            $einordnung = \is_array($fund) && \is_string($fund['einordnung'] ?? null) ? Adresseinordnung::tryFrom($fund['einordnung']) : null;
            if (!\is_array($fund) || null === $einordnung || !\is_string($fund['adresse'] ?? null) || !\is_string($fund['fundstelle'] ?? null) || !\is_bool($fund['freemail'] ?? null)) {
                return null;
            }
            $funde[] = self::umgebungAusDaten($fund, new Adressfund($fund['adresse'], $einordnung, $fund['fundstelle'], $fund['freemail'], Fundort::Originalanzeige));
        }
        /** @var ?string $bewerbungslink */
        $bewerbungslink = $daten['bewerbungslink'] ?? null;

        return new Originalanzeige(
            $daten['link'], $am, $ergebnis, new Adressergebnis($funde, $daten['portal_verlangt'], $bewerbungslink), $auswahl,
            true === ($daten['voruebergehend'] ?? false),
            Abrufwiederholung::ausDaten($daten['wiederholung'] ?? null),
        );
    }

    /**
     * Überschrift und Umgebung einer Adresse (#364) bleiben wie ihre Zeile an der Anzeige, bis diese gelöscht wird
     * (Entscheidung des PO vom 01.01.2027): So lässt sich die Anfrage für das Claude-Abo und für ein anderes Konto, das
     * die Auswahl übernimmt, neu bauen, und später nachvollziehen, warum die KI so gewählt hat.
     *
     * @return array<string, string>
     */
    public static function umgebungAlsDaten(Adressfund $fund): array
    {
        if ('' === $fund->ueberschrift && '' === $fund->davor && '' === $fund->danach) {
            return [];
        }

        return ['ueberschrift' => $fund->ueberschrift, 'davor' => $fund->davor, 'danach' => $fund->danach];
    }

    /**
     * @param array<mixed> $daten
     */
    public static function umgebungAusDaten(array $daten, Adressfund $fund): Adressfund
    {
        $text = static fn (string $schluessel): string => \is_string($daten[$schluessel] ?? null) ? $daten[$schluessel] : '';

        return new Adressfund($fund->adresse, $fund->einordnung, $fund->fundstelle, $fund->freemail, $fund->fundort, $fund->vonKi, $text('ueberschrift'), $text('davor'), $text('danach'));
    }

    /**
     * @return array<string, string|int|null>
     */
    private static function auswahlAlsDaten(Adressauswahl $auswahl): array
    {
        return [
            'stand' => $auswahl->stand->value,
            'adresse' => $auswahl->adresse,
            'begruendung' => $auswahl->begruendung,
            'sichtung' => $auswahl->sichtungId,
            'seit' => $auswahl->seit?->format(\DateTimeInterface::ATOM),
            'erneut_ab' => $auswahl->erneutAb?->format(\DateTimeInterface::ATOM),
        ];
    }

    private static function auswahlAusDaten(mixed $daten): ?Adressauswahl
    {
        $stand = \is_array($daten) && \is_string($daten['stand'] ?? null) ? Auswahlstand::tryFrom($daten['stand']) : null;
        if (!\is_array($daten) || null === $stand) {
            return null;
        }
        $adresse = $daten['adresse'] ?? null;
        $begruendung = $daten['begruendung'] ?? null;
        $sichtung = $daten['sichtung'] ?? null;
        $seit = \is_string($daten['seit'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['seit']) : null;
        // Erst seit der Nachbesserung zu #300; fehlt sie, ist die Auswahl nicht zurückgestellt
        $erneutAb = \is_string($daten['erneut_ab'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['erneut_ab']) : null;

        return match ($stand) {
            Auswahlstand::Regeln => Adressauswahl::regeln(),
            Auswahlstand::Gescheitert => Adressauswahl::gescheitert(),
            Auswahlstand::Gewaehlt => (null === $adresse || \is_string($adresse)) && \is_string($begruendung) ? Adressauswahl::gewaehlt($adresse, $begruendung) : null,
            Auswahlstand::Offen => \is_int($sichtung) && $seit instanceof \DateTimeImmutable ? Adressauswahl::offen($sichtung, $seit, $erneutAb instanceof \DateTimeImmutable ? $erneutAb : null) : null,
        };
    }

    /**
     * Das Ergebnis aus der ersten Anzeige der Stellenansicht, die eins hat; nur Anzeigen, die der Jobsuchende sehen darf.
     */
    public function fuerAnsicht(Stellenansicht $ansicht): ?Originalanzeige
    {
        return $this->mitAnzeige($ansicht)[1] ?? null;
    }

    /**
     * Wie fuerAnsicht(), dazu die Anzeige, an der das Ergebnis steht (für einen weiteren Abruf, #366).
     *
     * @return ?array{Anzeige, Originalanzeige}
     */
    public function mitAnzeige(Stellenansicht $ansicht): ?array
    {
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $originalanzeige = $this->lesen($anzeige);
            if (null !== $originalanzeige) {
                return [$anzeige, $originalanzeige];
            }
        }

        return null;
    }

    /**
     * Ob die Originalanzeige zu einer der Anzeigen, die der Jobsuchende sehen darf, schon abgerufen wurde, auch wenn
     * sich das Ergebnis nicht mehr lesen lässt.
     */
    public function istAbgerufen(Stellenansicht $ansicht): bool
    {
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            if (null !== $anzeige->getOriginalanzeigeAbgerufenAm()) {
                return true;
            }
        }

        return false;
    }
}

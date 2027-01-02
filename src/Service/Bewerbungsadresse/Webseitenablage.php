<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Stellenansicht;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;

/**
 * Speichert die Suche nach der Bewerbungsadresse auf der Webseite der Firma an der Anzeige (#327, Konzept § 4.12, § 5),
 * als JSON verschlüsselt mit LLM_KEY_SCHLUESSEL wie die Ergebnisse der Originalanzeige (Originalanzeigenablage), und liest
 * sie für die Anzeigen, die ein Jobsuchender sehen darf (Stellenansicht).
 */
final readonly class Webseitenablage
{
    private const int FORMAT = 1;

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
    public function speichern(Anzeige $anzeige, Webseitensuche $suche): void
    {
        $auswahl = $suche->auswahl;
        $anzeige->webseitensucheSetzen($this->verschluesselung->verschluesseln(json_encode([
            'format' => self::FORMAT,
            'stand' => $suche->stand->value,
            'links' => $suche->links,
            'mit_websuche' => $suche->mitWebsuche,
            'abgerufen_am' => $suche->abgerufenAm?->format(\DateTimeInterface::ATOM),
            'seiten' => array_map(static fn (Webseite $seite): array => [
                'url' => $seite->url,
                'ergebnis' => $seite->ergebnis->value,
                'firma_genannt' => $seite->firmaGenannt,
                'nicht_lesbar' => $seite->nichtLesbar,
            ], $suche->seiten),
            'portal_verlangt' => $suche->adressen->portalVerlangt,
            'funde' => array_map(static fn (Adressfund $fund): array => [
                'adresse' => $fund->adresse,
                'einordnung' => $fund->einordnung->value,
                'fundstelle' => $fund->fundstelle,
                'freemail' => $fund->freemail,
                'seite' => $suche->fundseiten[$fund->adresse] ?? null,
                ...Originalanzeigenablage::umgebungAlsDaten($fund),
            ], $suche->adressen->funde),
            'bewerbungslink' => $suche->bewerbungslink,
            'auswahl' => [
                'stand' => $auswahl->stand->value,
                'adresse' => $auswahl->adresse,
                'begruendung' => $auswahl->begruendung,
                'sichtung' => $auswahl->sichtungId,
                'seit' => $auswahl->seit?->format(\DateTimeInterface::ATOM),
                'erneut_ab' => $auswahl->erneutAb?->format(\DateTimeInterface::ATOM),
            ],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)));
    }

    /**
     * Die gespeicherte Suche; null, wenn nicht gesucht wurde oder sie sich nicht lesen lässt.
     */
    public function lesen(Anzeige $anzeige): ?Webseitensuche
    {
        $verschluesselt = $anzeige->getWebseitensuche();
        if (null === $verschluesselt) {
            return null;
        }
        try {
            $daten = json_decode($this->verschluesselung->entschluesseln($verschluesselt), true, 8, \JSON_THROW_ON_ERROR);
        } catch (ApiKeyNichtEntschluesselbar|\JsonException) {
            return null;
        }
        if (!\is_array($daten) || self::FORMAT !== ($daten['format'] ?? null)) {
            return null;
        }
        $stand = \is_string($daten['stand'] ?? null) ? Webseitenstand::tryFrom($daten['stand']) : null;
        $auswahl = self::auswahlAusDaten($daten['auswahl'] ?? null);
        $links = $daten['links'] ?? null;
        $am = \is_string($daten['abgerufen_am'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['abgerufen_am']) : null;
        if (null === $stand || null === $auswahl || !\is_array($links) || !\is_bool($daten['mit_websuche'] ?? null)
            || !\is_bool($daten['portal_verlangt'] ?? null) || !\is_array($daten['seiten'] ?? null) || !\is_array($daten['funde'] ?? null)) {
            return null;
        }
        $links = array_values(array_filter($links, \is_string(...)));
        $seiten = [];
        foreach ($daten['seiten'] as $seite) {
            $ergebnis = \is_array($seite) && \is_string($seite['ergebnis'] ?? null) ? Abrufergebnis::tryFrom($seite['ergebnis']) : null;
            if (!\is_array($seite) || null === $ergebnis || !\is_string($seite['url'] ?? null) || !\is_bool($seite['firma_genannt'] ?? null)) {
                return null;
            }
            // „nicht_lesbar“ gibt es erst seit #363; ältere Suchen gelten als lesbar
            $seiten[] = new Webseite($seite['url'], $ergebnis, $seite['firma_genannt'], true === ($seite['nicht_lesbar'] ?? false));
        }
        $funde = [];
        $fundseiten = [];
        foreach ($daten['funde'] as $fund) {
            $einordnung = \is_array($fund) && \is_string($fund['einordnung'] ?? null) ? Adresseinordnung::tryFrom($fund['einordnung']) : null;
            if (!\is_array($fund) || null === $einordnung || !\is_string($fund['adresse'] ?? null) || !\is_string($fund['fundstelle'] ?? null) || !\is_bool($fund['freemail'] ?? null)) {
                return null;
            }
            $funde[] = Originalanzeigenablage::umgebungAusDaten($fund, new Adressfund($fund['adresse'], $einordnung, $fund['fundstelle'], $fund['freemail'], Fundort::Webseite));
            if (\is_string($fund['seite'] ?? null)) {
                $fundseiten[$fund['adresse']] = $fund['seite'];
            }
        }

        // „bewerbungslink“ gibt es erst seit #365; ältere Suchen haben keinen
        $bewerbungslink = \is_string($daten['bewerbungslink'] ?? null) ? $daten['bewerbungslink'] : null;

        return new Webseitensuche($stand, $auswahl, $links, $daten['mit_websuche'], $am instanceof \DateTimeImmutable ? $am : null, $seiten, new Adressergebnis($funde, $daten['portal_verlangt']), $fundseiten, $bewerbungslink);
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
        $erneutAb = \is_string($daten['erneut_ab'] ?? null) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $daten['erneut_ab']) : null;

        return match ($stand) {
            Auswahlstand::Regeln => Adressauswahl::regeln(),
            Auswahlstand::Gescheitert => Adressauswahl::gescheitert(),
            Auswahlstand::Gewaehlt => (null === $adresse || \is_string($adresse)) && \is_string($begruendung) ? Adressauswahl::gewaehlt($adresse, $begruendung) : null,
            Auswahlstand::Offen => \is_int($sichtung) && $seit instanceof \DateTimeImmutable ? Adressauswahl::offen($sichtung, $seit, $erneutAb instanceof \DateTimeImmutable ? $erneutAb : null) : null,
        };
    }

    /**
     * Die Suche an einer der Anzeigen, die der Jobsuchende sehen darf; null, wenn für keine gesucht wurde.
     */
    public function fuerAnsicht(Stellenansicht $ansicht): ?Webseitensuche
    {
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            $suche = $this->lesen($anzeige);
            if (null !== $suche) {
                return $suche;
            }
        }

        return null;
    }

    /**
     * Ob für eine der Anzeigen, die der Jobsuchende sehen darf, schon gesucht wurde, auch wenn sich das Ergebnis nicht
     * mehr lesen lässt (höchstens einmal je Anzeige).
     */
    public function istGesucht(Stellenansicht $ansicht): bool
    {
        foreach ($ansicht->getAnzeigen() as $anzeige) {
            if (null !== $anzeige->getWebseitensuche()) {
                return true;
            }
        }

        return false;
    }
}

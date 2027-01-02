<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Zählt über alle Treffer, wie viele eine Bewerbungsadresse haben (#299, `app:bewerbungsadressen:zaehlen`), getrennt
 * nach Anzeigentext und Originalanzeige der Firma (#300), im Anzeigentext nach festen Regeln und Lesen durch die KI
 * (#326) und von der Webseite der Firma (#327). Gibt keine Adressen aus, nur Zahlen. Je Treffer zählt der
 * Text, den sein Jobsuchender sehen darf, mit den an der Anzeige gespeicherten Adressen (Bewerbungsadressenablage), und
 * der Abruf der Originalanzeige an einer seiner Anzeigen (Originalanzeigenablage). „Insgesamt“ zählt die Adresse, die
 * gilt (Bewerbungsadressen::geltend()): solange das Lesen durch die KI aussteht, ohne die Originalanzeige. Speichert nichts.
 */
final readonly class Bewerbungsadresszaehlung
{
    private const int STAPEL = 200;

    public function __construct(
        private Bewerbungsadressenablage $ablage,
        private Originalanzeigenablage $originalanzeigen,
        private Textlesungsablage $textlesungen,
        private Webseitenablage $webseiten,
        private EntityManagerInterface $entityManager,
        private BewertungRepository $bewertungen,
    ) {
    }

    public function zaehlen(): Bewerbungsadresszahlen
    {
        /** @var list<int> $ids */
        $ids = $this->entityManager->createQuery('SELECT s.id FROM '.Sichtung::class.' s WHERE s.istTreffer = true ORDER BY s.id')
            ->getSingleColumnResult();

        $nachStand = array_fill_keys(array_map(static fn (Adressstand $stand): string => $stand->value, Adressstand::cases()), 0);
        $freemail = 0;
        $geaendert = 0;
        $entfernt = 0;
        $abrufe = [];
        $adresseOriginal = 0;
        $freemailOriginal = 0;
        $bewerbungslink = 0;
        $insgesamt = array_fill_keys(array_map(static fn (Fundort $fundort): string => $fundort->value, Fundort::cases()), 0);
        $lesungen = array_fill_keys(Bewerbungsadresszahlen::TEXTLESUNGEN, 0);
        $insgesamtKi = 0;
        $webseiten = array_fill_keys(array_keys(Bewerbungsadresszahlen::WEBSEITEN), 0);
        foreach (array_chunk($ids, self::STAPEL) as $stapel) {
            /** @var list<Sichtung> $sichtungen */
            $sichtungen = $this->entityManager->getRepository(Sichtung::class)->findBy(['id' => $stapel]);
            $bewertungen = $this->bewertungen->aktuelleVonSichtungen($stapel);
            foreach ($sichtungen as $sichtung) {
                $ansicht = $sichtung->getStellenansicht();
                $regeln = $this->ablage->fuerAnsicht($ansicht);
                ++$nachStand[$regeln->stand()->value];
                if (true === $regeln->bewerbungsadresse()?->freemail) {
                    ++$freemail;
                }
                $textlesung = $this->textlesungen->fuerAnsicht($ansicht);
                // Las die KI nur wegen der Ansprechpartner (#331: die Regeln nennen schon eine Adresse oder das Portal), zählt
                // das hier nicht
                $lesung = $textlesung?->adressauswahlNach($regeln);
                if (null !== $lesung) {
                    ++$lesungen[self::lesung($lesung)];
                }
                $originalanzeige = $this->originalanzeigen->fuerAnsicht($ansicht)?->sichtbar();
                if (null !== $originalanzeige) {
                    $abrufe[$originalanzeige->ergebnis->value] = ($abrufe[$originalanzeige->ergebnis->value] ?? 0) + 1;
                    $firma = $originalanzeige->wirksameAdressen()->bewerbungsadresse();
                    if (null !== $firma) {
                        ++$adresseOriginal;
                        $freemailOriginal += $firma->freemail ? 1 : 0;
                    }
                }
                // Dieselbe Regel wie Versand und Detailansicht (F1): Steht das Lesen aus, zählt die Originalanzeige nicht
                $passt = PassenderTreffer::ist($sichtung, ($bewertungen[(int) $sichtung->getId()] ?? null)?->getScore());
                $stehtAus = $this->textlesungen->stehtAus($ansicht, $textlesung, $regeln, $passt);
                $webseite = $this->webseiten->fuerAnsicht($ansicht);
                if (null !== $webseite) {
                    ++$webseiten[self::webseite($webseite)];
                }
                $zusammen = Bewerbungsadressen::geltend($regeln, $textlesung, $stehtAus, $originalanzeige, $webseite);
                // Der Bewerbungslink ist keine Adresse: Er zählt auch, solange das Lesen aussteht
                if (null !== ($zusammen->bewerbungslink ?? ($stehtAus ? $originalanzeige?->adressen->bewerbungslink : null))) {
                    ++$bewerbungslink;
                }
                $bewerbungsadresse = $zusammen->bewerbungsadresse();
                if (null !== $bewerbungsadresse) {
                    $bewerbungsadresse->vonKi ? ++$insgesamtKi : ++$insgesamt[$bewerbungsadresse->fundort->value];
                }
                if (null !== $sichtung->getBewerbungsadresseGeaendertAm()) {
                    null === $sichtung->getBewerbungsadresse() ? ++$entfernt : ++$geaendert;
                }
            }
            $this->entityManager->clear();
        }

        return new Bewerbungsadresszahlen(
            \count($ids), $nachStand, $freemail, $geaendert, $entfernt,
            $abrufe, $adresseOriginal, $freemailOriginal, $bewerbungslink,
            $insgesamt[Fundort::Anzeigentext->value], $insgesamt[Fundort::Originalanzeige->value],
            $lesungen, $insgesamtKi,
            $webseiten, $insgesamt[Fundort::Webseite->value],
        );
    }

    private static function webseite(Webseitensuche $suche): string
    {
        return match (true) {
            $suche->istOffen() => 'aussteht',
            Webseitenstand::KeineSeite === $suche->stand => 'keine_seite',
            !$suche->firmaGenannt() => 'firma_nicht_genannt',
            Auswahlstand::Gescheitert === $suche->auswahl->stand => 'gescheitert',
            null !== $suche->bewerbungsadresse() => 'adresse',
            default => 'keine',
        };
    }

    private static function lesung(Adressauswahl $auswahl): string
    {
        return match (true) {
            $auswahl->istOffen() => 'aussteht',
            Auswahlstand::Gescheitert === $auswahl->stand => 'gescheitert',
            $auswahl->mailAusgeschlossen => 'mail_ausgeschlossen',
            null !== $auswahl->adresse => 'adresse',
            default => 'keine',
        };
    }
}

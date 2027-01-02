<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Service\Sichtungsliste\Sichtungsfilter;
use App\Service\Trefferliste\Passungsgruppe;
use App\Service\Trefferliste\Trefferfilter;
use App\Service\Trefferliste\Treffersortierung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Sichtung>
 */
class SichtungRepository extends ServiceEntityRepository
{
    /**
     * Das Arbeitsmodell der Stelle, wie der Jobsuchende der Sichtung es sieht (wie Stelle::fuer(), #293): remote, hybrid
     * oder vor Ort der Stelle bleiben; sonst gilt das seiner eigenen privaten Anzeigen, eine genaue Angabe vor
     * „Homeoffice möglich“, dann die zuletzt gesehene, bei Gleichstand die zuerst angelegte.
     */
    private const string ARBEITSMODELL_FUER_IHN = "(CASE WHEN st.arbeitsmodell IN ('remote', 'hybrid', 'vor_ort') THEN st.arbeitsmodell ELSE COALESCE(("
        .'SELECT a.arbeitsmodell FROM anzeige a WHERE a.stelle_id = st.id AND a.hinzugefuegt_von_id = si.jobsuchender_id AND a.arbeitsmodell IS NOT NULL'
        ." ORDER BY CASE WHEN a.arbeitsmodell = 'homeoffice_moeglich' THEN 1 ELSE 0 END, a.zuletzt_gesehen DESC, a.id ASC LIMIT 1"
        .'), st.arbeitsmodell) END)';

    /**
     * SQL-Bedingung „für den Jobsuchenden `:jobsuchender` noch ausgeschrieben“ an der Stelle `st` (Konzept § 4.4
     * Punkt 4, B2): eine aktive Anzeige, die nicht privat ist, oder eine eigene aktive private Anzeige. Wie
     * Stellenansicht::istAusgeschrieben().
     */
    private const string NOCH_AUSGESCHRIEBEN = '(st.nicht_mehr_ausgeschrieben_seit IS NULL OR EXISTS ('
        .'SELECT 1 FROM anzeige ea WHERE ea.stelle_id = st.id AND ea.hinzugefuegt_von_id = :jobsuchender AND ea.verschwunden_seit IS NULL))';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Sichtung::class);
    }

    /**
     * Die vorhandenen Sichtungen des Jobsuchenden zu diesen Stellen, samt Verlauf.
     *
     * @param list<int> $stellenIds
     *
     * @return array<int, Sichtung> nach ID der Stelle
     */
    public function vonJobsuchendemZuStellen(Jobsuchender $jobsuchender, array $stellenIds): array
    {
        if ([] === $stellenIds) {
            return [];
        }

        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->createQueryBuilder('si')
            ->addSelect('v')
            ->leftJoin('si.verlauf', 'v')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('IDENTITY(si.stelle) IN (:stellen)')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('stellen', $stellenIds)
            ->getQuery()
            ->getResult();

        $nachStelle = [];
        foreach ($sichtungen as $sichtung) {
            $nachStelle[(int) $sichtung->getStelle()->getId()] = $sichtung;
        }

        return $nachStelle;
    }

    /**
     * Wer eine Sichtung dieser Stelle hat, ohne ruhende Konten (Löschfrist, wartend; § 4.1, ADR 0009). Für das Sichten
     * nach dem Trennen (§ 4.4 Punkt 3), das die alte Stelle für alle neu sichtet, auch ohne aktives Suchprofil.
     *
     * @return list<int> IDs der Jobsuchenden, aufsteigend
     */
    public function jobsuchendeMitSichtungZu(int $stelleId): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('si')
            ->select('DISTINCT IDENTITY(si.jobsuchender) AS id')
            ->join('si.jobsuchender', 'j')
            ->andWhere('IDENTITY(si.stelle) = :stelle')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->andWhere('(j.zugelassenAm IS NOT NULL OR j.istAdmin = true)')
            ->setParameter('stelle', $stelleId)
            ->orderBy('id')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Ob der Jobsuchende überhaupt einen Treffer hat, egal in welchem Bewerbungsstand und ob noch ausgeschrieben.
     */
    public function hatTreffer(Jobsuchender $jobsuchender): bool
    {
        return null !== $this->createQueryBuilder('si')
            ->select('si.id')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('si.istTreffer = true')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Ein Treffer des Jobsuchenden; null, wenn es die Sichtung nicht gibt, sie einem anderen gehört oder kein
     * Treffer ist.
     */
    public function trefferDes(int $id, Jobsuchender $jobsuchender): ?Sichtung
    {
        return $this->findOneBy(['id' => $id, 'jobsuchender' => $jobsuchender, 'istTreffer' => true]);
    }

    /**
     * Die Treffer des Jobsuchenden nach den Filtern der Trefferliste, samt Stelle, Orten und Anzeigen. Sortiert
     * nach dem Score der aktuellen (neuesten) Bewertung absteigend, Treffer ohne Bewertung unten, oder neueste
     * zuerst, oder (#347) nächste zuerst (Entfernung der Sichtung, ohne bekannte Entfernung unten, dann wie nach
     * Score); bei Gleichstand jeweils neueste zuerst (Treffer seit, dann die zuletzt angelegte Sichtung). Der
     * Mindest-Score gilt für die aktuelle Bewertung, Treffer ohne Bewertung bleiben dabei. Die Suche siehe
     * suchbedingungen().
     *
     * @return array{list<Sichtung>, int} Treffer dieser Seite und Zahl aller Treffer
     */
    public function trefferliste(Jobsuchender $jobsuchender, Trefferfilter $filter, int $anzahl, int $ab): array
    {
        [$bedingungen, $parameter, $typen, $verknuepfungen] = $this->trefferAbfrage($jobsuchender, $filter);

        $reihenfolge = match ($filter->sortierung) {
            Treffersortierung::Score => 'ab.score DESC NULLS LAST, si.treffer_seit DESC, si.id DESC',
            Treffersortierung::Neueste => 'si.treffer_seit DESC, si.id DESC',
            // Ohne bekannte Entfernung (keine Koordinaten, kein Wohnort) unten, bei gleicher Entfernung wie nach Score
            Treffersortierung::Entfernung => 'si.entfernung_km ASC NULLS LAST, ab.score DESC NULLS LAST, si.treffer_seit DESC, si.id DESC',
        };

        return $this->seiteLaden($bedingungen, $parameter, $typen, $reihenfolge, $anzahl, $ab, $verknuepfungen);
    }

    /**
     * Zahl der Treffer nach den Filtern der Trefferliste, wie trefferliste() sie zählt (#347: Zähler der Reiter).
     */
    public function trefferAnzahl(Jobsuchender $jobsuchender, Trefferfilter $filter): int
    {
        [$bedingungen, $parameter, $typen, $verknuepfungen] = $this->trefferAbfrage($jobsuchender, $filter);
        $anzahl = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM sichtung si JOIN stelle st ON st.id = si.stelle_id '.$verknuepfungen.' WHERE '.implode(' AND ', $bedingungen),
            $parameter,
            $typen,
        );
        \assert(\is_int($anzahl) || \is_string($anzahl));

        return (int) $anzahl;
    }

    /**
     * Zahl der Treffer nach den Filtern der Trefferliste je Gruppe nach Passung (#347, Passungsgruppe), über alle
     * Seiten. Jede Gruppe steht im Ergebnis, auch mit 0.
     *
     * @return array<value-of<Passungsgruppe>, int>
     */
    public function trefferJeGruppe(Jobsuchender $jobsuchender, Trefferfilter $filter): array
    {
        [$bedingungen, $parameter, $typen, $verknuepfungen] = $this->trefferAbfrage($jobsuchender, $filter);
        $parameter['abFastGanz'] = Passungsgruppe::AB_FAST_GANZ;
        $parameter['abGut'] = Passungsgruppe::AB_GUT;
        $zeile = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE ab.score >= :abFastGanz) AS fast_ganz,'
            .' COUNT(*) FILTER (WHERE ab.score >= :abGut AND ab.score < :abFastGanz) AS gut,'
            .' COUNT(*) FILTER (WHERE ab.score < :abGut) AS teilweise,'
            .' COUNT(*) FILTER (WHERE ab.score IS NULL) AS nicht_bewertet'
            .' FROM sichtung si JOIN stelle st ON st.id = si.stelle_id '.$verknuepfungen.' WHERE '.implode(' AND ', $bedingungen),
            $parameter,
            $typen,
        );
        $zahl = static function (mixed $wert): int {
            \assert(\is_int($wert) || \is_string($wert));

            return (int) $wert;
        };

        return [
            Passungsgruppe::FastGanz->value => $zahl($zeile['fast_ganz'] ?? 0),
            Passungsgruppe::Gut->value => $zahl($zeile['gut'] ?? 0),
            Passungsgruppe::Teilweise->value => $zahl($zeile['teilweise'] ?? 0),
            Passungsgruppe::NichtBewertet->value => $zahl($zeile['nicht_bewertet'] ?? 0),
        ];
    }

    /**
     * Bedingungen, Parameter, Typen und Verknüpfungen der Trefferliste; `ab` ist die aktuelle Bewertung (Score und
     * Angaben aus dem Text), gegebenenfalls null.
     *
     * @return array{list<string>, array<string, mixed>, array<string, ArrayParameterType>, string}
     */
    private function trefferAbfrage(Jobsuchender $jobsuchender, Trefferfilter $filter): array
    {
        // Das Suchprofil steckt in der JSON-Spalte bestandene_suchprofile; dafür gibt es in DQL keinen Operator.
        $bedingungen = ['si.jobsuchender_id = :jobsuchender', 'si.ist_treffer = true'];
        $parameter = ['jobsuchender' => $jobsuchender->getId()];
        $typen = [];

        if (null !== $filter->suchprofilId) {
            $bedingungen[] = 'si.bestandene_suchprofile::jsonb @> jsonb_build_array(CAST(:suchprofil AS INT))';
            $parameter['suchprofil'] = $filter->suchprofilId;
        }
        if (null !== $filter->stand) {
            $bedingungen[] = 'si.bewerbungsstand = :stand';
            $parameter['stand'] = $filter->stand->value;
        }
        if (null !== $filter->arbeitsmodell) {
            $bedingungen[] = self::ARBEITSMODELL_FUER_IHN.' = :arbeitsmodell';
            $parameter['arbeitsmodell'] = $filter->arbeitsmodell->value;
        }
        if (!$filter->nichtMehrAusgeschriebeneEinblenden) {
            $bedingungen[] = '('.self::NOCH_AUSGESCHRIEBEN.' OR si.bewerbungsstand NOT IN (:ausblendbar))';
            $parameter['ausblendbar'] = [Bewerbungsstand::Neu->value, Bewerbungsstand::Interessant->value];
            $typen['ausblendbar'] = ArrayParameterType::STRING;
        }

        if (null !== $filter->mindestScore) {
            $bedingungen[] = '(ab.score IS NULL OR ab.score >= :mindestScore)';
            $parameter['mindestScore'] = $filter->mindestScore;
        }
        array_push($bedingungen, ...self::suchbedingungen($filter->suchwoerter(), $parameter, $filter->sucheImTechStack));

        // Aktuelle Bewertung: die neueste, bei gleichem Zeitpunkt die zuletzt angelegte (wie BewertungRepository::aktuelleVon()).
        $aktuelleBewertung = 'LEFT JOIN LATERAL (SELECT b.score, b.aus_text FROM bewertung b WHERE b.sichtung_id = si.id ORDER BY b.erstellt_am DESC, b.id DESC LIMIT 1) ab ON true';

        return [$bedingungen, $parameter, $typen, $aktuelleBewertung];
    }

    /**
     * Die Suche (#347): Jedes Wort muss, ohne Rücksicht auf Groß- und Kleinschreibung, im Titel, in der Firma, in
     * einem Ort der Stelle oder (mit $mitTechStack, über die aktuelle Bewertung `ab`) im Tech-Stack vorkommen. Wie die
     * Ansichten zählen nur Angaben, die der Jobsuchende sehen darf: die der Stelle, die seiner eigenen privaten
     * Anzeigen und ihre Orte, nie die privater Anzeigen anderer (Konzept § 4.7, „Anzeigen in den Ansichten“).
     *
     * @param list<string>         $woerter
     * @param array<string, mixed> $parameter bekommt je Wort einen Parameter `sucheN`
     *
     * @return list<string>
     */
    private static function suchbedingungen(array $woerter, array &$parameter, bool $mitTechStack): array
    {
        $bedingungen = [];
        foreach ($woerter as $i => $wort) {
            $name = ':suche'.$i;
            $parameter['suche'.$i] = '%'.addcslashes($wort, '%_\\').'%';
            $teile = [
                'st.titel ILIKE '.$name,
                'st.firma ILIKE '.$name,
                'EXISTS (SELECT 1 FROM anzeige sa WHERE sa.stelle_id = st.id AND sa.hinzugefuegt_von_id = si.jobsuchender_id'
                    .' AND (sa.titel ILIKE '.$name.' OR sa.firma ILIKE '.$name.'))',
                'EXISTS (SELECT 1 FROM stellen_ort so LEFT JOIN anzeige oa ON oa.id = so.anzeige_id WHERE so.stelle_id = st.id'
                    .' AND (so.anzeige_id IS NULL OR oa.hinzugefuegt_von_id = si.jobsuchender_id) AND so.label ILIKE '.$name.')',
            ];
            if ($mitTechStack) {
                $teile[] = "EXISTS (SELECT 1 FROM json_array_elements_text(CASE WHEN json_typeof(ab.aus_text->'tech_stack') = 'array'"
                    ." THEN ab.aus_text->'tech_stack' ELSE '[]'::json END) ts(wert) WHERE ts.wert ILIKE ".$name.')';
            }
            $bedingungen[] = '('.implode(' OR ', $teile).')';
        }

        return $bedingungen;
    }

    /**
     * Die Treffer für die Tagesmail (Konzept § 4.8, #259; Regeln in Tagesmailauswahl): Stand Neu, Treffer seit $seit,
     * nicht manuell aufgenommen, die Stelle mit einer aktiven Anzeige, die nicht privat ist, oder einer eigenen aktiven
     * Anzeige aus einer Mail (#251) und damit auch für den Jobsuchenden noch ausgeschrieben, mindestens ein bestandenes aktives Suchprofil mit Häkchen „Treffer
     * in die Tagesmail“ (#268). Mit aktueller Bewertung ab $mindestScore; ohne Bewertung nur
     * mit $alleOhneBewertung oder bis einschließlich $ohneBewertungBis. Score absteigend, dann ohne Score, jeweils
     * neueste zuerst (wie die Trefferliste).
     *
     * @param list<int>|null $nurSichtungen nur unter diesen Sichtungen (#260: die zu prüfenden); null = alle
     *
     * @return array{list<Sichtung>, int} die ersten $anzahl Treffer samt Stelle, Orten und Anzeigen, und Zahl aller
     */
    public function fuerTagesmail(
        Jobsuchender $jobsuchender,
        \DateTimeImmutable $seit,
        int $mindestScore,
        ?\DateTimeImmutable $ohneBewertungBis,
        bool $alleOhneBewertung,
        int $anzahl,
        ?array $nurSichtungen = null,
    ): array {
        if ([] === $nurSichtungen) {
            return [[], 0];
        }

        [$bedingungen, $parameter] = $this->tagesmailBasis($jobsuchender, $seit);
        $bedingungen[] = self::tagesmailKaemeInFrage();
        $typen = [];
        $bedingungen[] = '(ab.score >= :mindestScore OR (ab.score IS NULL AND '.$this->tagesmailOhneBewertung($ohneBewertungBis, $alleOhneBewertung, $parameter).'))';
        $parameter['mindestScore'] = $mindestScore;
        if (null !== $nurSichtungen) {
            $bedingungen[] = 'si.id IN (:nurSichtungen)';
            $parameter['nurSichtungen'] = $nurSichtungen;
            $typen['nurSichtungen'] = ArrayParameterType::INTEGER;
        }

        // Score der aktuellen Bewertung wie in trefferliste()
        $aktuelleBewertung = 'LEFT JOIN LATERAL (SELECT b.score FROM bewertung b WHERE b.sichtung_id = si.id ORDER BY b.erstellt_am DESC, b.id DESC LIMIT 1) ab ON true';

        return $this->seiteLaden($bedingungen, $parameter, $typen, 'ab.score DESC NULLS LAST, si.treffer_seit DESC, si.id DESC', $anzahl, 0, $aktuelleBewertung);
    }

    /**
     * Die Treffer, die ein Durchlauf der Tagesmail als geprüft vermerkt (Konzept § 4.8, #260): Treffer seit $seit (dem
     * letzten Einschalten), noch nicht geprüft, außer denen, die noch auf ihre Bewertung warten. Ein Treffer wartet,
     * wenn er sonst in die Mail käme (Stand Neu, noch ausgeschrieben, nicht selbst aufgenommen), keine Bewertung hat
     * und Treffer ohne Bewertung für ihn nicht gelten ($alleOhneBewertung, $ohneBewertungBis wie in fuerTagesmail()).
     * Dazu gehören also die Treffer der Mail und alle, die an Mindest-Score, Stand, „nicht mehr ausgeschrieben“, als
     * selbst aufgenommene Stelle oder daran scheitern, dass sie nur von der Tagesmail ausgenommene Suchprofile
     * bestehen (#268).
     *
     * @return list<int> IDs der Sichtungen
     */
    public function zuPruefenFuerTagesmail(
        Jobsuchender $jobsuchender,
        \DateTimeImmutable $seit,
        ?\DateTimeImmutable $ohneBewertungBis,
        bool $alleOhneBewertung,
    ): array {
        [$bedingungen, $parameter] = $this->tagesmailBasis($jobsuchender, $seit);
        $bedingungen[] = 'si.tagesmail_geprueft_am IS NULL';
        $bedingungen[] = 'NOT ('.self::tagesmailKaemeInFrage()
            .' AND NOT EXISTS (SELECT 1 FROM bewertung wb WHERE wb.sichtung_id = si.id)'
            .' AND NOT '.$this->tagesmailOhneBewertung($ohneBewertungBis, $alleOhneBewertung, $parameter).')';

        /** @var list<int|string> $ids */
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT si.id FROM sichtung si JOIN stelle st ON st.id = si.stelle_id WHERE '.implode(' AND ', $bedingungen).' ORDER BY si.id',
            $parameter,
        );

        return array_map(static fn (int|string $id): int => (int) $id, $ids);
    }

    /**
     * Zahl der Treffer, die für die Tagesmail auf ihre Bewertung warten und schon vor $vor Treffer wurden (Konzept
     * § 4.8, #265): seit $seit Treffer, noch nicht geprüft, kämen sonst in die Mail (Stand Neu, noch ausgeschrieben,
     * nicht selbst aufgenommen, mindestens ein bestandenes aktives Suchprofil mit Häkchen „Treffer in die Tagesmail“,
     * #268; Treffer nur aus ausgenommenen Suchprofilen warten nicht und zählen nicht), ohne Bewertung, und Treffer ohne Bewertung gelten für sie nicht ($ohneBewertungBis wie
     * in fuerTagesmail(); bei Konten ohne KI wartet keiner).
     */
    public function anzahlWartendFuerTagesmail(
        Jobsuchender $jobsuchender,
        \DateTimeImmutable $seit,
        ?\DateTimeImmutable $ohneBewertungBis,
        \DateTimeImmutable $vor,
    ): int {
        [$bedingungen, $parameter] = $this->tagesmailBasis($jobsuchender, $seit);
        $bedingungen[] = 'si.tagesmail_geprueft_am IS NULL';
        $bedingungen[] = 'si.treffer_seit < :vor';
        $parameter['vor'] = $vor->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        $bedingungen[] = self::tagesmailKaemeInFrage();
        $bedingungen[] = 'NOT EXISTS (SELECT 1 FROM bewertung wb WHERE wb.sichtung_id = si.id)';
        $bedingungen[] = 'NOT '.$this->tagesmailOhneBewertung($ohneBewertungBis, false, $parameter);

        $anzahl = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM sichtung si JOIN stelle st ON st.id = si.stelle_id WHERE '.implode(' AND ', $bedingungen),
            $parameter,
        );
        \assert(\is_int($anzahl) || \is_string($anzahl));

        return (int) $anzahl;
    }

    /**
     * Vermerkt die Sichtungen als für die Tagesmail geprüft (#260). Ein schon gesetzter Zeitpunkt bleibt stehen.
     *
     * @param list<int> $sichtungen
     */
    public function alsFuerTagesmailGeprueftVermerken(array $sichtungen, \DateTimeImmutable $am): void
    {
        if ([] === $sichtungen) {
            return;
        }

        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE sichtung SET tagesmail_geprueft_am = :am WHERE id IN (:ids) AND tagesmail_geprueft_am IS NULL',
            ['am' => $am->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'), 'ids' => $sichtungen],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Vermerkt an den Sichtungen, dass die Tagesmail ihre Funkstille gemeldet hat (#264). Ersetzt eine frühere Meldung.
     *
     * @param list<int> $sichtungen
     */
    public function funkstilleAlsGemeldetVermerken(array $sichtungen, \DateTimeImmutable $am): void
    {
        if ([] === $sichtungen) {
            return;
        }

        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE sichtung SET funkstille_gemeldet_am = :am WHERE id IN (:ids)',
            ['am' => $am->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'), 'ids' => $sichtungen],
            ['ids' => ArrayParameterType::INTEGER],
        );
    }

    /**
     * Was einen Treffer für die Tagesmail in Frage kommen lässt, außer Bewertung und Mindest-Score (Konzept § 4.8):
     * Stand Neu, nicht manuell aufgenommen, unter den bestandenen Suchprofilen mindestens ein aktives eigenes mit
     * Häkchen „Treffer in die Tagesmail“ (#268), und die Stelle ist für den Jobsuchenden noch ausgeschrieben, aber
     * nicht nur über eine eigene manuelle Anzeige: Sie hat eine aktive Anzeige, die nicht privat ist, oder eine eigene
     * aktive Anzeige aus einer Mail (#251). Fremde private Anzeigen zählen nie. Die Quellen kommen aus
     * Anzeige::QUELLEN_AUS_MAILS, damit jede weitere Mail-Quelle (#252, #253) hier ohne Änderung mitzählt. Braucht die
     * Parameter `jobsuchender` und `neu` aus tagesmailBasis().
     */
    private static function tagesmailKaemeInFrage(): string
    {
        $ausMails = "'".implode("', '", Anzeige::QUELLEN_AUS_MAILS)."'";
        $privat = "'".Anzeige::QUELLE_MANUELL."', ".$ausMails;

        return '(si.manuell_aufgenommen = false AND si.bewerbungsstand = :neu'
            .' AND ((st.nicht_mehr_ausgeschrieben_seit IS NULL'
            .' AND EXISTS (SELECT 1 FROM anzeige ta WHERE ta.stelle_id = st.id'
            .' AND ta.quelle NOT IN ('.$privat.') AND ta.verschwunden_seit IS NULL))'
            .' OR EXISTS (SELECT 1 FROM anzeige tm WHERE tm.stelle_id = st.id AND tm.quelle IN ('.$ausMails.')'
            .' AND tm.hinzugefuegt_von_id = :jobsuchender AND tm.verschwunden_seit IS NULL))'
            .' AND EXISTS (SELECT 1 FROM suchprofil tsp WHERE tsp.jobsuchender_id = :jobsuchender AND tsp.aktiv = true AND tsp.in_tagesmail = true'
            .' AND CAST(si.bestandene_suchprofile AS jsonb) @> to_jsonb(tsp.id)))';
    }

    /**
     * @return array{list<string>, array<string, mixed>}
     */
    private function tagesmailBasis(Jobsuchender $jobsuchender, \DateTimeImmutable $seit): array
    {
        return [
            [
                'si.jobsuchender_id = :jobsuchender',
                'si.ist_treffer = true',
                'si.treffer_seit >= :seit',
            ],
            [
                'jobsuchender' => $jobsuchender->getId(),
                'neu' => Bewerbungsstand::Neu->value,
                // Die Spalten speichern Zeitpunkte ohne Zeitzone in der Zeitzone von PHP.
                'seit' => $seit->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'),
            ],
        ];
    }

    /**
     * Bedingung, unter der ein Treffer ohne Bewertung in die Tagesmail darf (Tagesmailauswahl::bewertungAbWann()).
     *
     * @param array<string, mixed> $parameter ergänzt um `ohneBewertungBis`, falls gebraucht
     */
    private function tagesmailOhneBewertung(?\DateTimeImmutable $ohneBewertungBis, bool $alleOhneBewertung, array &$parameter): string
    {
        if ($alleOhneBewertung) {
            return 'true';
        }
        if (null !== $ohneBewertungBis) {
            $parameter['ohneBewertungBis'] = $ohneBewertungBis->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');

            return '(si.treffer_seit <= :ohneBewertungBis)';
        }

        return 'false';
    }

    /**
     * Treffer des Jobsuchenden ohne Bewertung, älteste zuerst (Treffer seit, bei Gleichstand die zuerst angelegte
     * Sichtung), ohne die bei „Verworfen“ und „Absage“ (Konzept § 3, § 4.6), samt Stelle. Für `app:bewerten`; wie
     * der Knopf zählt das als Bewerten von Hand, deshalb auch Treffer von vor dem Hinterlegen des Keys.
     *
     * @param int|null $sichtungId nur diese Sichtung
     * @param int|null $anzahl     höchstens so viele
     *
     * @return list<Sichtung>
     */
    public function trefferOhneBewertung(Jobsuchender $jobsuchender, ?int $sichtungId = null, ?int $anzahl = null): array
    {
        $abfrage = $this->abfrageTrefferOhneBewertung()
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->setParameter('jobsuchender', $jobsuchender);

        if (null !== $sichtungId) {
            $abfrage->andWhere('si.id = :sichtung')->setParameter('sichtung', $sichtungId);
        }
        if (null !== $anzahl) {
            $abfrage->setMaxResults($anzahl);
        }

        /** @var list<Sichtung> $treffer */
        $treffer = $abfrage->getQuery()->getResult();

        return $treffer;
    }

    /**
     * Der nächste Treffer zum Nachholen (Konzept § 3, ADR 0006, K7): ohne Bewertung, älteste zuerst, nur hinter der
     * angegebenen Stelle dieser Reihenfolge (Treffer seit, dann ID); ohne Angabe von vorn. So geht das Nachholen
     * einen Treffer nach dem anderen durch, auch wenn einer davon ohne Bewertung bleibt.
     *
     * Nur Treffer von Jobsuchenden außerhalb der Löschfrist, für die ein Key bereitsteht (LlmWegwahl), und nur
     * solange dessen Tageslimit heute noch Calls zulässt (wegen aufgebrauchtem Guthaben abgelehnte Calls zählen nicht, #285):
     * - mit hinterlegtem, nicht als ungültig markiertem eigenem API-Key: Treffer nach dem Hinterlegen dieses Keys,
     *   Calls aller Keys gegen sein eigenes Tageslimit (sonst $standardTageslimit);
     * - mit nicht beendeter KI-Freigabe, in der Bewerten freigegeben und zugestimmt ist (#287) und deren Admin
     *   außerhalb der Löschfrist einen hinterlegten, nicht als ungültig markierten Key hat (ADR 0008): Treffer nach der
     *   Zustimmung zum Bewerten, Calls über Admin-Keys außer Anschreiben (#288) gegen das Tageslimit der Freigabe (oder
     *   den kleineren Wert des Jobsuchenden). Nur Vorausfüllen genügt nicht. Hat die Version vor #287 die Zeile angelegt oder nach einem
     *   Rollback neu erteilt, gilt `zugestimmt_am` (dort gilt die Zustimmung für beide Funktionen); sonst zählt
     *   `zugestimmt_am` nicht, weil es nur bei Zustimmung zu beiden Funktionen steht.
     * Die beiden Fälle schließen sich hier bewusst nicht aus: Ob sich der eigene Key entschlüsseln lässt und damit
     * vorgeht, kann SQL nicht prüfen. Die Abfrage liefert deshalb jeden Treffer, der auf einem der beiden Wege in
     * Frage kommt; welcher Weg gilt, entscheidet der BewertungenNachholenMessageHandler über LlmWegwahl und
     * überspringt Treffer vor dessen Grenze ohne Call (das Tageslimit des Wegs prüft der Call). Treffer der übrigen
     * werden übersprungen und halten das Nachholen nicht auf.
     *
     * @param \DateTimeImmutable $tagesbeginn Beginn des Kalendertags, ab dem die Calls fürs Tageslimit zählen
     */
    public function naechsterTrefferZumNachholen(
        \DateTimeImmutable $tagesbeginn,
        int $standardTageslimit,
        ?\DateTimeImmutable $nachTrefferSeit = null,
        ?int $nachSichtungId = null,
    ): ?Sichtung {
        // Zustimmung zum Bewerten wie KiFreigabe::zugestimmtAmFuer() (#287): Hat die Version davor die Zeile angelegt
        // oder neu erteilt, gilt `zugestimmt_am` für beide Funktionen, sonst die Spalte je Funktion. `zugestimmt_am`
        // steht nur bei Zustimmung zu beiden Funktionen; ist es trotzdem leer, hat es die Version davor beim neuen
        // Erteilen geleert (KiFreigabe::istZeileDerVersionDavor()). Eine Zeile nur mit gültigen Anschreiben (nicht vor
        // der Freigabe erteilt, #288) ist keine der Version davor. Ohne NULL im Ergebnis, damit NOT greift.
        $vonDerVersionDavor = '((f.bewertenErteiltAm IS NULL AND f.vorausfuellenErteiltAm IS NULL AND (f.anschreibenErteiltAm IS NULL OR f.anschreibenErteiltAm < f.erteiltAm))'
            .' OR COALESCE(f.bewertenErteiltAm, f.erteiltAm) < f.erteiltAm'
            .' OR COALESCE(f.vorausfuellenErteiltAm, f.erteiltAm) < f.erteiltAm'
            .' OR (f.zugestimmtAm IS NULL AND f.bewertenZugestimmtAm IS NOT NULL AND f.vorausfuellenZugestimmtAm IS NOT NULL))';
        $abfrage = $this->abfrageTrefferOhneBewertung()
            ->join('si.jobsuchender', 'j')
            ->leftJoin(KiFreigabe::class, 'f', 'WITH', 'f.jobsuchender = j AND f.beendetAm IS NULL AND (('.$vonDerVersionDavor.' AND f.zugestimmtAm IS NOT NULL) OR (NOT '.$vonDerVersionDavor.' AND f.bewertenZugestimmtAm IS NOT NULL))')
            ->leftJoin('f.admin', 'a')
            ->andWhere('j.loeschungBeantragtAm IS NULL')
            ->andWhere('(j.zugelassenAm IS NOT NULL OR j.istAdmin = true)')
            ->andWhere(
                '(j.apiKeyVerschluesselt IS NOT NULL AND j.apiKeyUngueltigSeit IS NULL'
                .' AND si.trefferSeit > j.apiKeyHinterlegtAm'
                .' AND (SELECT COUNT(v.id) FROM '.LlmVerbrauch::class.' v WHERE v.jobsuchender = j AND v.am >= :tagesbeginn AND v.wegenGuthabenAbgelehnt = false) < COALESCE(j.tageslimit, :standardTageslimit))'
                .' OR (a.apiKeyVerschluesselt IS NOT NULL AND a.apiKeyUngueltigSeit IS NULL AND a.loeschungBeantragtAm IS NULL'
                .' AND (('.$vonDerVersionDavor.' AND si.trefferSeit > f.zugestimmtAm) OR (NOT '.$vonDerVersionDavor.' AND si.trefferSeit > f.bewertenZugestimmtAm))'
                .' AND (SELECT COUNT(va.id) FROM '.LlmVerbrauch::class.' va WHERE va.jobsuchender = j AND va.am >= :tagesbeginn AND va.keyHerkunft = :ueberAdmin AND va.wegenGuthabenAbgelehnt = false AND va.zweck NOT IN (:anschreibenZwecke))'
                .' < (CASE WHEN f.tageslimitJobsuchender IS NOT NULL AND f.tageslimitJobsuchender < f.tageslimit THEN f.tageslimitJobsuchender ELSE f.tageslimit END))',
            )
            ->setParameter('tagesbeginn', $tagesbeginn, 'datetime_immutable')
            ->setParameter('standardTageslimit', $standardTageslimit)
            ->setParameter('ueberAdmin', LlmKeyHerkunft::Admin->value)
            ->setParameter('anschreibenZwecke', array_map(static fn (LlmZweck $zweck): string => $zweck->value, LlmZweck::fuerAnschreiben()))
            ->setMaxResults(1);

        if (null !== $nachTrefferSeit && null !== $nachSichtungId) {
            // Die Spalte speichert ganze Sekunden; ein Zeitpunkt mit Bruchteilen fiele sonst zwischen zwei Treffer.
            $abfrage
                ->andWhere('(si.trefferSeit > :nachSeit OR (si.trefferSeit = :nachSeit AND si.id > :nachId))')
                ->setParameter('nachSeit', $nachTrefferSeit->format('Y-m-d H:i:s'))
                ->setParameter('nachId', $nachSichtungId);
        }

        $treffer = $abfrage->getQuery()->getOneOrNullResult();
        \assert(null === $treffer || $treffer instanceof Sichtung);

        return $treffer;
    }

    private function abfrageTrefferOhneBewertung(): QueryBuilder
    {
        return $this->createQueryBuilder('si')
            ->addSelect('st')
            ->join('si.stelle', 'st')
            ->andWhere('si.istTreffer = true')
            ->andWhere('si.bewerbungsstand NOT IN (:ohneBewertung)')
            ->andWhere('NOT EXISTS (SELECT b.id FROM '.Bewertung::class.' b WHERE b.sichtung = si)')
            ->setParameter('ohneBewertung', [Bewerbungsstand::Verworfen->value, Bewerbungsstand::Absage->value])
            ->orderBy('si.trefferSeit', 'ASC')
            ->addOrderBy('si.id', 'ASC');
    }

    /**
     * IDs der offenen Treffer des Jobsuchenden (Bewerbungsstand Neu oder Gemerkt, Konzept § 4.6), neueste
     * Treffer zuerst; auch nicht mehr ausgeschriebene.
     *
     * @return list<int>
     */
    public function offeneTrefferIds(Jobsuchender $jobsuchender): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('si')
            ->select('si.id')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('si.istTreffer = true')
            ->andWhere('si.bewerbungsstand IN (:offen)')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('offen', [Bewerbungsstand::Neu->value, Bewerbungsstand::Interessant->value])
            ->orderBy('si.trefferSeit', 'DESC')
            ->addOrderBy('si.id', 'DESC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * IDs der älteren Treffer des Jobsuchenden (ADR 0006, K7 und Q4; ADR 0008): offen (Neu, Gemerkt), ohne
     * Bewertung und nicht nach $ab zum Treffer geworden, dem Zeitpunkt, ab dem sein aktueller Weg zum LLM gilt
     * (LlmWeg::$ab: Hinterlegen des eigenen Keys oder Zustimmung zur KI-Freigabe). Genau diese nimmt das automatische
     * Bewerten und Nachholen nicht (TrefferBewertenMessageHandler, naechsterTrefferZumNachholen()). Neueste Treffer
     * zuerst, auch nicht mehr ausgeschriebene.
     *
     * @return list<int>
     */
    public function aeltereTrefferOhneBewertungIds(Jobsuchender $jobsuchender, \DateTimeImmutable $ab): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->aeltereTrefferOhneBewertung($jobsuchender, $ab)
            ->select('si.id')
            ->orderBy('si.trefferSeit', 'DESC')
            ->addOrderBy('si.id', 'DESC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $ids);
    }

    /**
     * Wie viele ältere Treffer ohne Bewertung der Jobsuchende hat (dieselben wie aeltereTrefferOhneBewertungIds()),
     * als eine COUNT-Abfrage für die Startseite.
     */
    public function aeltereTrefferOhneBewertungAnzahl(Jobsuchender $jobsuchender, \DateTimeImmutable $ab): int
    {
        return (int) $this->aeltereTrefferOhneBewertung($jobsuchender, $ab)
            ->select('COUNT(si.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function aeltereTrefferOhneBewertung(Jobsuchender $jobsuchender, \DateTimeImmutable $ab): QueryBuilder
    {
        return $this->createQueryBuilder('si')
            ->andWhere('si.jobsuchender = :jobsuchender')
            ->andWhere('si.istTreffer = true')
            ->andWhere('si.bewerbungsstand IN (:offen)')
            ->andWhere('NOT EXISTS (SELECT b.id FROM '.Bewertung::class.' b WHERE b.sichtung = si)')
            ->andWhere('(si.trefferSeit IS NULL OR si.trefferSeit <= :ab)')
            ->setParameter('ab', $ab->setTimezone(new \DateTimeZone(date_default_timezone_get())), 'datetime_immutable')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('offen', [Bewerbungsstand::Neu->value, Bewerbungsstand::Interessant->value]);
    }

    /**
     * Die laufenden Bewerbungen des Jobsuchenden (Glossar: Treffer im Stand Beworben, Gespräch oder Angebot; #214),
     * samt Stelle, Orten und Anzeigen, unsortiert. Mit $abgeschlossene zusätzlich die Treffer bei „Verworfen“ oder
     * „Absage“, die vorher einmal laufende Bewerbung waren (im Verlauf Beworben, Gespräch oder Angebot).
     *
     * @return list<Sichtung>
     */
    public function bewerbungen(Jobsuchender $jobsuchender, bool $abgeschlossene): array
    {
        $laufend = [Bewerbungsstand::Beworben->value, Bewerbungsstand::Gespraech->value, Bewerbungsstand::Angebot->value];
        $abfrage = $this->createQueryBuilder('si')
            ->addSelect('st', 'o', 'a')
            ->join('si.stelle', 'st')
            ->leftJoin('st.orte', 'o')
            ->leftJoin('st.anzeigen', 'a')
            ->where('si.jobsuchender = :jobsuchender')
            ->andWhere('si.istTreffer = true')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('laufend', $laufend);

        if ($abgeschlossene) {
            $abfrage
                ->andWhere('si.bewerbungsstand IN (:laufend) OR (si.bewerbungsstand IN (:abgeschlossen) AND EXISTS ('
                    .'SELECT v.id FROM '.StandVerlauf::class.' v WHERE v.sichtung = si AND v.nach IN (:laufend)))')
                ->setParameter('abgeschlossen', [Bewerbungsstand::Verworfen->value, Bewerbungsstand::Absage->value]);
        } else {
            $abfrage->andWhere('si.bewerbungsstand IN (:laufend)');
        }

        /** @var list<Sichtung> $bewerbungen */
        $bewerbungen = $abfrage->getQuery()->getResult();

        return $bewerbungen;
    }

    /**
     * Die Standwechsel mehrerer Sichtungen mit einer Abfrage (Tabelle der Bewerbungen, #329), je Sichtung nach
     * Zeitpunkt, bei Gleichstand in der Reihenfolge des Anlegens.
     *
     * @param list<Sichtung> $sichtungen
     *
     * @return array<int, list<StandVerlauf>> nach ID der Sichtung
     */
    public function verlaufVon(array $sichtungen): array
    {
        if ([] === $sichtungen) {
            return [];
        }

        /** @var list<StandVerlauf> $wechsel */
        $wechsel = $this->getEntityManager()->createQueryBuilder()
            ->select('v')
            ->from(StandVerlauf::class, 'v')
            ->where('v.sichtung IN (:sichtungen)')
            ->setParameter('sichtungen', $sichtungen)
            ->orderBy('v.am', 'ASC')
            ->addOrderBy('v.id', 'ASC')
            ->getQuery()
            ->getResult();

        $nachSichtung = [];
        foreach ($wechsel as $eintrag) {
            $nachSichtung[(int) $eintrag->getSichtung()->getId()][] = $eintrag;
        }

        return $nachSichtung;
    }

    /**
     * Eine Sichtung des Jobsuchenden; null, wenn es sie nicht gibt oder sie einem anderen gehört.
     */
    public function sichtungDes(int $id, Jobsuchender $jobsuchender): ?Sichtung
    {
        return $this->findOneBy(['id' => $id, 'jobsuchender' => $jobsuchender]);
    }

    /**
     * Die gescheiterten Sichtungen (kein Treffer) noch ausgeschriebener Stellen des Jobsuchenden nach den
     * Filtern der Sichtungen, neueste Stellen zuerst (erstmals gesehen, bei Gleichstand die zuletzt angelegte
     * Sichtung), samt Stelle, Orten und Anzeigen.
     *
     * @return array{list<Sichtung>, int} Sichtungen dieser Seite und Zahl aller gescheiterten Sichtungen
     */
    public function gescheiterte(Jobsuchender $jobsuchender, Sichtungsfilter $filter, int $anzahl, int $ab): array
    {
        $bedingungen = ['si.jobsuchender_id = :jobsuchender', 'si.ist_treffer = false', self::NOCH_AUSGESCHRIEBEN];
        $parameter = ['jobsuchender' => $jobsuchender->getId()];

        if (null !== $filter->suchprofilId) {
            // Gescheitert ist die Stelle an jedem Suchprofil, für das Filtergründe gespeichert sind.
            $bedingungen[] = 'si.filtergruende::jsonb @> jsonb_build_array(jsonb_build_object(\'suchprofil_id\', CAST(:suchprofil AS INT)))';
            $parameter['suchprofil'] = $filter->suchprofilId;
        }
        // Gescheiterte Sichtungen haben keine Bewertung und damit keinen Tech-Stack (#347).
        array_push($bedingungen, ...self::suchbedingungen($filter->suchwoerter(), $parameter, false));

        return $this->seiteLaden($bedingungen, $parameter, [], 'st.erstmals_gesehen DESC, si.id DESC', $anzahl, $ab);
    }

    /**
     * Lädt eine Seite Sichtungen: erst die IDs per SQL (Bedingungen auf sichtung `si`, stelle `st` und weitere
     * Verknüpfungen), dann die Sichtungen samt Stelle, Orten und Anzeigen in derselben Reihenfolge.
     *
     * @param list<string>                      $bedingungen
     * @param array<string, mixed>              $parameter
     * @param array<string, ArrayParameterType> $typen
     * @param string                            $verknuepfungen weitere JOINs für Bedingungen und Reihenfolge
     *
     * @return array{list<Sichtung>, int} Sichtungen dieser Seite und Zahl aller passenden
     */
    private function seiteLaden(array $bedingungen, array $parameter, array $typen, string $reihenfolge, int $anzahl, int $ab, string $verknuepfungen = ''): array
    {
        $von = 'FROM sichtung si JOIN stelle st ON st.id = si.stelle_id '.$verknuepfungen.' WHERE '.implode(' AND ', $bedingungen);
        $verbindung = $this->getEntityManager()->getConnection();

        /** @var int|string $gesamt */
        $gesamt = $verbindung->fetchOne('SELECT COUNT(*) '.$von, $parameter, $typen);
        /** @var list<int|string> $gefunden */
        $gefunden = $verbindung->fetchFirstColumn(
            \sprintf('SELECT si.id %s ORDER BY %s LIMIT %d OFFSET %d', $von, $reihenfolge, $anzahl, $ab),
            $parameter,
            $typen,
        );
        $gesamt = (int) $gesamt;
        $ids = array_map(static fn (int|string $id): int => (int) $id, $gefunden);

        if ([] === $ids) {
            return [[], $gesamt];
        }

        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->createQueryBuilder('si')
            ->addSelect('st', 'o', 'a')
            ->join('si.stelle', 'st')
            ->leftJoin('st.orte', 'o')
            ->leftJoin('st.anzeigen', 'a')
            ->andWhere('si.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $nachId = [];
        foreach ($sichtungen as $sichtung) {
            $nachId[(int) $sichtung->getId()] = $sichtung;
        }

        return [array_values(array_filter(array_map(static fn (int $id): ?Sichtung => $nachId[$id] ?? null, $ids))), $gesamt];
    }
}

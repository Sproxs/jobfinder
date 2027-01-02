<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
use App\Entity\Sichtung;
use App\Entity\Suchprofil;
use App\Repository\SichtungRepository;
use App\Repository\SuchprofilRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\NichtErkannteMails;
use App\Service\Bewertung\AeltereTreffer;
use App\Service\Bewertung\NeuBewerten;
use App\Service\Design\NeuesDesign;
use App\Service\KiFreigabe\KiFreigabeAnfragen;
use App\Service\KiFreigabe\KiFreigaben;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Bewerbungsstandwechsel;
use App\Service\Trefferliste\ErsteSchritteAbfrage;
use App\Service\Trefferliste\Trefferfilter;
use App\Service\Trefferliste\Trefferliste;
use App\Service\Trefferliste\Treffersortierung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Trefferliste als Startseite (Konzept § 4.7 Punkt 1) mit Score, Kurzbegründung und Tech-Stack der aktuellen
 * Bewertung, dem Hinweis auf ein seit Bewertungen geändertes Kandidatenprofil, dem Button „alle offenen neu bewerten“
 * (NeuBewertenController), dem Knopf „ältere Treffer bewerten“ (AeltereTrefferController) und den Schnellaktionen
 * „Merken“, „Bewerben“ (BewerbenController, #344) und „Verwerfen“. Ohne gültigen API-Key steht bei Treffern ohne Bewertung, warum nicht bewertet wird;
 * vorhandene Bewertungen bleiben sichtbar (ADR 0006, Q5). Ohne jeden Treffer zeigt sie statt Filtern und Liste
 * „Erste Schritte“ (ErsteSchritteAbfrage). Je teilweise gelesener Mail an die Alert-Adresse steht oben eine Zeile mit Link
 * zur Mail in den Einstellungen (#292), nur mit eingerichtetem Postfach.
 * Fremde Treffer und Sichtungen ohne Treffer gibt es für den Jobsuchenden nicht (404).
 *
 * Im neuen Design (#347) ist sie die Seite „Stellen“ mit den Reitern „Neu“ und „Gemerkt“ (Stand), Gruppen nach
 * Passung, Suche, Sortieren nach Entfernung und „Weitere laden“; „Aussortiert“ ist SichtungController.
 */
final class TrefferlisteController extends AbstractController
{
    public function __construct(
        private readonly Trefferliste $trefferliste,
        private readonly SichtungRepository $sichtungen,
        private readonly SuchprofilRepository $suchprofile,
        private readonly Bewerbungsstandwechsel $wechsel,
        private readonly NeuBewerten $neuBewerten,
        private readonly AeltereTreffer $aeltereTreffer,
        private readonly Llm $llm,
        private readonly ErsteSchritteAbfrage $ersteSchritte,
        private readonly KiFreigaben $kiFreigaben,
        private readonly KiFreigabeAnfragen $kiFreigabeAnfragen,
        private readonly AlertAdressen $alertAdressen,
        private readonly NichtErkannteMails $nichtErkannteMails,
        private readonly NeuesDesign $neuesDesign,
    ) {
    }

    #[Route('/', name: 'startseite', methods: ['GET'])]
    public function liste(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $suchprofile = $this->suchprofile->vonJobsuchendem($jobsuchender);
        $filter = $this->filter($request->query, $suchprofile);
        // Im neuen Design (#347) zeigt die Seite statt Seitenzahlen „Weitere laden“: `seite` nennt dort, wie viele
        // Seiten auf einmal zu sehen sind. Gruppen nach Passung gibt es nur bei Sortierung nach Score.
        $neu = $this->neuesDesign->istAktiv();
        $nummer = max(1, $request->query->getInt('seite', 1));
        $seite = $neu ? $this->trefferliste->bisSeite($jobsuchender, $filter, $nummer) : $this->trefferliste->seite($jobsuchender, $filter, $nummer);
        // Ohne gültigen API-Key: Hinweis statt „noch nicht bewertet“, kein Hinweis auf ein geändertes
        // Kandidatenprofil und kein „ältere Treffer bewerten“ (ADR 0006, K5 und Q4)
        $weg = $this->llm->zustand($jobsuchender, KiFunktion::Bewerten);
        $bewertungAus = $weg->bewertungAus();

        return $this->render('trefferliste/liste.html.twig', [
            'seite' => $seite,
            'filter' => $filter,
            'suchprofile' => $suchprofile,
            'staende' => Bewerbungsstand::cases(),
            'arbeitsmodelle' => Arbeitsmodell::cases(),
            'sortierungen' => $neu ? Treffersortierung::cases() : Treffersortierung::ALTES_DESIGN,
            'gruppen' => $neu && Treffersortierung::Score === $filter->sortierung ? $this->trefferliste->jeGruppe($jobsuchender, $filter) : null,
            'reiter_zahlen' => $neu ? $this->trefferliste->reiterZahlen($jobsuchender) : null,
            'veraltete_bewertungen' => null === $bewertungAus ? $this->trefferliste->veralteteBewertungen($jobsuchender) : 0,
            'neu_bewerten_sperrgrund' => $this->neuBewerten->sperrgrund($jobsuchender),
            'bewertung_aus' => $bewertungAus,
            'aeltere_treffer' => null === $bewertungAus ? $this->aeltereTreffer->anzahl($jobsuchender) : 0,
            'jobsuchender' => $jobsuchender,
            // Nur bei leerem Ergebnis gefragt: Mit Treffern auf der Seite gibt es sicher welche.
            'erste_schritte' => 0 === $seite->gesamt ? $this->ersteSchritte->abfragen($jobsuchender, $suchprofile) : null,
            // KI-Freigabe (ADR 0008): Hinweis zur Datenweitergabe mit Zustimmung, und der Hinweis auf eine beendete
            // Je Funktion (#287): nur die Funktionen, die auf Zustimmung warten
            'ki_freigabe_wartend' => $weg->freigabe?->wartendeFunktionen() ?? [],
            'ki_freigabe_erstmals' => [] === ($weg->freigabe?->zugestimmteFunktionen() ?? []),
            'ki_freigabe_tageslimit' => $weg->freigabe?->getTageslimit(),
            'ki_freigabe_beendet' => $this->kiFreigaben->beendeteVon($jobsuchender),
            // Anfrage der KI-Freigabe (#197) zum Hinweis „Bewertung aus“; null mit gültigem eigenem Key oder Freigabe
            'ki_freigabe_anfrage' => null === $bewertungAus ? null : $this->kiFreigabeAnfragen->stand($jobsuchender),
            // Hinweis zur Tagesmail, solange sie aus ist und er nicht ausgeblendet ist (#261)
            'tagesmail_hinweis' => $jobsuchender->zeigtTagesmailHinweis(),
            // Teilweise gelesene Mails (#292), wie die nicht erkannten Mails nur mit eingerichtetem Postfach
            'teilweise_gelesene_mails' => $this->alertAdressen->istEingerichtet() ? $this->nichtErkannteMails->teilweiseGeleseneVon($jobsuchender) : [],
        ]);
    }

    /**
     * „Merken“ setzt den Stand „Gemerkt“ (gespeichert `interessant`) und stößt selbst nichts an (#344).
     */
    #[Route('/treffer/{id}/merken', name: 'treffer_merken', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function merken(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('treffer-merken-'.$id, $request);

        $this->wechsel->wechseln($sichtung, Bewerbungsstand::Interessant);
        $this->addFlash('erfolg', \sprintf('%s ist gemerkt.', self::bezeichnung($sichtung)));

        return $this->zurueckZurListe($request, $jobsuchender);
    }

    #[Route('/treffer/{id}/verwerfen', name: 'treffer_verwerfen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function verwerfen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('treffer-verwerfen-'.$id, $request);

        $this->wechsel->wechseln($sichtung, Bewerbungsstand::Verworfen, $request->request->getString('verwerfgrund'));
        $this->addFlash('erfolg', \sprintf('%s ist verworfen.', self::bezeichnung($sichtung)));

        return $this->zurueckZurListe($request, $jobsuchender);
    }

    /**
     * Im alten Design wirken Suche und Sortieren nach Entfernung nicht (#347), denn die Seite zeigt sie nicht.
     *
     * @param InputBag<string> $parameter
     * @param list<Suchprofil> $suchprofile die eigenen Suchprofile; nur nach ihnen lässt sich filtern
     */
    private function filter(InputBag $parameter, array $suchprofile): Trefferfilter
    {
        $eigene = array_map(static fn (Suchprofil $suchprofil): int => (int) $suchprofil->getId(), $suchprofile);
        $filter = Trefferfilter::ausParametern($parameter->all(), $eigene);

        return $this->neuesDesign->istAktiv() ? $filter : $filter->fuerAltesDesign();
    }

    /**
     * Zurück zur Liste mit denselben Filtern und derselben Seite; die Formulare der Schnellaktionen tragen sie mit.
     */
    private function zurueckZurListe(Request $request, Jobsuchender $jobsuchender): RedirectResponse
    {
        $parameter = $this->filter($request->request, $this->suchprofile->vonJobsuchendem($jobsuchender))->parameter();
        $seite = $request->request->getInt('seite', 1);
        if ($seite > 1) {
            $parameter['seite'] = (string) $seite;
        }

        return $this->redirectToRoute('startseite', $parameter, Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }

    private static function bezeichnung(Sichtung $sichtung): string
    {
        return \sprintf('„%s“ bei %s', $sichtung->getStellenansicht()->getTitel(), $sichtung->getStellenansicht()->getFirma());
    }
}

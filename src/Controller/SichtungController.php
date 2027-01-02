<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Suchprofil;
use App\Repository\SichtungRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Design\NeuesDesign;
use App\Service\Sichtung\ManuellAufnehmen;
use App\Service\Sichtungsliste\Sichtungsfilter;
use App\Service\Sichtungsliste\Sichtungsliste;
use App\Service\Trefferliste\Trefferfilter;
use App\Service\Trefferliste\Trefferliste;
use App\Service\Trefferliste\Treffersortierung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Sichtungen (Konzept § 4.7 Punkt 3): gescheiterte Sichtungen noch ausgeschriebener Stellen mit ihren
 * Filtergründen und der Aktion „trotzdem aufnehmen“ (Konzept § 4.5). Fremde Sichtungen gibt es für den
 * Jobsuchenden nicht (404). Im neuen Design (#347) ist sie der Reiter „Aussortiert“ der Seite „Stellen“, dort auch mit
 * den selbst verworfenen Treffern und „Doch aufnehmen“ statt „trotzdem aufnehmen“.
 */
final class SichtungController extends AbstractController
{
    public function __construct(
        private readonly Sichtungsliste $sichtungsliste,
        private readonly SichtungRepository $sichtungen,
        private readonly SuchprofilRepository $suchprofile,
        private readonly ManuellAufnehmen $manuellAufnehmen,
        private readonly NeuesDesign $neuesDesign,
        private readonly Trefferliste $trefferliste,
    ) {
    }

    #[Route('/sichtungen', name: 'sichtungen', methods: ['GET'])]
    public function liste(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $suchprofile = $this->suchprofile->vonJobsuchendem($jobsuchender);
        $filter = $this->filter($request->query, $suchprofile);
        $nummer = max(1, $request->query->getInt('seite', 1));

        if (!$this->neuesDesign->istAktiv()) {
            return $this->render('sichtung/liste.html.twig', [
                'seite' => $this->sichtungsliste->seite($jobsuchender, $filter, $nummer),
                'filter' => $filter,
                'suchprofile' => $suchprofile,
            ]);
        }

        // Neues Design (#347): Reiter „Aussortiert“ der Seite „Stellen“ mit den selbst verworfenen Treffern und den
        // gescheiterten Sichtungen, beide mit „Weitere laden“ (`seite` = so viele Seiten auf einmal). Das Suchprofil
        // gilt bei verworfenen Treffern als bestanden, bei gescheiterten Sichtungen als das, an dem sie scheiterten.
        // Die Suche geht wie bei den Sichtungen nur über Titel, Firma und Ort, nicht über den Tech-Stack (Konzept § 4.7).
        $verworfen = new Trefferfilter(
            suchprofilId: $filter->suchprofilId,
            stand: Bewerbungsstand::Verworfen,
            nichtMehrAusgeschriebeneEinblenden: true,
            sortierung: Treffersortierung::Neueste,
            suche: $filter->suche,
            sucheImTechStack: false,
        );

        return $this->render('sichtung/liste.html.twig', [
            'seite' => $this->sichtungsliste->bisSeite($jobsuchender, $filter, $nummer),
            'verworfen' => $this->trefferliste->bisSeite($jobsuchender, $verworfen, $nummer),
            'filter' => $filter,
            'suchprofile' => $suchprofile,
            'reiter_zahlen' => $this->trefferliste->reiterZahlen($jobsuchender),
        ]);
    }

    #[Route('/sichtungen/{id}/aufnehmen', name: 'sichtung_aufnehmen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function aufnehmen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->sichtungen->sichtungDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Sichtung nicht gefunden.');

        if (!$this->isCsrfTokenValid('sichtung-aufnehmen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        if ($sichtung->istTreffer()) {
            $this->addFlash('erfolg', \sprintf('%s ist schon ein Treffer.', self::bezeichnung($sichtung)));
        } else {
            $this->manuellAufnehmen->aufnehmen($sichtung);
            $this->addFlash('erfolg', \sprintf('%s ist jetzt ein Treffer.', self::bezeichnung($sichtung)));
        }

        // Zurück zur Liste mit demselben Filter und derselben Seite; das Formular trägt sie mit.
        $parameter = $this->filter($request->request, $this->suchprofile->vonJobsuchendem($jobsuchender))->parameter();
        $seite = $request->request->getInt('seite', 1);
        if ($seite > 1) {
            $parameter['seite'] = (string) $seite;
        }

        return $this->redirectToRoute('sichtungen', $parameter, Response::HTTP_SEE_OTHER);
    }

    /**
     * Im alten Design wirkt die Suche nicht (#347), denn die Seite zeigt sie nicht.
     *
     * @param InputBag<string> $parameter
     * @param list<Suchprofil> $suchprofile die eigenen Suchprofile; nur nach ihnen lässt sich filtern
     */
    private function filter(InputBag $parameter, array $suchprofile): Sichtungsfilter
    {
        $eigene = array_map(static fn (Suchprofil $suchprofil): int => (int) $suchprofil->getId(), $suchprofile);
        $filter = Sichtungsfilter::ausParametern($parameter->all(), $eigene);

        return $this->neuesDesign->istAktiv() ? $filter : $filter->fuerAltesDesign();
    }

    private static function bezeichnung(Sichtung $sichtung): string
    {
        return \sprintf('„%s“ bei %s', $sichtung->getStellenansicht()->getTitel(), $sichtung->getStellenansicht()->getFirma());
    }
}

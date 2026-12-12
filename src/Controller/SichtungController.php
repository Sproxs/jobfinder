<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Suchprofil;
use App\Repository\SichtungRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Sichtung\ManuellAufnehmen;
use App\Service\Sichtungsliste\Sichtungsfilter;
use App\Service\Sichtungsliste\Sichtungsliste;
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
 * Jobsuchenden nicht (404).
 */
final class SichtungController extends AbstractController
{
    public function __construct(
        private readonly Sichtungsliste $sichtungsliste,
        private readonly SichtungRepository $sichtungen,
        private readonly SuchprofilRepository $suchprofile,
        private readonly ManuellAufnehmen $manuellAufnehmen,
    ) {
    }

    #[Route('/sichtungen', name: 'sichtungen', methods: ['GET'])]
    public function liste(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $suchprofile = $this->suchprofile->vonJobsuchendem($jobsuchender);
        $filter = self::filter($request->query, $suchprofile);

        return $this->render('sichtung/liste.html.twig', [
            'seite' => $this->sichtungsliste->seite($jobsuchender, $filter, max(1, $request->query->getInt('seite', 1))),
            'filter' => $filter,
            'suchprofile' => $suchprofile,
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
        $parameter = self::filter($request->request, $this->suchprofile->vonJobsuchendem($jobsuchender))->parameter();
        $seite = $request->request->getInt('seite', 1);
        if ($seite > 1) {
            $parameter['seite'] = (string) $seite;
        }

        return $this->redirectToRoute('sichtungen', $parameter, Response::HTTP_SEE_OTHER);
    }

    /**
     * @param InputBag<string> $parameter
     * @param list<Suchprofil> $suchprofile die eigenen Suchprofile; nur nach ihnen lässt sich filtern
     */
    private static function filter(InputBag $parameter, array $suchprofile): Sichtungsfilter
    {
        $eigene = array_map(static fn (Suchprofil $suchprofil): int => (int) $suchprofil->getId(), $suchprofile);

        return Sichtungsfilter::ausParametern($parameter->all(), $eigene);
    }

    private static function bezeichnung(Sichtung $sichtung): string
    {
        return \sprintf('„%s“ bei %s', $sichtung->getStellenansicht()->getTitel(), $sichtung->getStellenansicht()->getFirma());
    }
}
